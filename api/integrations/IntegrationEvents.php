<?php
/**
 * IntegrationEvents
 *
 * Provider-agnostic inbound-event store + processing orchestration for PMS
 * webhook events (Open Dental API Events / WatchTable subscriptions first).
 *
 * RESPONSIBILITIES (generic):
 *  - Persist deduplicated inbound events (integration_external_events).
 *  - Own the subscription metadata block inside connection.config_json
 *    (non-secret: numbers, flags, hashes - never tokens or credentials).
 *  - Drain pending events: resolve connection -> adapter -> fetch the
 *    affected external record -> normalize -> mark processed.
 *
 * WHAT DOES NOT LIVE HERE: provider payload parsing, endpoint paths, auth
 * schemes (all inside the adapter). DentaTrak case creation lives in
 * CaseService; this class only orchestrates reserve -> create -> attach
 * so each external LabCase yields exactly one case.
 *
 * UPDATE SCOPE: for an already-imported LabCase, Open Dental-owned fields
 * are synchronized onto the mapped case (change-detected, never blind
 * writes); DentaTrak-owned workflow/user fields are never touched, and
 * deletes never delete the DentaTrak case.
 *
 * FAILURE MODEL:
 *  - Transient (network/timeout/429/server_error): status returns to
 *    'received' with next_retry_at honoring Retry-After when provided.
 *  - Entity gone (404): terminal 'entity_gone' - the record was deleted.
 *  - Auth/bad data: terminal 'failed' - credentials/config need a human.
 *  - Duplicates can never re-process: the unique key on
 *    (connection_id, provider_event_id) makes redelivery a no-op.
 */

require_once __DIR__ . '/IntegrationManager.php';
require_once __DIR__ . '/SyncEngine.php';
require_once __DIR__ . '/IntegrationHealth.php';
require_once __DIR__ . '/IntegrationDeleteReconcile.php';
require_once __DIR__ . '/IntegrationCaseReconcile.php';
require_once __DIR__ . '/IntegrationCaseDiscovery.php';
require_once __DIR__ . '/../CaseService.php';
require_once __DIR__ . '/../field-semantics.php';
require_once __DIR__ . '/../billing-bypass.php';
require_once __DIR__ . '/../subscription-owner.php';
require_once __DIR__ . '/../subscription-access.php';

class IntegrationEvents {

    const EVENT_ENTITY_LABCASE         = 'labcase';
    const EVENT_ENTITY_LABCASE_DELETED = 'labcase_deleted';
    /** Synthetic internal event: enumerate one page of historical LabCases. */
    const EVENT_ENTITY_LABCASE_SCAN    = 'labcase_scan';

    /** Allowed admin-initiated historical import windows (days). */
    const BACKFILL_SCOPES = [30, 90, 180, 365];
    /** Page size the scan requests - mirrors the adapter's documented
     *  hard cap (OpenDentalAdapter::PAGE_LIMIT), kept local so this class
     *  stays provider-agnostic and never references the adapter class. */
    const BACKFILL_PAGE_LIMIT = 100;
    /** Resource safeguard on unique rows scanned in one import preview.
     *  This is intentionally far above normal customer inventories and is
     *  a runaway-response protection, not the old arbitrary 100-page cap. */
    const BACKFILL_MAX_ROWS = 100000;

    const STATUS_RECEIVED    = 'received';
    const STATUS_PROCESSING  = 'processing';
    const STATUS_PROCESSED   = 'processed';
    const STATUS_ENTITY_GONE = 'entity_gone';
    const STATUS_FAILED      = 'failed';
    const STATUS_HELD        = 'held';

    /** Default retry delay when Open Dental supplies no Retry-After. */
    const DEFAULT_RETRY_SECONDS = 60;
    /** Cap for linear backoff on transient failures. */
    const MAX_RETRY_SECONDS = 300;
    /** A 'processing' event older than this is considered crashed and re-drainable. */
    const PROCESSING_STALE_MINUTES = 10;
    /** Max delivery attempts before an event is parked as failed. */
    const MAX_ATTEMPTS = 10;

    // ----------------------------------------------------------------------
    // Ingest (deduplicating store)
    // ----------------------------------------------------------------------

    /**
     * Store one parsed inbound event row. Returns
     * ['id' => ?int, 'inserted' => bool] - inserted=false means the unique
     * dedup key already existed (replay/redelivery) and the row was NOT
     * re-queued. Never throws on duplicates.
     */
    public static function record(PDO $pdo, int $connectionId, string $entityType,
                                  string $externalId, string $dedupKey, ?string $watermark): array {
        $stmt = $pdo->prepare("
            INSERT IGNORE INTO integration_external_events
                (connection_id, provider_event_id, external_entity_type, external_entity_id, event_watermark)
            VALUES
                (:connection_id, :provider_event_id, :entity_type, :external_id, :watermark)
        ");
        $stmt->execute([
            ':connection_id'     => $connectionId,
            ':provider_event_id' => substr($dedupKey, 0, 64),
            ':entity_type'       => substr($entityType, 0, 32),
            ':external_id'       => substr($externalId, 0, 128),
            ':watermark'         => $watermark !== null ? substr($watermark, 0, 64) : null,
        ]);
        if ($stmt->rowCount() === 0) {
            return ['id' => null, 'inserted' => false];
        }
        return ['id' => (int)$pdo->lastInsertId(), 'inserted' => true];
    }

    // ----------------------------------------------------------------------
    // Processing
    // ----------------------------------------------------------------------

    /**
     * Claim and process a single stored event: fetch the current external
     * record through the provider adapter, hydrate supporting resources,
     * normalize to a CanonicalCase, then import it as exactly one
     * DentaTrak case via SyncEngine mapping + CaseService.
     *
     * @return array {outcome: processed|entity_gone|retry|failed|duplicate,
     *                message: safe string}
     */
    public static function processEvent(PDO $pdo, int $eventId): array {
        $event = self::findEvent($pdo, $eventId);
        if (!$event) {
            return ['outcome' => 'failed', 'message' => 'Event not found.'];
        }
        if (in_array($event['status'], [self::STATUS_PROCESSED, self::STATUS_ENTITY_GONE, self::STATUS_FAILED, self::STATUS_HELD], true)) {
            return ['outcome' => 'duplicate', 'message' => 'Event already finalized.'];
        }

        // Atomic claim. Only an event still eligible for work may transition
        // to 'processing': a 'received' row whose retry time has arrived, or
        // a stale 'processing' row from a crashed worker. rowCount=0 means
        // another worker owns it - do nothing so two workers can never run
        // the same event concurrently.
        $claim = $pdo->prepare("
            UPDATE integration_external_events
            SET status = :processing, attempts = attempts + 1, claimed_at = NOW()
            WHERE id = :id AND (
                (status = :received AND (next_retry_at IS NULL OR next_retry_at <= NOW()))
                OR (status = :stale_status AND (claimed_at IS NULL OR claimed_at <= (NOW() - INTERVAL :stale MINUTE)))
            )
        ");
        $claim->execute([
            ':processing'   => self::STATUS_PROCESSING,
            ':received'     => self::STATUS_RECEIVED,
            ':stale_status' => self::STATUS_PROCESSING,
            ':stale'        => self::PROCESSING_STALE_MINUTES,
            ':id'           => $eventId,
        ]);
        if ($claim->rowCount() === 0) {
            return ['outcome' => 'duplicate', 'message' => 'Event already claimed by another worker or not yet due.'];
        }

        $connection = IntegrationManager::findConnection($pdo, (int)$event['connection_id']);
        if (!$connection || $connection['status'] !== 'active') {
            return self::finalize($pdo, $eventId, self::STATUS_FAILED,
                'Integration connection is not active.');
        }

        // Plan entitlement: if the practice downgraded after configuring (or
        // its trial/subscription lapsed), the connection is suspended instead
        // of writing to cases. The event is finalized as failed and the
        // connection parked 'disabled' so later deliveries short-circuit at
        // the check above; nothing is deleted and re-upgrade can re-enable.
        // The entitlement is the practice's, so the bypass check uses the
        // subscription OWNER's email (there is no acting user in the worker).
        $ownerEmail = '';
        $ownerUserId = getSubscriptionOwnerUserId($pdo, (int)$connection['practice_id']);
        if ($ownerUserId !== null) {
            $emailStmt = $pdo->prepare("SELECT email FROM users WHERE id = :id");
            $emailStmt->execute([':id' => $ownerUserId]);
            $ownerEmail = (string)($emailStmt->fetchColumn() ?: '');
        }
        if (!hasIntegrationAccess($pdo, (int)$connection['practice_id'], $ownerEmail)) {
            self::suspendForPlanEntitlement($pdo, $connection);
            return self::finalize($pdo, $eventId, self::STATUS_FAILED,
                'Plan entitlement required for integration.');
        }

        try {
            $adapter = IntegrationManager::getAdapter($connection);
        } catch (Throwable $e) {
            return self::finalize($pdo, $eventId, self::STATUS_FAILED,
                'No adapter for this integration provider.');
        }

        $credentials = IntegrationManager::getConnectionCredentials($pdo, (int)$connection['id']);
        $externalId  = (int)$event['external_entity_id'];

        // A delete-watch event is only a signal, never sufficient deletion
        // evidence. Verify the current upstream state through the shared
        // positive-control + independently spaced confirmation mechanism.
        // The DentaTrak case itself is always left intact.
        if ($event['external_entity_type'] === self::EVENT_ENTITY_LABCASE_DELETED) {
            $existing = SyncEngine::findMapping($pdo, (int)$connection['id'], SyncEngine::ENTITY_CASE, (string)$externalId);
            $verification = IntegrationDeleteReconcile::observeDeletionSignal(
                $pdo, $connection, $adapter, $credentials, (string)$externalId, $eventId);
            return self::finalize($pdo, $eventId, self::STATUS_ENTITY_GONE,
                'External record reported deleted.' .
                ($existing && $existing['internal_id'] ? ' Linked DentaTrak case left intact.' : '') .
                self::deletionVerificationNote($verification));
        }

        // A backfill scan event enumerates one page of historical LabCases
        // and enqueues a normal 'labcase' event per in-scope row - those
        // flow through the same exact-once import path as live webhooks.
        if ($event['external_entity_type'] === self::EVENT_ENTITY_LABCASE_SCAN) {
            return self::processScanEvent($pdo, $eventId, $event, $connection, $adapter, $credentials);
        }

        // The entity fetch is adapter-specific today (only open_dental
        // exists). If a second provider arrives, promote this to the
        // PmsAdapterInterface contract.
        if (!method_exists($adapter, 'getLabCase')) {
            return self::finalize($pdo, $eventId, self::STATUS_FAILED,
                'Adapter cannot fetch the external record.');
        }

        try {
            $row = $adapter->getLabCase($credentials, $externalId);
        } catch (Throwable $e) {
            return self::handleFetchFailure($pdo, $eventId, $event, $e);
        }

        if (!is_array($row)) {
            // A single 404 is only a deletion signal. Count it solely after
            // the same strict verification and independent-confirmation
            // evidence rules used by the periodic deletion sweep.
            $verification = IntegrationDeleteReconcile::observeDeletionSignal(
                $pdo, $connection, $adapter, $credentials, (string)$externalId, $eventId);
            return self::finalize($pdo, $eventId, self::STATUS_ENTITY_GONE,
                'External record no longer exists.' . self::deletionVerificationNote($verification));
        }

        // Hydrate supporting resources (patient/provider/lab/appointment).
        // 404s resolve to null; transient failures retry the whole event.
        $support = self::fetchSupportingResources($adapter, $credentials, $row);
        if ($support instanceof Throwable) {
            return self::handleFetchFailure($pdo, $eventId, $event, $support);
        }

        try {
            $canonical = $adapter->normalizeCase($support);
        } catch (Throwable $e) {
            return self::finalize($pdo, $eventId, self::STATUS_FAILED,
                'External record could not be normalized.');
        }

        if (empty($canonical->externalCaseId)) {
            return self::finalize($pdo, $eventId, self::STATUS_FAILED,
                'External record normalized without an identifier.');
        }

        // Manual-case reconciliation: when the practice has an unmapped,
        // user-created case plausibly matching this record (created during
        // an outage), hold the import instead of producing a duplicate
        // card. An authorized admin resolves it (link / import / dismiss);
        // a resolution enqueues a fresh event so the flow continues here.
        if (!SyncEngine::findMapping($pdo, (int)$connection['id'], SyncEngine::ENTITY_CASE,
                (string)$canonical->externalCaseId)) {
            try {
                $holds = IntegrationHealth::findPendingHolds($pdo, $connection, $canonical, $eventId);
            } catch (Throwable $e) {
                $holds = []; // reconciliation must never block imports on error
            }
            if (!empty($holds)) {
                return self::finalize($pdo, $eventId, self::STATUS_HELD,
                    'Held for reconciliation: ' . count($holds) . ' possible existing case match(es).');
            }
        }

        return self::importCanonicalCase($pdo, $eventId, $event, $connection, $canonical);
    }

    /**
     * Exact-once import: reserve the (connection, 'case', external_id)
     * mapping, create the DentaTrak case only when this process owns the
     * reservation, then attach the generated case_id. Concurrent workers
     * converge through the UNIQUE key; orphaned reservations (crashed
     * worker) are reclaimed after a staleness window.
     */
    private static function importCanonicalCase(PDO $pdo, int $eventId, array $event, array $connection, CanonicalCase $canonical): array {
        $connectionId = (int)$connection['id'];
        $externalCaseId = (string)$canonical->externalCaseId;
        $provider = $connection['provider'] ?? 'unknown';

        // external_parent_id records the case's owning patient (PatNum) so
        // patient-scoped launch resolution can enumerate all of a synced
        // patient's cases without touching PHI or the PMS API.
        $reservation = SyncEngine::reserveMapping(
            $pdo, $connectionId, SyncEngine::ENTITY_CASE, $externalCaseId,
            null, null,
            $canonical->externalPatientId !== null && $canonical->externalPatientId !== ''
                ? (string)$canonical->externalPatientId : null
        );
        $mapping = $reservation['mapping'];
        $ownsReservation = $reservation['created'];

        if (!$ownsReservation) {
            if (!empty($mapping['internal_id'])) {
                // Already imported - synchronize Open Dental-owned fields
                // only; never creates a second case, never touches
                // DentaTrak-owned workflow/user data.
                return self::updateCaseFromCanonical(
                    $pdo, $eventId, $event, $connection, $canonical,
                    (string)$mapping['internal_id'], $mapping
                );
            }

            $state = SyncEngine::reservationState($pdo, $mapping);
            if ($state === 'in_flight') {
                // Another worker is mid-import. Defer - on retry the
                // mapping will be finalized (or reclaimed if orphaned).
                return self::scheduleRetry($pdo, $eventId, $event,
                    'Concurrent import of this external case in progress.');
            }
            // Orphaned reservation from a crashed worker - reclaim it.
            SyncEngine::releaseMapping($pdo, (int)$mapping['id']);
            $reservation = SyncEngine::reserveMapping(
                $pdo, $connectionId, SyncEngine::ENTITY_CASE, $externalCaseId,
                null, null,
                $canonical->externalPatientId !== null && $canonical->externalPatientId !== ''
                    ? (string)$canonical->externalPatientId : null
            );
            $mapping = $reservation['mapping'];
            $ownsReservation = $reservation['created'];
        }

        if (!$ownsReservation) {
            // Lost a re-reserve race - the winner will finish the import.
            return self::scheduleRetry($pdo, $eventId, $event,
                'External case reservation claimed by another worker.');
        }

        $practiceId = (int)$connection['practice_id'];
        $input = CaseService::caseInputFromCanonical($canonical, $practiceId);

        try {
            $result = CaseService::create($input, [
                'practice_id'        => $practiceId,
                'created_by_user_id' => null,   // system-created
                'actor_user_id'      => null,
                'source'             => 'integration:' . $provider,
                'source_metadata'    => [
                    'integration'       => $provider,
                    'external_event_id' => $eventId,
                ],
                'notify'             => true,   // normal create notifications;
                                                // actor-less + unassigned = quiet
                'required_fields'    => CaseService::integrationRequiredFields(),
                'validate'           => true,
                'truncate_notes'     => true,
                'defer_drive_backup' => false,  // inline, best-effort
                'updated_by'         => 'integration:' . $provider,
            ]);
        } catch (Throwable $e) {
            // Unexpected internal failure: release the reservation so the
            // retry starts clean, then back off.
            SyncEngine::releaseMapping($pdo, (int)$mapping['id']);
            return self::scheduleRetry($pdo, $eventId, $event,
                'Case creation error: ' . substr($e->getMessage(), 0, 300));
        }

        if (!$result['success']) {
            SyncEngine::releaseMapping($pdo, (int)$mapping['id']);
            // Validation failures are permanent - the external data cannot
            // produce a well-formed case without human attention.
            if (!empty($result['missingFields']) || isset($result['field'])) {
                return self::finalize($pdo, $eventId, self::STATUS_FAILED,
                    'External case missing data required for import: ' . ($result['message'] ?? 'validation failed'));
            }
            return self::scheduleRetry($pdo, $eventId, $event,
                'Case creation failed: ' . substr((string)($result['message'] ?? 'unknown'), 0, 300));
        }

        $caseId = (string)$result['caseData']['id'];
        if (!SyncEngine::attachInternalId($pdo, (int)$mapping['id'], 'case', $caseId)) {
            // Reservation was finalized by someone else between our create
            // and attach - should be unreachable, but never overwrite.
            return self::finalize($pdo, $eventId, self::STATUS_FAILED,
                'Mapping was concurrently finalized during import.');
        }

        // Supporting entity mappings as external metadata. Patients and
        // providers may additionally receive opaque local identity keys below;
        // laboratory/appointment rows remain metadata-only.
        self::reserveSupportMappings($pdo, $connectionId, $canonical, $externalCaseId);
        // Attach local identity keys (hashed, never raw PHI) so outbound
        // create can resolve PatNum/ProvNum for DentaTrak-native cases of
        // the same patient/provider without a manual picker.
        if (class_exists('IntegrationOutbound')) {
            IntegrationOutbound::recordIdentityMappings($pdo, $connectionId, $canonical);
        }

        // Ownership provenance baselines at import: the imported
        // instructions become the upstream-notes baseline (later upstream
        // changes are audited, never silently diverging), and due-date
        // presence tracking starts here so a later explicit removal is
        // distinguishable from a value that never existed.
        $upInstructions = is_string($canonical->instructions) ? trim($canonical->instructions) : null;
        if ($upInstructions === '') {
            $upInstructions = null;
        }
        self::updateMappingProvenance($pdo, (int)$mapping['id'], $canonical, $eventId, [
            'due_date_present'           => $canonical->dueDate !== null,
            'upstream_baseline_hash' => hash('sha256', (string)(self::semanticText($upInstructions) ?? '')),
        ]);

        return self::finalize($pdo, $eventId, self::STATUS_PROCESSED, null);
    }

    /**
     * Day-precision normalized date for semantic comparison. The DentaTrak
     * edit UI holds calendar days only, so upstream time components are
     * precision the local model cannot represent; comparing them textually
     * manufactured permanent false conflicts. Unparseable values pass
     * through unchanged so strict comparison still applies to them.
     */
    private static function semanticDate(?string $value): ?string {
        return semanticDateValue($value);
    }

    /**
     * Whitespace-normalized text for semantic comparison: line endings
     * unified, trailing per-line whitespace dropped, outer whitespace
     * trimmed. Empty-after-normalization is null, matching canonical
     * blank-to-null handling.
     */
    private static function semanticText(?string $value): ?string {
        return semanticTextValue($value);
    }

    /**
     * Per-field semantic equality. Dates compare at day precision; text
     * compares whitespace-insensitively with a fully whitespace-collapsed
     * fallback (blank-line/run variance is never meaningful content).
     */
    public static function fieldValuesSemanticallyEqual(string $column, ?string $a, ?string $b): bool {
        return \fieldValuesSemanticallyEqual($column, $a, $b);
    }

    /**
     * One-way fingerprint of the normalized divergence state. Lets a
     * resolution stay durable while the discrepancy is unchanged without
     * storing any compared values. Format-level differences never produce
     * distinct fingerprints because inputs are semantically normalized.
     */
    private static function divergenceFingerprint(string $column, ?string $upstream, ?string $local): string {
        if (in_array($column, ['due_date', 'patient_appointment_date'], true)) {
            $up = self::semanticDate($upstream);
            $loc = self::semanticDate($local);
        } else {
            $up = self::semanticText($upstream);
            $loc = self::semanticText($local);
        }
        return hash('sha256', (string)$up . "\x1F" . (string)$loc);
    }

    /**
     * Public authorship read for reconciliation/support tooling: the same
     * user-edit + creation-time evidence chain the ownership logic uses.
     * $fieldName is the activity-log field name (e.g. dueDate); pass
     * $currentValue so blank-at-creation fields are correctly unprotected.
     */
    public static function fieldAuthorship(PDO $pdo, string $caseId, string $fieldName, ?string $currentValue): ?array {
        $manual = self::manualFieldEditInfo($pdo, $caseId, $fieldName);
        if ($manual === null && $currentValue !== null) {
            $manual = self::creationTimeFieldEditInfo($pdo, $caseId, $fieldName);
        }
        return $manual;
    }

    /** Latest user-authored edit to one synchronized field, or null. */
    private static function manualFieldEditInfo(PDO $pdo, string $caseId, string $fieldName): ?array {
        try {
            $stmt = $pdo->prepare("
                SELECT user_id, meta_json, created_at FROM case_activity_log
                WHERE case_id = :case AND event_type = 'case_updated' AND user_id IS NOT NULL
                ORDER BY id DESC LIMIT 100
            ");
            $stmt->execute([':case' => $caseId]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $meta = json_decode((string)($row['meta_json'] ?? ''), true);
                if (is_array($meta) && in_array($fieldName, $meta['changed_fields'] ?? [], true)) {
                    return ['user_id' => (int)$row['user_id'], 'created_at' => $row['created_at']];
                }
            }
        } catch (Throwable $e) {
            // If authorship history is unavailable, fail closed: treating the
            // divergence as user-authored preserves customer data. Schema or
            // logging problems therefore create reviewable conflicts rather
            // than risking silent overwrite of an intentional local edit.
            return ['user_id' => null, 'created_at' => null];
        }
        return null;
    }

    /**
     * Creation-time authorship for one synchronized field, or null.
     *
     * Values entered when a case is manually created are user-authored
     * intentional data exactly like later edits, but they produce no
     * case_updated entry - the entry happened at creation. A manually
     * created case later linked to an upstream record would otherwise see
     * those values silently overwritten (or erased by blank upstream data)
     * on the first sync.
     *
     * The inference is deliberately narrow:
     *   - the case was created by a user (created_by_user_id, or a
     *     user-credited case_created activity for rows predating the
     *     column) - integration imports are system-created and never
     *     match;
     *   - the integration has never written this field since creation
     *     (no system-actor case_updated covering it). Once the integration
     *     has written a field, the stored value is upstream-owned state
     *     rather than a creation-time entry, and normal synchronization
     *     resumes.
     *
     * The caller additionally requires a non-empty current value: a field
     * left blank at creation carries no intentional content, and filling
     * it from upstream is the legitimate purpose of linking.
     */
    private static function creationTimeFieldEditInfo(PDO $pdo, string $caseId, string $fieldName): ?array {
        try {
            // The earliest case_created activity supplies the creation
            // timestamp in database time. A user-credited row is direct
            // proof of manual creation; created_by_user_id covers rows
            // whose activity predates consistent actor logging.
            $creatorUserId = null;
            $createdAt = null;
            $stmt = $pdo->prepare("
                SELECT user_id, created_at FROM case_activity_log
                WHERE case_id = :case AND event_type = 'case_created'
                ORDER BY id ASC LIMIT 1
            ");
            $stmt->execute([':case' => $caseId]);
            $created = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($created) {
                $createdAt = $created['created_at'];
                if ($created['user_id'] !== null) {
                    $creatorUserId = (int)$created['user_id'];
                }
            }
            if ($creatorUserId === null) {
                $stmt = $pdo->prepare("SELECT created_by_user_id FROM cases_cache WHERE case_id = :case LIMIT 1");
                $stmt->execute([':case' => $caseId]);
                $colCreator = $stmt->fetchColumn();
                if (!empty($colCreator)) {
                    $creatorUserId = (int)$colCreator;
                }
            }
            if ($creatorUserId === null) {
                return null; // system/integration-created
            }
            $manualCreator = ['user_id' => $creatorUserId, 'created_at' => $createdAt];

            $stmt = $pdo->prepare("
                SELECT meta_json FROM case_activity_log
                WHERE case_id = :case AND event_type = 'case_updated' AND user_id IS NULL
                ORDER BY id DESC LIMIT 100
            ");
            $stmt->execute([':case' => $caseId]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $meta = json_decode((string)($row['meta_json'] ?? ''), true);
                if (is_array($meta) && in_array($fieldName, $meta['changed_fields'] ?? [], true)) {
                    return null; // integration-written since creation
                }
            }
            return $manualCreator;
        } catch (Throwable $e) {
            // Same fail-closed rule as manualFieldEditInfo: uncertain
            // authorship must never silently overwrite customer data.
            return ['user_id' => null, 'created_at' => null];
        }
    }

    /**
     * Record or refresh a genuinely ambiguous field-ownership conflict for
     * the internal support review queue, without storing values.
     *
     * DURABILITY: a resolved row is never reopened while the discrepancy is
     * unchanged - the resolution fingerprint matching the current divergence
     * fingerprint makes repeat detection a silent no-op. A genuinely new
     * divergence on the same case+field (different fingerprint) reopens the
     * row because it is new information, not the same reviewed discrepancy.
     */
    private static function recordFieldConflict(PDO $pdo, array $connection, string $caseId, string $externalId,
                                                string $column, int $eventId, CanonicalCase $canonical, array $manual,
                                                ?string $upstreamVal = null, ?string $localVal = null): void {
        try {
            $fingerprint = self::divergenceFingerprint($column, $upstreamVal, $localVal);
            $existing = $pdo->prepare("
                SELECT id, status, resolved_fingerprint, divergence_fingerprint FROM integration_field_conflicts
                WHERE connection_id = :conn AND case_id = :case AND field_name = :field LIMIT 1
            ");
            $existing->execute([':conn' => (int)$connection['id'], ':case' => $caseId, ':field' => $column]);
            $row = $existing->fetch(PDO::FETCH_ASSOC);
            if ($row && $row['status'] === 'resolved'
                && !empty($row['resolved_fingerprint'])
                && hash_equals((string)$row['resolved_fingerprint'], $fingerprint)) {
                return; // unchanged, already-decided discrepancy
            }
            if ($row && $row['status'] === 'open'
                && !empty($row['divergence_fingerprint'])
                && hash_equals((string)$row['divergence_fingerprint'], $fingerprint)) {
                // Unchanged re-detection of the SAME open divergence shape:
                // refresh freshness evidence only. occurrence_count must
                // mean distinct divergence episodes/shapes, not "a scan
                // passed by" - a static discrepancy re-detected by every
                // daily scan otherwise inflates the count (and the
                // incident's apparent severity) forever.
                $pdo->prepare("
                    UPDATE integration_field_conflicts
                    SET last_seen_event_id = :event,
                        local_last_manual_edit_at = :manual_at,
                        upstream_tstamp = :tstamp,
                        last_seen_at = CURRENT_TIMESTAMP
                    WHERE id = :id
                ")->execute([
                    ':event'     => $eventId,
                    ':manual_at' => $manual['created_at'] ?? null,
                    ':tstamp'    => $canonical->metadata['date_tstamp'] ?? null,
                    ':id'        => (int)$row['id'],
                ]);
                return;
            }
            $pdo->prepare("
                INSERT INTO integration_field_conflicts
                    (connection_id, practice_id, case_id, external_id, field_name,
                     first_seen_event_id, last_seen_event_id, local_last_manual_edit_at, upstream_tstamp,
                     divergence_fingerprint)
                VALUES
                    (:conn, :practice, :case, :external, :field, :event_first, :event_last, :manual_at, :tstamp,
                     :fingerprint)
                ON DUPLICATE KEY UPDATE
                     last_seen_event_id = VALUES(last_seen_event_id),
                     local_last_manual_edit_at = VALUES(local_last_manual_edit_at),
                     upstream_tstamp = VALUES(upstream_tstamp),
                     divergence_fingerprint = VALUES(divergence_fingerprint),
                     occurrence_count = occurrence_count + 1,
                     last_seen_at = CURRENT_TIMESTAMP,
                     status = 'open',
                     resolved_at = NULL,
                     resolution = NULL,
                     resolved_fingerprint = NULL,
                     resolution_detail = NULL
            ")->execute([
                ':conn' => (int)$connection['id'],
                ':practice' => (int)$connection['practice_id'],
                ':case' => $caseId,
                ':external' => $externalId,
                ':field' => $column,
                ':event_first' => $eventId,
                ':event_last' => $eventId,
                ':manual_at' => $manual['created_at'] ?? null,
                ':tstamp' => $canonical->metadata['date_tstamp'] ?? null,
                ':fingerprint' => $fingerprint,
            ]);
        } catch (Throwable $e) {
            // Pre-migration schema degrades to the prior overwrite behavior's
            // absence of conflict tracking; the skip still protects local data.
            error_log('[IntegrationEvents] field conflict record failed: ' . substr($e->getMessage(), 0, 180));
        }
    }

    /**
     * Record a deterministic ownership-rule resolution directly in the
     * resolved state - the row is the audit trail, never a review item.
     * Idempotent: repeat evaluations of an unchanged shape are no-ops, so
     * resolutions cannot flap and never generate notification noise.
     */
    private static function recordDeterministicResolution(PDO $pdo, array $connection, string $caseId, string $externalId,
                                                          string $column, string $resolution, ?string $detail,
                                                          int $eventId, CanonicalCase $canonical,
                                                          ?string $upstreamVal, ?string $localVal, array $manual = []): void {
        try {
            $fingerprint = self::divergenceFingerprint($column, $upstreamVal, $localVal);
            $existing = $pdo->prepare("
                SELECT id, status, resolution, resolved_fingerprint FROM integration_field_conflicts
                WHERE connection_id = :conn AND case_id = :case AND field_name = :field LIMIT 1
            ");
            $existing->execute([':conn' => (int)$connection['id'], ':case' => $caseId, ':field' => $column]);
            $row = $existing->fetch(PDO::FETCH_ASSOC);
            if ($row && $row['status'] === 'resolved'
                && $row['resolution'] === $resolution
                && !empty($row['resolved_fingerprint'])
                && hash_equals((string)$row['resolved_fingerprint'], $fingerprint)) {
                return; // unchanged shape; the audit row already says this
            }
            $pdo->prepare("
                INSERT INTO integration_field_conflicts
                    (connection_id, practice_id, case_id, external_id, field_name,
                     first_seen_event_id, last_seen_event_id, local_last_manual_edit_at, upstream_tstamp,
                     divergence_fingerprint, status, resolved_at, resolution, resolved_fingerprint, resolution_detail)
                VALUES
                    (:conn, :practice, :case, :external, :field, :event_first, :event_last, :manual_at, :tstamp,
                     :fingerprint, 'resolved', NOW(), :resolution, :fingerprint_res, :detail)
                ON DUPLICATE KEY UPDATE
                     last_seen_event_id = VALUES(last_seen_event_id),
                     local_last_manual_edit_at = VALUES(local_last_manual_edit_at),
                     upstream_tstamp = VALUES(upstream_tstamp),
                     divergence_fingerprint = VALUES(divergence_fingerprint),
                     occurrence_count = occurrence_count + 1,
                     last_seen_at = CURRENT_TIMESTAMP,
                     status = 'resolved',
                     resolved_at = NOW(),
                     resolution = VALUES(resolution),
                     resolved_fingerprint = VALUES(resolved_fingerprint),
                     resolution_detail = VALUES(resolution_detail)
            ")->execute([
                ':conn' => (int)$connection['id'],
                ':practice' => (int)$connection['practice_id'],
                ':case' => $caseId,
                ':external' => $externalId,
                ':field' => $column,
                ':event_first' => $eventId,
                ':event_last' => $eventId,
                ':manual_at' => $manual['created_at'] ?? null,
                ':tstamp' => $canonical->metadata['date_tstamp'] ?? null,
                ':fingerprint' => $fingerprint,
                ':fingerprint_res' => $fingerprint,
                ':resolution' => $resolution,
                ':detail' => $detail !== null ? substr($detail, 0, 250) : null,
            ]);
        } catch (Throwable $e) {
            error_log('[IntegrationEvents] deterministic resolution record failed: ' . substr($e->getMessage(), 0, 180));
        }
    }

    /**
     * V1 update synchronization for an already-imported LabCase.
     *
     * OWNERSHIP RULE: Open Dental may only write fields Open Dental owns.
     * DentaTrak-owned workflow/user data is NEVER touched here:
     *   status, case_type, assigned_to, reviewed flags (beyond the
     *   meaningful-change reset below), comments, clinical_details,
     *   tooth_shade, material, attachments, carrier/tracking, lab
     *   assignment - and patient demographics (name/DOB/gender), which are
     *   user-editable in DentaTrak and may hold intentional corrections.
     *
     * Updatable fields and their null policy:
     *   due_date                  <- DateTimeDue        null clears the field
     *   patient_appointment_date  <- AptDateTime        null keeps the stored
     *                                                     value unless the
     *                                                     removal is provable
     *                                                     (dangling link or
     *                                                     N->0 transition)
     *   notes                     <- Instructions       empty/null clears
     *   dentist_name              <- provider identity  null/empty KEEPS the
     *                                                     stored value (never
     *                                                     blank on unreadable
     *                                                     provider data)
     *
     * Change detection compares the normalized canonical value against the
     * decrypted stored value; identical values produce no write, no
     * activity entry, and no review reset.
     */
    private static function updateCaseFromCanonical(PDO $pdo, int $eventId, array $event, array $connection, CanonicalCase $canonical, string $caseId, array $mapping): array {
        $practiceId = (int)$connection['practice_id'];
        $provider   = $connection['provider'] ?? 'unknown';
        $source     = 'integration:' . $provider;

        $stmt = $pdo->prepare("
            SELECT due_date, patient_appointment_date, notes, dentist_name, status, reviewed_at
            FROM cases_cache
            WHERE case_id = :case_id AND practice_id = :practice_id
            LIMIT 1
        ");
        $stmt->execute(['case_id' => $caseId, 'practice_id' => $practiceId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            // The mapped case was deleted in DentaTrak. Never recreate it -
            // the mapping is the source of truth that this LabCase was
            // already imported.
            self::updateMappingProvenance($pdo, (int)$mapping['id'], $canonical, $eventId);
            return self::finalize($pdo, $eventId, self::STATUS_PROCESSED,
                'Mapped DentaTrak case no longer exists; update skipped.');
        }

        // The source record demonstrably exists (we just fetched it), so
        // all stale deletion evidence is cleared - the marker AND any
        // reconcile missing-observation counters must reflect current
        // upstream reality and never stack across a proven retrieval.
        self::clearDeletionEvidence($pdo, (int)$mapping['id']);

        // Self-heal the patient back-link on legacy mappings: cases imported
        // before external_parent_id was stamped pick it up on their next
        // inbound event, never overwriting an existing link.
        if (empty($mapping['external_parent_id'])
            && $canonical->externalPatientId !== null
            && $canonical->externalPatientId !== '') {
            try {
                $pdo->prepare("
                    UPDATE integration_entity_mappings
                    SET external_parent_id = :pat
                    WHERE id = :id AND external_parent_id IS NULL
                ")->execute([
                    ':pat' => (string)$canonical->externalPatientId,
                    ':id'  => (int)$mapping['id'],
                ]);
            } catch (Throwable $e) {
                // Non-critical - launch resolution still has the fallback path.
            }
        }

        // Appointment-date keep-on-absent policy (Dec 2026 incident review):
        // Open Dental cannot send an explicit "appointment unlinked" flag -
        // AptNum/PlannedAptNum simply go to 0. An absent upstream value
        // therefore only clears a stored date when there is positive
        // evidence of removal:
        //   a) a live appointment link whose record no longer resolves
        //      (transient fetch failures retry the event instead, so this
        //      means the referenced appointment is gone upstream), or
        //   b) an N -> 0 transition vs the appointment ids last recorded
        //      in the mapping provenance (link explicitly removed).
        // Never-linked upstream records keep any stored date - offices
        // routinely enter appointment dates in DentaTrak before the case
        // is scheduled in OD, and clearing them caused real data loss.
        // $priorMeta powers both removal detection below and the ownership
        // provenance comparisons; parsed once for the whole event.
        $priorMeta = json_decode((string)($mapping['metadata_json'] ?? ''), true);
        if (!is_array($priorMeta)) {
            $priorMeta = [];
        }

        $appointmentClear = false;
        if ($canonical->appointmentDate === null) {
            if ($canonical->externalAppointmentId !== null && $canonical->externalAppointmentId !== '') {
                $appointmentClear = true; // linked id, record gone upstream
            } elseif (!empty($priorMeta['apt_num']) || !empty($priorMeta['planned_apt_num'])) {
                $appointmentClear = true; // previously linked, link now removed
            }
        }

        // FIELD OWNERSHIP (Dec 2026 reconciliation redesign):
        //
        //   patient_appointment_date - Open Dental authoritative. Upstream
        //     values write through even over intentional local overrides
        //     (the appointment exists in OD; a divergent local date is
        //     stale information, not ownership). A superseded user-authored
        //     value is preserved encrypted in the case audit trail. Absent
        //     upstream never clears local data without positive removal
        //     evidence (see policy above); provable removal clears
        //     non-authored values, while authored values are kept and
        //     escalated as genuinely ambiguous for support review.
        //
        //   due_date - DentaTrak authoritative. Upstream absence never
        //     overwrites locally maintained values (the office's scheduling
        //     workflow lives here; most upstream records carry no due
        //     date). An upstream value writes only onto non-authored local
        //     content; authored local values win deterministically.
        //     Provenance-tracked explicit upstream removal clears
        //     non-authored local copies (mirroring reality) but never
        //     authored ones.
        //
        //   notes - practice-owned after initial import. Never written
        //     here, never conflicted. Upstream instruction changes after
        //     the provenance baseline are audited (encrypted content in
        //     case_activity_log) so they are visible, never silently lost.
        //
        //   dentist_name - upstream-owned display data; keep-on-absent,
        //     authored divergence escalates for review.
        //
        // All comparisons are semantic (day-precision dates,
        // whitespace-insensitive text) - textual format differences are not
        // divergence. Deterministic outcomes record resolutions in the
        // resolved state (audit rows, never review items) and only when an
        // open row actually needs closing or a supersession needs an audit
        // trail; healthy sync writes no bookkeeping noise.
        $changes = [];
        $clearedNonempty = [];
        $conflictedFields = [];
        $supersededAudit = [];
        $provenanceExtras = [];
        $activityFieldMap = [
            'due_date' => 'dueDate',
            'patient_appointment_date' => 'patientAppointmentDate',
            'notes' => 'notes',
            'dentist_name' => 'dentistName',
        ];
        $externalId = (string)($mapping['external_id'] ?? $canonical->externalCaseId);

        // Decrypt+normalize current values once; undecryptable fields are
        // left untouched rather than overwritten blind (unchanged policy).
        $encryptedCols = ['notes' => true, 'dentist_name' => true];
        $currentValues = [];
        foreach (['due_date', 'patient_appointment_date', 'notes', 'dentist_name'] as $col) {
            $raw = $row[$col] ?? null;
            if (!empty($encryptedCols[$col]) && $raw !== null && $raw !== '') {
                try {
                    $raw = PIIEncryption::decrypt($raw);
                } catch (Throwable $e) {
                    $currentValues[$col] = ['skip' => true];
                    continue;
                }
            }
            $val = is_string($raw) ? trim($raw) : $raw;
            if ($val === '') {
                $val = null;
            }
            $currentValues[$col] = ['value' => $val];
        }

        $normalizeUp = function ($raw): ?string {
            $v = is_string($raw) ? trim($raw) : $raw;
            return ($v === '' || $v === null) ? null : (string)$v;
        };

        // Authorship lookup: user-credited edits, falling back to
        // creation-time entries on manually created cases (a field left
        // blank at creation holds no intentional content).
        $authorship = function (string $column) use ($pdo, $caseId, $activityFieldMap, $currentValues): ?array {
            $field = $activityFieldMap[$column] ?? $column;
            $manual = self::manualFieldEditInfo($pdo, $caseId, $field);
            if ($manual === null && ($currentValues[$column]['value'] ?? null) !== null) {
                $manual = self::creationTimeFieldEditInfo($pdo, $caseId, $field);
            }
            return $manual;
        };

        // Resolve open conflict rows when values have semantically
        // converged; fingerprint-stamped so durability holds uniformly.
        $resolveConverged = function (string $column, ?string $up, ?string $loc) use ($pdo, $connection, $caseId): void {
            try {
                $pdo->prepare("UPDATE integration_field_conflicts SET status = 'resolved', resolved_at = NOW(), resolution = 'values_converged', resolved_fingerprint = :fp WHERE connection_id = :conn AND case_id = :case AND field_name = :field AND status <> 'resolved'")
                    ->execute([
                        ':fp'   => self::divergenceFingerprint($column, $up, $loc),
                        ':conn' => (int)$connection['id'],
                        ':case' => $caseId,
                        ':field' => $column,
                    ]);
            } catch (Throwable $ignored) {}
        };

        // Close an open row with a deterministic ownership-rule outcome.
        // Never creates rows where nothing is open - a decided divergence
        // that was never flagged needs no bookkeeping.
        $closeOpenWithRule = function (string $column, string $resolution, ?string $detail, ?string $up, ?string $loc, array $manual = []) use ($pdo, $connection, $caseId, $externalId, $eventId, $canonical): void {
            try {
                $chk = $pdo->prepare("SELECT 1 FROM integration_field_conflicts WHERE connection_id = :conn AND case_id = :case AND field_name = :field AND status <> 'resolved' LIMIT 1");
                $chk->execute([':conn' => (int)$connection['id'], ':case' => $caseId, ':field' => $column]);
                if (!$chk->fetchColumn()) {
                    return;
                }
            } catch (Throwable $e) {
                return; // pre-migration schema - nothing to close
            }
            self::recordDeterministicResolution($pdo, $connection, $caseId, $externalId,
                $column, $resolution, $detail, $eventId, $canonical, $up, $loc, $manual);
        };

        // ---- patient_appointment_date: Open Dental authoritative ---------
        $column = 'patient_appointment_date';
        $cur = $currentValues[$column];
        if (empty($cur['skip'])) {
            $curVal = $cur['value'];
            $newVal = $normalizeUp($canonical->appointmentDate);
            if (self::fieldValuesSemanticallyEqual($column, $curVal, $newVal)) {
                $resolveConverged($column, $newVal, $curVal);
            } elseif ($newVal !== null) {
                // Upstream asserts a different appointment - it wins. A
                // superseded user-authored local value is preserved in the
                // case audit trail before overwrite.
                $manual = $authorship($column);
                if ($manual !== null && $curVal !== null) {
                    $supersededAudit[$column] = $curVal;
                    self::recordDeterministicResolution($pdo, $connection, $caseId, $externalId,
                        $column, 'upstream_authoritative',
                        'Open Dental is authoritative for appointments; superseded local value preserved in case audit.',
                        $eventId, $canonical, $newVal, $curVal, $manual);
                }
                $closeOpenWithRule($column, 'upstream_authoritative',
                    'Open Dental is authoritative for appointments.', $newVal, $curVal, $manual ?? []);
                $changes[$column] = [$newVal, false];
            } else {
                // Upstream absent: never overwrite locally maintained data
                // without positive removal evidence.
                if (!$appointmentClear) {
                    $closeOpenWithRule($column, 'upstream_absent',
                        'Upstream carries no appointment assertion; locally maintained value preserved.',
                        null, $curVal);
                } elseif ($curVal !== null) {
                    $manual = $authorship($column);
                    if ($manual !== null) {
                        // Provable removal vs intentional local content -
                        // genuinely ambiguous: support review, never silent.
                        self::recordFieldConflict($pdo, $connection, $caseId, $externalId,
                            $column, $eventId, $canonical, $manual, null, $curVal);
                        $conflictedFields[] = $column;
                    } else {
                        $changes[$column] = [null, false];
                        $clearedNonempty[] = $column;
                        $closeOpenWithRule($column, 'upstream_removed',
                            'Upstream appointment link provably removed; non-authored local copy cleared.',
                            null, $curVal);
                    }
                }
            }
        }

        // ---- due_date: DentaTrak authoritative ----------------------------
        $column = 'due_date';
        $cur = $currentValues[$column];
        $provenanceExtras['due_date_present'] = $canonical->dueDate !== null;
        if (empty($cur['skip'])) {
            $curVal = $cur['value'];
            $newVal = $normalizeUp($canonical->dueDate);
            if (self::fieldValuesSemanticallyEqual($column, $curVal, $newVal)) {
                $resolveConverged($column, $newVal, $curVal);
            } elseif ($newVal !== null) {
                $manual = $authorship($column);
                if ($manual !== null) {
                    // Practice-owned content wins deterministically.
                    $closeOpenWithRule($column, 'local_authoritative',
                        'Locally maintained due date preserved; DentaTrak is authoritative for due dates.',
                        $newVal, $curVal, $manual);
                } else {
                    $changes[$column] = [$newVal, false];
                    $closeOpenWithRule($column, 'upstream_applied',
                        'Non-authored local value updated from upstream.',
                        $newVal, $curVal);
                }
            } else {
                // Upstream absent.
                $explicitRemoval = ($priorMeta['due_date_present'] ?? null) === true;
                if (!$explicitRemoval) {
                    // Mere absence is not an assertion - never overwrite,
                    // never conflict. Legacy rows close deterministically.
                    $closeOpenWithRule($column, 'upstream_absent',
                        'Upstream carries no due-date assertion; locally maintained value preserved.',
                        null, $curVal);
                } elseif ($curVal !== null) {
                    $manual = $authorship($column);
                    if ($manual !== null) {
                        // Intentional local data survives even explicit
                        // upstream removal - never overwrite user content.
                        $closeOpenWithRule($column, 'local_authoritative',
                            'Upstream due date explicitly removed; intentional local value preserved.',
                            null, $curVal, $manual);
                    } else {
                        $changes[$column] = [null, false];
                        $clearedNonempty[] = $column;
                        $closeOpenWithRule($column, 'upstream_removed',
                            'Upstream due date explicitly removed; non-authored local copy cleared.',
                            null, $curVal);
                    }
                }
            }
        }

        // ---- notes: practice-owned after initial import -------------------
        // Never overwritten, never cleared, never conflicted. The single
        // write-through case is a locally EMPTY notes field: with no
        // intentional content to protect, adopting upstream instructions is
        // pure gain (manually created cases linked after the fact). Once
        // non-empty the field is practice-owned workflow data. Upstream
        // instruction changes after the baseline are audited with encrypted
        // content so they are visible in the case history rather than
        // silently diverging. The baseline stamps silently: pre-feature
        // cases cannot distinguish pre-existing divergence from an upstream
        // change, and the reconciliation pass owns the legacy backlog.
        $upInstructions = $normalizeUp($canonical->instructions);
        $upHash = hash('sha256', (string)(self::semanticText($upInstructions) ?? ''));
        $priorNotesHash = $priorMeta['upstream_baseline_hash'] ?? null;
        $provenanceExtras['upstream_baseline_hash'] = $upHash;
        $notesCur = $currentValues['notes'] ?? ['value' => null];
        $notesAdopted = false;
        if (empty($notesCur['skip']) && ($notesCur['value'] ?? null) === null && $upInstructions !== null) {
            $changes['notes'] = [$upInstructions, true];
            $notesAdopted = true;
        }
        // Legacy open notes rows close deterministically on contact:
        // practice-owned divergence is by-design usage, never a conflict.
        $closeOpenWithRule('notes', 'practice_owned',
            'Notes are practice-owned workflow data after initial import; divergence is by design.',
            $upInstructions, $notesCur['value'] ?? null);
        // Blank-fill adoption is convergence, not divergence - no audit.
        if (!$notesAdopted && $priorNotesHash !== null && !hash_equals((string)$priorNotesHash, $upHash) && function_exists('logCaseActivity')) {
            try {
                logCaseActivity($caseId, 'integration_upstream_note', null, $row['status'] ?? null, [
                    'source'       => $source,
                    'encrypted_note' => $upInstructions !== null ? PIIEncryption::encrypt($upInstructions) : null,
                    'note'         => 'Upstream lab instructions changed; practice-owned DentaTrak notes were left unchanged.',
                ]);
            } catch (Throwable $e) {
                error_log('[IntegrationEvents] upstream-note audit failed: ' . substr($e->getMessage(), 0, 180));
            }
        }

        // ---- dentist_name: change-aware ownership, keep-on-absent ---------
        // The upstream value is the ordering provider on the lab case,
        // composed as "FName LName" from the provider record. Non-authored
        // local values track upstream by default. Once a user has authored
        // the field, the divergence origin decides deterministically:
        //   - same provider in different formatting (conservative
        //     normalization match: honorifics/credentials/order/case only -
        //     partial overlap is uncertainty, never evidence): cosmetic,
        //     the local display preference is kept literally, no write.
        //   - upstream provider value CHANGED since the previous event
        //     (provenance-tracked baseline): the divergence is upstream-
        //     originated - a legitimate reassignment or provider rename -
        //     and synchronizes through even over authored content, with the
        //     superseded value preserved encrypted in the case audit.
        //   - upstream static (or no baseline yet - fail closed toward
        //     preserving authored content): the local edit is the sole
        //     divergence source, an intentional display override that is
        //     respected. Never written, never escalated - an office
        //     normalizing how a provider's name displays is not a
        //     discrepancy. If upstream later changes, the override's
        //     subject is gone and the new assignment flows.
        $column = 'dentist_name';
        $cur = $currentValues[$column];
        $upDentistHash = hash('sha256', (string)(self::semanticText($normalizeUp($canonical->providerName)) ?? ''));
        $provenanceExtras['upstream_provider_hash'] = $upDentistHash;
        if (empty($cur['skip'])) {
            $curVal = $cur['value'];
            $newVal = $normalizeUp($canonical->providerName);
            if ($newVal !== null) {
                if (self::fieldValuesSemanticallyEqual($column, $curVal, $newVal)) {
                    $resolveConverged($column, $newVal, $curVal);
                } else {
                    $manual = $authorship($column);
                    $priorDentistHash = $priorMeta['upstream_provider_hash'] ?? null;
                    $upstreamChanged = $priorDentistHash !== null && !hash_equals((string)$priorDentistHash, $upDentistHash);
                    if ($manual !== null && samePersonNameVariant($curVal, $newVal)) {
                        // Cosmetic variant of the same provider: keep the
                        // local formatting, close any open row durably.
                        $closeOpenWithRule($column, 'same_entity_format_variant',
                            'Local and upstream values denote the same provider in different formatting; local display preference preserved.',
                            $newVal, $curVal, $manual);
                    } elseif ($manual !== null && !$upstreamChanged) {
                        // Intentional local display override against a static
                        // upstream value: respected literally, never a
                        // conflict. A missing baseline fails closed the same
                        // way - authored content is never overwritten without
                        // positive evidence that upstream moved.
                        $closeOpenWithRule($column, 'local_authoritative',
                            'Upstream provider value unchanged; intentional local display value preserved.',
                            $newVal, $curVal, $manual);
                    } else {
                        if ($manual !== null && $curVal !== null) {
                            $supersededAudit[$column] = $curVal;
                        }
                        $changes[$column] = [$newVal, true];
                        $closeOpenWithRule($column,
                            $manual !== null ? 'upstream_authoritative' : 'upstream_applied',
                            $manual !== null
                                ? 'Upstream provider assignment changed; superseded local value preserved in case audit.'
                                : 'Non-authored local value updated from upstream.',
                            $newVal, $curVal, $manual ?? []);
                    }
                }
            } elseif ($curVal !== null) {
                // Keep-on-absent, unchanged policy; legacy rows close.
                $closeOpenWithRule($column, 'upstream_absent',
                    'Upstream carries no provider assertion; locally maintained value preserved.',
                    null, $curVal);
            }
        }


        // Provenance (mapping metadata_json) updates even on a no-op event -
        // it is integration bookkeeping, not a case write. Extras carry the
        // ownership-tracking keys (due-date presence, upstream-instructions
        // baseline hash) that removal detection depends on.
        self::updateMappingProvenance($pdo, (int)$mapping['id'], $canonical, $eventId, $provenanceExtras);
        SyncEngine::touchMapping($pdo, (int)$mapping['id']);
        // Same opportunistic identity-key attachment as the import path:
        // updates keep patient/provider local-key mappings populated as
        // new external entities appear on this connection.
        if (class_exists('IntegrationOutbound')) {
            IntegrationOutbound::recordIdentityMappings($pdo, (int)$connection['id'], $canonical);
        }

        if (empty($changes)) {
            // Loop suppression: when this event's watermark is the
            // DateTStamp our own outbound write produced (recorded by
            // IntegrationOutbound::stampOutboundProvenance), the event is
            // the echo of a DentaTrak-originated change - already applied
            // remotely, so nothing local can change. The field diff above
            // still ran first, so a genuinely new remote change riding the
            // same delivery is never suppressed.
            $echo = false;
            $meta = json_decode((string)($mapping['metadata_json'] ?? ''), true);
            $outSync = is_array($meta) ? ($meta['outbound_sync'] ?? null) : null;
            if (is_array($outSync) && !empty($outSync['last_tstamp'])) {
                $echo = ($canonical->metadata['date_tstamp'] ?? null) === $outSync['last_tstamp'];
            }
            return self::finalize($pdo, $eventId, self::STATUS_PROCESSED,
                $echo
                    ? 'Echo of DentaTrak-originated write; suppressed.'
                    : (!empty($conflictedFields)
                        ? 'No fields overwritten; local edit conflict recorded.'
                        : 'No changes; case already in sync.'));
        }

        $wasReviewed = !empty($row['reviewed_at']);
        $set = ['last_update_date = :lud', 'version = version + 1'];
        $params = [
            'lud'      => date('c'),
            'case_id'  => $caseId,
            'practice' => $practiceId,
        ];
        foreach ($changes as $column => [$newVal, $encrypted]) {
            $set[] = "{$column} = :{$column}";
            $params[$column] = ($encrypted && $newVal !== null)
                ? PIIEncryption::encrypt($newVal)
                : $newVal;
        }
        if ($wasReviewed) {
            // Meaningful external change resets Needs Review, mirroring the
            // different-user reset in update-case.php. Atomically part of
            // the same write; no fake user is credited.
            $set[] = 'reviewed_at = NULL';
            $set[] = 'reviewed_by_user_id = NULL';
        }

        $changedFields = array_map(function ($col) {
            return [
                'due_date'                 => 'dueDate',
                'patient_appointment_date' => 'patientAppointmentDate',
                'notes'                    => 'notes',
                'dentist_name'             => 'dentistName',
            ][$col] ?? $col;
        }, array_keys($changes));

        try {
            $pdo->beginTransaction();
            $upd = $pdo->prepare(
                'UPDATE cases_cache SET ' . implode(', ', $set)
                . ' WHERE case_id = :case_id AND practice_id = :practice'
            );
            $upd->execute($params);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            // Atomic: a failed update wrote nothing. Retry is bounded by
            // the existing attempt cap.
            return self::scheduleRetry($pdo, $eventId, $event,
                'Case update error: ' . substr($e->getMessage(), 0, 300));
        }

        // Audit: same 'case_updated' event type as the manual edit path,
        // credited to the integration (actor null = system), field names
        // only - never values.
        if (function_exists('logCaseActivity')) {
            $activityMeta = [
                'changed_fields'    => $changedFields,
                'fields_count'      => count($changedFields),
                'cleared_nonempty'  => $clearedNonempty,
                'source'            => $source,
                'integration'       => $provider,
                'external_event_id' => $eventId,
            ];
            // Superseded user-authored values (upstream-wins ownership) are
            // preserved encrypted in the audit trail - never plaintext,
            // never lost. Support can decrypt with the application key.
            if (!empty($supersededAudit)) {
                $superseded = [];
                foreach ($supersededAudit as $col => $val) {
                    $superseded[$activityFieldMap[$col] ?? $col] = PIIEncryption::encrypt($val);
                }
                $activityMeta['superseded_local_encrypted'] = $superseded;
            }
            logCaseActivity($caseId, 'case_updated', null, $row['status'] ?? null, $activityMeta);
            if ($wasReviewed) {
                logCaseActivity($caseId, 'review_status_changed', 'reviewed', 'needs_review', [
                    'review_status' => 'needs_review',
                    'source'        => $source,
                    'reason'        => 'meaningful_change_by_integration',
                ]);
            }
        }
        if (function_exists('recordCaseUpdate')) {
            recordCaseUpdate($caseId, 'update', null, null, $practiceId, $source);
        }

        return self::finalize($pdo, $eventId, self::STATUS_PROCESSED,
            'Case updated: ' . count($changedFields) . ' field(s).');
    }

    /** Safe operator-facing note about deletion verification state. */
    private static function deletionVerificationNote(array $verification): string {
        switch ((string)($verification['status'] ?? '')) {
            case 'confirmed':
                return ' Source deletion confirmed by independent verification.';
            case 'already_confirmed':
                return ' Source deletion was already confirmed.';
            case 'evidence_recorded':
            case 'awaiting_independent_confirmation':
                return ' Deletion evidence is pending independent confirmation.';
            case 'exists':
                return ' Current upstream verification shows the record exists; no deletion evidence was retained.';
            case 'unmapped':
                return '';
            default:
                return ' Deletion evidence could not be verified and was not counted.';
        }
    }

    /**
     * Clear every piece of upstream-deletion evidence on a mapping after
     * the record was demonstrably retrieved (inbound event or reconcile
     * 'exists'): the source_deleted_at marker and the reconcile
     * missing-observation counters. Pre-migration schemas simply skip the
     * columns that do not exist yet.
     */
    public static function clearDeletionEvidence(PDO $pdo, int $mappingId): void {
        try {
            $pdo->prepare("
                UPDATE integration_entity_mappings
                SET source_deleted_at = NULL
                WHERE id = :id AND source_deleted_at IS NOT NULL
            ")->execute([':id' => $mappingId]);
        } catch (Throwable $e) {
            // Pre-migration schema (column absent) - marker unsupported.
        }
        try {
            $pdo->prepare("
                UPDATE integration_entity_mappings
                SET upstream_missing_count = 0, upstream_missing_checked_at = NULL
                WHERE id = :id AND upstream_missing_count > 0
            ")->execute([':id' => $mappingId]);
        } catch (Throwable $e) {
            // Pre-migration schema - reconcile counters unsupported.
        }
    }

    /**
     * Mark a case mapping's upstream source as deleted and record a single
     * case activity entry. The DentaTrak case itself is NEVER touched -
     * after import it is its own operational record.
     *
     * Idempotent: the UPDATE only transitions NULL -> timestamp, and the
     * activity entry is written only on that transition (rowCount > 0), so
     * replayed delete events and repeated 404s produce exactly one entry.
     *
     * Public because the deletion-reconciliation sweep
     * (IntegrationDeleteReconcile) applies the same mechanism after its
     * own multi-confirmation verification; $reason distinguishes the
     * trigger in the case-activity meta ('source_deleted' for watch
     * events/404s, 'delete_reconcile_verified' for the sweep).
     *
     * @return bool true when this call performed the first mark
     */
    public static function markSourceDeleted(PDO $pdo, int $connectionId, array $connection, string $externalId, int $eventId, string $reason = 'source_deleted'): bool {
        $mapping = SyncEngine::findMapping($pdo, $connectionId, SyncEngine::ENTITY_CASE, $externalId);
        if (!$mapping) {
            return false;
        }
        try {
            $stmt = $pdo->prepare("
                UPDATE integration_entity_mappings
                SET source_deleted_at = NOW()
                WHERE id = :id AND source_deleted_at IS NULL
            ");
            $stmt->execute([':id' => (int)$mapping['id']]);
        } catch (Throwable $e) {
            // Pre-migration schema (column absent) must not break event
            // processing - the delete is still finalized below.
            error_log('[IntegrationEvents] source_deleted_at unavailable: ' . $e->getMessage());
            return false;
        }
        if ($stmt->rowCount() === 0) {
            return false; // already marked - replay
        }

        $caseId = $mapping['internal_id'] ?? null;
        if ($caseId && function_exists('logCaseActivity')) {
            logCaseActivity((string)$caseId, 'source_deleted', null, null, [
                'source'            => 'integration:' . ($connection['provider'] ?? 'unknown'),
                'integration'       => $connection['provider'] ?? 'unknown',
                'external_event_id' => $eventId,
                'reason'            => $reason,
            ]);
        }
        return true;
    }

    // ----------------------------------------------------------------------
    // Historical backfill (admin-initiated existing-LabCase import)
    // ----------------------------------------------------------------------
    //
    // The LabCases list endpoint has no server-side date filter (documented
    // params: PatNum, LaboratoryNum, AptNum, PlannedAptNum, ProvNum), so a
    // bounded window is enforced by scanning pages and filtering on the
    // row's DateTimeCreated (DateTStamp fallback) client-side.
    //
    // To keep the admin's browser request instant and to reuse the existing
    // claim/retry machinery, enumeration runs as 'labcase_scan' events in
    // the queue - one page per event, chaining the next offset until a
    // short page ends the scan. Each in-scope LabCaseNum becomes a normal
    // 'labcase' event (dedup key "bf:{run}:{num}") that flows through the
    // exact same fetch -> normalize -> exact-once import path as a live
    // webhook event. Backfill therefore can never duplicate a live-imported
    // case or resurrect a deliberately deleted one.
    // ----------------------------------------------------------------------

    /**
     * Begin an admin-initiated historical import. Enqueues the first scan
     * event; returns ['run_id' => int]. Throws RuntimeException when a
     * backfill is already running for this connection.
     */
    public static function startBackfill(PDO $pdo, array $connection, int $scopeDays): int {
        if (!in_array($scopeDays, self::BACKFILL_SCOPES, true)) {
            throw new InvalidArgumentException('Unsupported import range.');
        }
        $connectionId = (int)$connection['id'];
        $lockName = 'integration_backfill_start_' . $connectionId;
        $lock = $pdo->prepare('SELECT GET_LOCK(:n, 5)');
        $lock->execute([':n' => $lockName]);
        if ((int)$lock->fetchColumn() !== 1) {
            throw new RuntimeException('An import is already being started.');
        }
        try {
            // The check and run/config/initial-event creation are serialized
            // per connection. Concurrent admins therefore cannot create two
            // competing scans; one receives the explicit in-progress error.
            if (self::backfillInProgress($pdo, $connectionId)) {
                throw new RuntimeException('An import is already in progress.');
            }

            $runId = SyncEngine::beginRun($pdo, $connectionId, SyncEngine::RUN_BACKFILL);
            $startedAt = gmdate('Y-m-d H:i:s');
            self::updateBackfillConfig($pdo, $connectionId, [
                'run_id'             => $runId,
                'scope_days'         => $scopeDays,
                'phase'              => 'preview_scan',
                'started_at'         => $startedAt,
                'cutoff_at'          => gmdate('Y-m-d H:i:s', time() - $scopeDays * 86400),
                'scan_finished_at'   => null,
                'scan_complete'      => false,
                'confirmed_at'       => null,
                'import_finished_at' => null,
                'checkpoint'         => [
                    'next_offset'  => 0,
                    'pages'        => 0,
                    'rows_scanned' => 0,
                    'eligible'     => 0,
                    'updated_at'   => $startedAt,
                ],
                'error'              => null,
            ]);

            self::record($pdo, $connectionId, self::EVENT_ENTITY_LABCASE_SCAN,
                '0', self::scanDedupKey($runId, $scopeDays, 0), null);
            return $runId;
        } finally {
            try {
                $pdo->prepare('SELECT RELEASE_LOCK(:n)')->execute([':n' => $lockName]);
            } catch (Throwable $ignored) {}
        }
    }

    /** Dedup key for one scan-page event: "bfscan:{run}:{scope}:{offset}". */
    private static function scanDedupKey(int $runId, int $scopeDays, int $offset): string {
        return "bfscan:{$runId}:{$scopeDays}:{$offset}";
    }

    /** Dedup key for one backfilled LabCase event: "bf:{run}:{labCaseNum}". */
    private static function backfillDedupKey(int $runId, string $labCaseNum): string {
        return "bf:{$runId}:{$labCaseNum}";
    }

    /**
     * True while any event belonging to the latest backfill run is still
     * pending - covers scanning, queued case imports, and retries. A run
     * whose events all finalized (or failed permanently) never blocks a
     * new import, so an abandoned run self-heals.
     */
    public static function backfillInProgress(PDO $pdo, int $connectionId): bool {
        $config = self::getBackfillConfig(
            IntegrationManager::findConnection($pdo, $connectionId) ?? []
        );
        $runId = (int)($config['run_id'] ?? 0);
        if ($runId <= 0) {
            return false;
        }
        $stmt = $pdo->prepare("
            SELECT 1 FROM integration_external_events
            WHERE connection_id = :id
              AND status IN (:received, :processing)
              AND (provider_event_id LIKE :scan OR provider_event_id LIKE :cases)
            LIMIT 1
        ");
        $stmt->execute([
            ':id'        => $connectionId,
            ':received'  => self::STATUS_RECEIVED,
            ':processing'=> self::STATUS_PROCESSING,
            ':scan'      => "bfscan:{$runId}:%",
            ':cases'     => "bf:{$runId}:%",
        ]);
        return (bool)$stmt->fetchColumn();
    }

    /** The config_json.backfill block, or null when never imported. */
    public static function getBackfillConfig(array $connection): ?array {
        $config = json_decode((string)($connection['config_json'] ?? ''), true);
        $bf = is_array($config) ? ($config['backfill'] ?? null) : null;
        return is_array($bf) ? $bf : null;
    }

    /** Merge fields into config_json.backfill (non-secret bookkeeping). */
    public static function updateBackfillConfig(PDO $pdo, int $connectionId, array $fields): void {
        IntegrationManager::patchConfigFields($pdo, $connectionId, 'backfill', $fields);
    }

    /** True when the durable preview ledger migration is available. */
    private static function backfillLedgerAvailable(PDO $pdo): bool {
        static $available = null;
        if ($available !== null) {
            return $available;
        }
        try {
            $pdo->query('SELECT 1 FROM integration_backfill_rows LIMIT 1');
            $available = true;
        } catch (Throwable $e) {
            $available = false;
        }
        return $available;
    }

    /** Configured scan resource ceiling (test/ops override, bounded). */
    private static function backfillMaxRows(): int {
        return max(100, min(1000000, (int)(getenv('INTEGRATION_BACKFILL_MAX_ROWS') ?: self::BACKFILL_MAX_ROWS)));
    }

    /** Exact ledger totals; authoritative even when a worker dies mid-page. */
    private static function backfillLedgerTotals(PDO $pdo, int $connectionId, int $runId): array {
        $zero = ['rows' => 0, 'eligible' => 0, 'skipped' => 0, 'pages' => 0];
        if (!self::backfillLedgerAvailable($pdo)) {
            return $zero;
        }
        try {
            $stmt = $pdo->prepare("
                SELECT COUNT(*) rows_total,
                       COUNT(DISTINCT scan_offset) pages_total,
                       SUM(CASE WHEN eligibility = 'eligible' THEN 1 ELSE 0 END) eligible_total,
                       SUM(CASE WHEN eligibility <> 'eligible' THEN 1 ELSE 0 END) skipped_total
                FROM integration_backfill_rows
                WHERE connection_id = :conn AND sync_run_id = :run
            ");
            $stmt->execute([':conn' => $connectionId, ':run' => $runId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
            return [
                'rows' => (int)($row['rows_total'] ?? 0),
                'eligible' => (int)($row['eligible_total'] ?? 0),
                'skipped' => (int)($row['skipped_total'] ?? 0),
                'pages' => (int)($row['pages_total'] ?? 0),
            ];
        } catch (Throwable $e) {
            return $zero;
        }
    }

    /** Operational lifecycle shape derived only from upstream timestamps. */
    private static function backfillLifecycleState(CanonicalCase $canonical): string {
        $meta = $canonical->metadata;
        if (!empty($meta['date_time_checked'])) {
            return 'checked';
        }
        if (!empty($meta['date_time_recd'])) {
            return 'received';
        }
        if (!empty($meta['date_time_sent'])) {
            return 'sent';
        }
        return 'no_lifecycle';
    }

    /**
     * Record one scanned upstream row in the durable preview ledger.
     * INSERT IGNORE makes a retried scan page idempotent; the return value
     * tells the caller whether this row had not been accounted for yet.
     */
    private static function ledgerBackfillRow(PDO $pdo, int $connectionId, int $runId, int $offset, int $index,
                                              ?CanonicalCase $canonical, string $eligibility, ?string $importStatus = null): bool {
        if (!self::backfillLedgerAvailable($pdo)) {
            return true; // pre-migration degradation: queue behavior still works
        }
        $externalId = $canonical !== null && $canonical->externalCaseId !== null && $canonical->externalCaseId !== ''
            ? (string)$canonical->externalCaseId : null;
        $rowKey = $externalId !== null ? 'case:' . $externalId : 'row:' . $offset . ':' . $index;
        $status = $importStatus ?? ($eligibility === 'eligible' ? 'previewed' : 'not_eligible');
        $mappingExists = false;
        if ($externalId !== null && $eligibility === 'eligible') {
            $mappingExists = SyncEngine::findMapping($pdo, $connectionId, SyncEngine::ENTITY_CASE, $externalId) !== null;
        }
        try {
            $stmt = $pdo->prepare("
                INSERT IGNORE INTO integration_backfill_rows
                    (connection_id, sync_run_id, row_key, external_id, scan_offset, eligibility,
                     lifecycle_state, upstream_created_at, upstream_tstamp, upstream_due_date, was_present, import_status)
                VALUES
                    (:conn, :run, :row_key, :external_id, :scan_offset, :eligibility,
                     :lifecycle, :created, :tstamp, :due, :was_present, :status)
            ");
            $stmt->execute([
                ':conn'        => $connectionId,
                ':run'         => $runId,
                ':row_key'     => substr(hash('sha256', $rowKey), 0, 64),
                ':external_id' => $externalId,
                ':scan_offset' => $offset,
                ':eligibility' => $eligibility,
                ':lifecycle'   => $canonical !== null ? self::backfillLifecycleState($canonical) : 'unknown',
                ':created'     => $canonical !== null ? ($canonical->metadata['date_time_created'] ?? null) : null,
                ':tstamp'      => $canonical !== null ? ($canonical->metadata['date_tstamp'] ?? null) : null,
                ':due'         => $canonical !== null ? $canonical->dueDate : null,
                ':was_present' => $mappingExists ? 1 : 0,
                ':status'      => $status,
            ]);
            return $stmt->rowCount() > 0;
        } catch (Throwable $e) {
            error_log('[IntegrationEvents] backfill ledger write skipped: ' . substr($e->getMessage(), 0, 160));
            return true;
        }
    }

    /** Whether any manually-created, unmapped case can still create ambiguity. */
    private static function hasUnmappedManualCases(PDO $pdo, int $connectionId, int $practiceId): bool {
        try {
            $stmt = $pdo->prepare("
                SELECT 1 FROM cases_cache c
                WHERE c.practice_id = :p AND c.archived = 0 AND c.created_by_user_id IS NOT NULL
                  AND NOT EXISTS (
                      SELECT 1 FROM integration_entity_mappings m
                      WHERE m.connection_id = :c AND m.internal_id = c.case_id)
                LIMIT 1
            ");
            $stmt->execute([':p' => $practiceId, ':c' => $connectionId]);
            return (bool)$stmt->fetchColumn();
        } catch (Throwable $e) {
            return true; // fail closed into detailed review when schema is uncertain
        }
    }

    /** Merge scan checkpoint progress into config_json.backfill. */
    private static function updateBackfillCheckpoint(PDO $pdo, int $connectionId, array $checkpoint): void {
        $connection = IntegrationManager::findConnection($pdo, $connectionId) ?? [];
        $bf = self::getBackfillConfig($connection) ?? [];
        $current = is_array($bf['checkpoint'] ?? null) ? $bf['checkpoint'] : [];
        $checkpoint['updated_at'] = gmdate('Y-m-d H:i:s');
        self::updateBackfillConfig($pdo, $connectionId, [
            'checkpoint' => array_merge($current, $checkpoint),
        ]);
    }

    /** Persist one PHI-free recovery-history row, best-effort. */
    public static function recordRecoveryAction(PDO $pdo, int $connectionId, int $practiceId, string $actionType,
                                                string $targetType, string $targetId, string $status,
                                                string $actorType = 'system', ?int $actorUserId = null, array $detail = []): void {
        try {
            if (!empty($detail)) {
                SyncEngine::assertDetailSafe($detail);
            }
            $pdo->prepare("
                INSERT INTO integration_recovery_actions
                    (connection_id, practice_id, action_type, target_type, target_id, status,
                     actor_type, actor_user_id, detail_json)
                VALUES
                    (:conn, :practice, :action, :target_type, :target_id, :status,
                     :actor_type, :actor_user, :detail)
            ")->execute([
                ':conn' => $connectionId,
                ':practice' => $practiceId,
                ':action' => substr($actionType, 0, 48),
                ':target_type' => substr($targetType, 0, 32),
                ':target_id' => substr($targetId, 0, 128),
                ':status' => substr($status, 0, 24),
                ':actor_type' => substr($actorType, 0, 16),
                ':actor_user' => $actorUserId,
                ':detail' => !empty($detail) ? json_encode($detail) : null,
            ]);
        } catch (Throwable $e) {
            // Recovery history is important but must never block recovery.
        }
    }

    /**
     * Update the durable row outcome for a confirmed import event. The
     * event id itself carries the authoritative bf:{run}:{external} key.
     */
    private static function updateBackfillRowFromEvent(PDO $pdo, array $event, string $status): void {
        if (!self::backfillLedgerAvailable($pdo)
            || !preg_match('/^bf:(\d+):(.+)$/', (string)($event['provider_event_id'] ?? ''), $m)) {
            return;
        }
        try {
            $pdo->prepare("
                UPDATE integration_backfill_rows
                SET import_status = :status, event_id = :event
                WHERE sync_run_id = :run AND external_id = :external
            ")->execute([
                ':status' => $status,
                ':event' => (int)$event['id'],
                ':run' => (int)$m[1],
                ':external' => (string)$m[2],
            ]);
        } catch (Throwable $e) { /* ledger degradation never blocks import */ }
    }

    /**
     * Close a confirmed import run only when the scan is complete AND every
     * queued case event has reached a terminal state. This is the completion
     * verification guard: a finished scan alone is never reported as a
     * successful import.
     */
    private static function finalizeBackfillRunIfComplete(PDO $pdo, int $connectionId, int $runId): void {
        $connection = IntegrationManager::findConnection($pdo, $connectionId) ?? [];
        $bf = self::getBackfillConfig($connection) ?? [];
        if ((int)($bf['run_id'] ?? 0) !== $runId || empty($bf['scan_complete']) || empty($bf['confirmed_at'])) {
            return;
        }
        $stmt = $pdo->prepare("
            SELECT
              SUM(CASE WHEN status IN ('received','processing') THEN 1 ELSE 0 END) pending,
              SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) failed
            FROM integration_external_events
            WHERE connection_id = :conn AND provider_event_id LIKE :prefix
        ");
        $stmt->execute([':conn' => $connectionId, ':prefix' => "bf:{$runId}:%"]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
        if ((int)($row['pending'] ?? 0) > 0) {
            return;
        }
        $failed = (int)($row['failed'] ?? 0);
        if ($failed > 0) {
            SyncEngine::failRun($pdo, $runId, $failed . ' imported case event(s) failed terminal processing.');
            self::updateBackfillConfig($pdo, $connectionId, [
                'error' => $failed . ' imported case event(s) failed terminal processing.',
            ]);
            IntegrationAlerts::raise($pdo, $connectionId, (int)($connection['practice_id'] ?? 0),
                IntegrationHealth::ALERT_BACKFILL_FAILED, IntegrationAlerts::SEVERITY_CRITICAL,
                'Historical import completed with failures',
                $failed . ' confirmed historical import event(s) failed terminal processing; the import is not being reported as successful.',
                'Review the failed events and retry eligible failures before starting another import preview.');
        } else {
            SyncEngine::completeRun($pdo, $runId);
            self::updateBackfillConfig($pdo, $connectionId, [
                'import_finished_at' => gmdate('Y-m-d H:i:s'),
                'phase' => 'completed',
            ]);
            if (IntegrationAlerts::resolve($pdo, $connectionId, IntegrationHealth::ALERT_BACKFILL_FAILED, 'auto_recovered') > 0) {
                IntegrationAlerts::recovered($pdo, $connectionId, (int)($connection['practice_id'] ?? 0),
                    IntegrationHealth::ALERT_RECOVERED, 'Historical import recovered',
                    'The confirmed historical import completed without terminal event failures.');
            }
        }
    }

    /**
     * Process one scan-page event: fetch a single /labcases page, enqueue a
     * 'labcase' event for every row inside the requested window, then chain
     * the next page (or mark the scan finished on a short page). One page
     * per event keeps each worker invocation cheap and naturally paces the
     * rate-limited API (~1 req/5s) across scheduler ticks.
     */
    private static function processScanEvent(PDO $pdo, int $eventId, array $event, array $connection, $adapter, array $credentials): array {
        if (!method_exists($adapter, 'listLabCases')) {
            return self::finalize($pdo, $eventId, self::STATUS_FAILED,
                'Adapter cannot list external records.');
        }
        if (!preg_match('/^bfscan:(\d+):(\d+):(\d+)$/', (string)$event['provider_event_id'], $m)) {
            return self::finalize($pdo, $eventId, self::STATUS_FAILED,
                'Malformed scan event.');
        }
        $runId     = (int)$m[1];
        $scopeDays = (int)$m[2];
        $offset    = (int)$m[3];
        $connectionId = (int)$connection['id'];

        try {
            $page = $adapter->listLabCases($credentials, [], $offset);
        } catch (Throwable $e) {
            $out = self::handleFetchFailure($pdo, $eventId, $event, $e);
            if ($out['outcome'] === 'failed') {
                self::updateBackfillConfig($pdo, $connectionId, [
                    'error' => 'Scan stopped: ' . substr($e->getMessage(), 0, 300),
                    'scan_complete' => false,
                ]);
                SyncEngine::failRun($pdo, $runId, 'Scan failed: ' . substr($e->getMessage(), 0, 300));
                self::recordRecoveryAction($pdo, $connectionId, (int)$connection['practice_id'],
                    'backfill_scan_failed', 'sync_run', (string)$runId, 'failed');
                IntegrationAlerts::raise($pdo, $connectionId, (int)$connection['practice_id'],
                    IntegrationHealth::ALERT_BACKFILL_FAILED, IntegrationAlerts::SEVERITY_CRITICAL,
                    'Historical import scan failed permanently',
                    'A historical import preview could not complete upstream enumeration and requires review before a new preview is started.',
                    'Check connection health and upstream availability, then start a new read-only preview.');
            }
            return $out;
        }
        if (!is_array($page)) {
            return self::finalize($pdo, $eventId, self::STATUS_FAILED,
                'External record list was malformed.');
        }

        $currentConnection = IntegrationManager::findConnection($pdo, $connectionId) ?? $connection;
        $bf = self::getBackfillConfig($currentConnection) ?? [];
        $checkpoint = is_array($bf['checkpoint'] ?? null) ? $bf['checkpoint'] : [];
        $cutoff = (string)($bf['cutoff_at'] ?? gmdate('Y-m-d H:i:s', time() - $scopeDays * 86400));
        $newRows = 0;
        $newSkipped = 0;
        $newEligible = 0;
        $index = 0;

        foreach ($page as $raw) {
            $index++;
            $canonical = null;
            $eligibility = 'malformed';
            if (is_array($raw)) {
                try {
                    $canonical = $adapter->normalizeCase($raw);
                    $labCaseNum = $canonical->externalCaseId;
                    if ($labCaseNum === null || $labCaseNum === '') {
                        $eligibility = 'missing_id';
                    } else {
                        $created = $canonical->metadata['date_time_created']
                            ?? $canonical->metadata['date_tstamp']
                            ?? null;
                        if ($created === null) {
                            $eligibility = 'undated';
                        } elseif (strcmp((string)$created, $cutoff) < 0) {
                            $eligibility = 'outside_window';
                        } else {
                            $eligibility = 'eligible';
                        }
                    }
                } catch (Throwable $e) {
                    $canonical = null;
                    $eligibility = 'malformed';
                }
            }

            $previewStatus = null;
            if ($eligibility === 'eligible' && $canonical !== null
                && !SyncEngine::findMapping($pdo, $connectionId, SyncEngine::ENTITY_CASE, (string)$canonical->externalCaseId)
                && self::hasUnmappedManualCases($pdo, $connectionId, (int)$connection['practice_id'])) {
                // The list row lacks patient identity, so only in the rare
                // case that unmapped manual cases exist do we hydrate the
                // upstream record for read-only duplicate analysis. Any
                // failure aborts/retries the scan; a guessed preview is not
                // acceptable as a complete preview.
                try {
                    $detailRow = $adapter->getLabCase($credentials, (string)$canonical->externalCaseId);
                    if (!is_array($detailRow)) {
                        throw new RuntimeException('Duplicate review could not read an upstream case.');
                    }
                    $support = self::fetchSupportingResources($adapter, $credentials, $detailRow);
                    if ($support instanceof Throwable) {
                        throw $support;
                    }
                    $fullCanonical = $adapter->normalizeCase($support);
                    if (!empty(IntegrationHealth::findCandidateCases($pdo, $connectionId, (int)$connection['practice_id'], $fullCanonical))) {
                        $previewStatus = 'review_required';
                    }
                } catch (Throwable $reviewError) {
                    $out = self::handleFetchFailure($pdo, $eventId, $event, $reviewError);
                    if ($out['outcome'] === 'failed') {
                        self::updateBackfillConfig($pdo, $connectionId, [
                            'error' => 'Preview duplicate review failed; scan is incomplete.',
                            'scan_complete' => false,
                        ]);
                        SyncEngine::failRun($pdo, $runId, 'Preview duplicate review failed.');
                    }
                    return $out;
                }
            }
            $inserted = self::ledgerBackfillRow($pdo, $connectionId, $runId, $offset, $index, $canonical, $eligibility, $previewStatus);
            if ($inserted) {
                $newRows++;
                if ($eligibility === 'eligible') {
                    $newEligible++;
                } else {
                    $newSkipped++;
                }
            }
        }

        $pageCount = count($page);

        // Ledger aggregates are authoritative. If a worker dies after row
        // ledger writes but before checkpoint/counter updates, the retried
        // page cannot double-count or lose those rows; a replay after a
        // committed checkpoint is likewise idempotent.
        $totals = self::backfillLedgerTotals($pdo, $connectionId, $runId);
        if ($totals['rows'] > 0) {
            $rowsScanned = $totals['rows'];
            $eligibleTotal = $totals['eligible'];
            $pagesScanned = $totals['pages'];
            $pdo->prepare("UPDATE integration_sync_runs SET cases_seen = :seen, cases_skipped = :skipped WHERE id = :id")
                ->execute([':seen' => $rowsScanned, ':skipped' => $totals['skipped'], ':id' => $runId]);
        } else {
            // Pre-migration degradation keeps the old best-effort counters.
            if ($newRows > 0) {
                SyncEngine::incrementRunCounter($pdo, $runId, 'cases_seen', $newRows);
            }
            if ($newSkipped > 0) {
                SyncEngine::incrementRunCounter($pdo, $runId, 'cases_skipped', $newSkipped);
            }
            $rowsScanned = (int)($checkpoint['rows_scanned'] ?? 0) + $newRows;
            $eligibleTotal = (int)($checkpoint['eligible'] ?? 0) + $newEligible;
            $pagesScanned = (int)($checkpoint['pages'] ?? 0) + 1;
        }
        $nextOffset = $offset + $pageCount;
        self::updateBackfillCheckpoint($pdo, $connectionId, [
            'next_offset'  => $nextOffset,
            'pages'        => $pagesScanned,
            'rows_scanned' => $rowsScanned,
            'eligible'     => $eligibleTotal,
        ]);

        if ($pageCount >= self::BACKFILL_PAGE_LIMIT) {
            if ($rowsScanned >= self::backfillMaxRows()) {
                $message = 'Scan stopped at the configured resource safeguard before upstream inventory completion.';
                self::updateBackfillConfig($pdo, $connectionId, [
                    'error' => $message,
                    'scan_complete' => false,
                ]);
                SyncEngine::failRun($pdo, $runId, $message);
                self::recordRecoveryAction($pdo, $connectionId, (int)$connection['practice_id'],
                    'backfill_scan_resource_limit', 'sync_run', (string)$runId, 'failed', 'system', null, [
                        'rows' => $rowsScanned,
                    ]);
                IntegrationAlerts::raise($pdo, $connectionId, (int)$connection['practice_id'],
                    IntegrationHealth::ALERT_BACKFILL_FAILED, IntegrationAlerts::SEVERITY_CRITICAL,
                    'Historical import scan stopped',
                    'A historical import preview reached the configured resource safeguard before completing upstream enumeration.',
                    'Review upstream inventory size and resource limits, then start a new preview when safe.');
                return self::finalize($pdo, $eventId, self::STATUS_FAILED, $message);
            }
            self::record($pdo, $connectionId, self::EVENT_ENTITY_LABCASE_SCAN,
                (string)$nextOffset, self::scanDedupKey($runId, $scopeDays, $nextOffset), null);
            return self::finalize($pdo, $eventId, self::STATUS_PROCESSED,
                "Scanned {$pageCount} record(s); continuing.");
        }

        // A short page is the only valid completion signal. The preview is
        // explicitly not import authorization: rows remain ledger entries
        // until an admin confirms the completed preview.
        self::updateBackfillConfig($pdo, $connectionId, [
            'scan_finished_at' => gmdate('Y-m-d H:i:s'),
            'scan_complete' => true,
            'phase' => 'preview_ready',
            'error' => null,
        ]);
        SyncEngine::markRunAwaitingConfirmation($pdo, $runId);
        self::recordRecoveryAction($pdo, $connectionId, (int)$connection['practice_id'],
            'backfill_preview_completed', 'sync_run', (string)$runId, 'awaiting_confirmation', 'system', null, [
                'rows' => $rowsScanned,
                'eligible' => $eligibleTotal,
            ]);
        if (IntegrationAlerts::resolve($pdo, $connectionId, IntegrationHealth::ALERT_BACKFILL_FAILED, 'auto_recovered') > 0) {
            IntegrationAlerts::recovered($pdo, $connectionId, (int)$connection['practice_id'],
                IntegrationHealth::ALERT_RECOVERED, 'Historical import scan recovered',
                'A subsequent historical import preview completed upstream enumeration successfully.');
        }
        return self::finalize($pdo, $eventId, self::STATUS_PROCESSED,
            "Preview scan complete; {$eligibleTotal} eligible case(s) found.");
    }

    /**
     * Confirm a completed preview and queue exactly the eligible ledger rows
     * for import. Confirmation is idempotent: event dedup keys and the
     * exact-once mapping reservation make repeated requests harmless.
     *
     * @return array{success:bool,message:string,queued:int}
     */
    public static function confirmBackfill(PDO $pdo, array $connection, ?int $actorUserId = null): array {
        $connectionId = (int)$connection['id'];
        $bf = self::getBackfillConfig($connection) ?? [];
        $runId = (int)($bf['run_id'] ?? 0);
        if ($runId <= 0 || empty($bf['scan_complete']) || empty($bf['scan_finished_at']) || !empty($bf['error'])) {
            return ['success' => false, 'message' => 'No complete import preview is available.', 'queued' => 0];
        }

        // A preview is a point-in-time authorization artifact. Beyond the
        // bounded freshness window it cannot be confirmed because new rows
        // may have entered the rolling lookback; the admin must start a new
        // preview. Even within the window, confirmation performs an upstream
        // positive read and every queued import re-fetches its current row
        // before applying anything, so deletion/update races fail closed.
        $previewTtl = max(3600, min(7 * 86400, (int)(getenv('INTEGRATION_BACKFILL_PREVIEW_TTL_SEC') ?: 86400)));
        $finishedAt = strtotime((string)$bf['scan_finished_at']) ?: 0;
        if ($finishedAt <= 0 || time() - $finishedAt > $previewTtl) {
            self::updateBackfillConfig($pdo, $connectionId, [
                'scan_complete' => false,
                'error' => 'Import preview expired before confirmation. Start a new preview.',
            ]);
            self::recordRecoveryAction($pdo, $connectionId, (int)$connection['practice_id'],
                'backfill_preview_expired', 'sync_run', (string)$runId, 'rejected', 'system', $actorUserId);
            return ['success' => false, 'message' => 'The import preview expired. Start a new preview.', 'queued' => 0];
        }
        try {
            $adapter = IntegrationManager::getAdapter($connection);
            $credentials = IntegrationManager::getConnectionCredentials($pdo, $connectionId);
            if (!method_exists($adapter, 'listLabCases')) {
                return ['success' => false, 'message' => 'This provider cannot revalidate import previews.', 'queued' => 0];
            }
            $adapter->listLabCases($credentials, [], 0);
        } catch (Throwable $e) {
            return ['success' => false, 'message' => 'Open Dental could not be revalidated; try confirmation again after connectivity recovers.', 'queued' => 0];
        }

        if (!self::backfillLedgerAvailable($pdo)) {
            return ['success' => false, 'message' => 'Import preview storage is unavailable.', 'queued' => 0];
        }

        $stmt = $pdo->prepare("
            SELECT external_id FROM integration_backfill_rows
            WHERE sync_run_id = :run AND connection_id = :conn
              AND eligibility = 'eligible' AND external_id IS NOT NULL
            ORDER BY scan_offset ASC, id ASC
        ");
        $stmt->execute([':run' => $runId, ':conn' => $connectionId]);
        $externalIds = $stmt->fetchAll(PDO::FETCH_COLUMN) ?: [];

        $queued = 0;
        foreach ($externalIds as $externalId) {
            $result = self::record($pdo, $connectionId, self::EVENT_ENTITY_LABCASE,
                (string)$externalId, self::backfillDedupKey($runId, (string)$externalId), null);
            if ($result['id'] !== null) {
                $event = self::findEvent($pdo, (int)$result['id']);
                if ($event) {
                    self::updateBackfillRowFromEvent($pdo, $event, 'queued');
                }
                $queued++;
            } else {
                $existingEvent = $pdo->prepare("
                    SELECT * FROM integration_external_events
                    WHERE connection_id = :conn AND provider_event_id = :key LIMIT 1
                ");
                $existingEvent->execute([
                    ':conn' => $connectionId,
                    ':key' => self::backfillDedupKey($runId, (string)$externalId),
                ]);
                $event = $existingEvent->fetch(PDO::FETCH_ASSOC);
                if ($event) {
                    self::updateBackfillRowFromEvent($pdo, $event, (string)$event['status']);
                }
            }
        }

        $alreadyConfirmed = !empty($bf['confirmed_at']);
        if (!$alreadyConfirmed) {
            $pdo->prepare("UPDATE integration_sync_runs SET status = :status, finished_at = NULL WHERE id = :id")
                ->execute([':status' => SyncEngine::RUN_STATUS_RUNNING, ':id' => $runId]);
        }
        self::updateBackfillConfig($pdo, $connectionId, [
            'confirmed_at' => $bf['confirmed_at'] ?? gmdate('Y-m-d H:i:s'),
            'phase' => 'import_running',
        ]);
        self::recordRecoveryAction($pdo, $connectionId, (int)$connection['practice_id'],
            'backfill_import_confirmed', 'sync_run', (string)$runId,
            $alreadyConfirmed ? 'duplicate_confirmation' : 'confirmed',
            $actorUserId !== null ? 'admin' : 'system', $actorUserId, [
                'eligible' => count($externalIds),
                'queued' => $queued,
            ]);
        self::finalizeBackfillRunIfComplete($pdo, $connectionId, $runId);
        return ['success' => true, 'message' => 'Import confirmed.', 'queued' => $queued];
    }

    /**
     * UI-facing summary of the most recent backfill for a connection, or
     * null when no import has ever run. Counts derive from the queued event
     * rows so they are always consistent with reality:
     *   imported - processed events that created a case (no stored message)
     *   existing - processed events that found an existing mapping/case
     *   skipped  - entity_gone (deleted upstream before import)
     *   failed   - terminally failed events
     *   pending  - still queued/processing
     */
    public static function backfillProjection(PDO $pdo, array $connection): ?array {
        $bf = self::getBackfillConfig($connection);
        if ($bf === null || empty($bf['run_id'])) {
            return null;
        }
        $runId = (int)$bf['run_id'];

        $stmt = $pdo->prepare("
            SELECT
                SUM(CASE WHEN status IN ('received','processing') THEN 1 ELSE 0 END) AS pending,
                SUM(CASE WHEN status = 'processed' AND (last_error IS NULL OR last_error = '') THEN 1 ELSE 0 END) AS imported,
                SUM(CASE WHEN status = 'processed' AND last_error IS NOT NULL AND last_error <> '' THEN 1 ELSE 0 END) AS existing,
                SUM(CASE WHEN status = 'entity_gone' THEN 1 ELSE 0 END) AS skipped,
                SUM(CASE WHEN status = 'held' THEN 1 ELSE 0 END) AS held,
                SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) AS failed
            FROM integration_external_events
            WHERE connection_id = :id AND provider_event_id LIKE :prefix
        ");
        $stmt->execute([':id' => (int)$connection['id'], ':prefix' => "bf:{$runId}:%"]);
        $c = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

        $scanStmt = $pdo->prepare("
            SELECT COUNT(*) FROM integration_external_events
            WHERE connection_id = :id AND provider_event_id LIKE :prefix
              AND status IN ('received','processing')
        ");
        $scanStmt->execute([':id' => (int)$connection['id'], ':prefix' => "bfscan:{$runId}:%"]);
        $scanPending = (int)$scanStmt->fetchColumn();
        $pending = (int)($c['pending'] ?? 0);

        $ledger = [
            'rows_scanned' => 0, 'eligible' => 0, 'already_present' => 0,
            'completed' => 0, 'potential_duplicates' => 0,
            'lifecycle' => ['checked' => 0, 'received' => 0, 'sent' => 0, 'no_lifecycle' => 0, 'unknown' => 0],
        ];
        if (self::backfillLedgerAvailable($pdo)) {
            try {
                $agg = $pdo->prepare("
                    SELECT
                      COUNT(*) rows_scanned,
                      SUM(CASE WHEN eligibility = 'eligible' THEN 1 ELSE 0 END) eligible,
                      SUM(CASE WHEN eligibility = 'eligible' AND was_present = 1 THEN 1 ELSE 0 END) already_present,
                      SUM(CASE WHEN eligibility = 'eligible' AND lifecycle_state = 'checked' THEN 1 ELSE 0 END) completed,
                      SUM(CASE WHEN eligibility = 'eligible' AND lifecycle_state = 'checked' THEN 1 ELSE 0 END) checked_count,
                      SUM(CASE WHEN eligibility = 'eligible' AND lifecycle_state = 'received' THEN 1 ELSE 0 END) received_count,
                      SUM(CASE WHEN eligibility = 'eligible' AND lifecycle_state = 'sent' THEN 1 ELSE 0 END) sent_count,
                      SUM(CASE WHEN eligibility = 'eligible' AND lifecycle_state = 'no_lifecycle' THEN 1 ELSE 0 END) no_lifecycle_count
                    FROM integration_backfill_rows
                    WHERE sync_run_id = :run AND connection_id = :conn
                ");
                $agg->execute([':run' => $runId, ':conn' => (int)$connection['id']]);
                $a = $agg->fetch(PDO::FETCH_ASSOC) ?: [];
                $ledger['rows_scanned'] = (int)($a['rows_scanned'] ?? 0);
                $ledger['eligible'] = (int)($a['eligible'] ?? 0);
                $ledger['already_present'] = (int)($a['already_present'] ?? 0);
                $ledger['completed'] = (int)($a['completed'] ?? 0);
                $ledger['lifecycle'] = [
                    'checked' => (int)($a['checked_count'] ?? 0),
                    'received' => (int)($a['received_count'] ?? 0),
                    'sent' => (int)($a['sent_count'] ?? 0),
                    'no_lifecycle' => (int)($a['no_lifecycle_count'] ?? 0),
                    'unknown' => max(0, $ledger['eligible'] - (int)($a['checked_count'] ?? 0) - (int)($a['received_count'] ?? 0) - (int)($a['sent_count'] ?? 0) - (int)($a['no_lifecycle_count'] ?? 0)),
                ];

                // Conservative duplicate-review signal: an eligible unmapped
                // upstream row shares a due date with an unmapped user-created
                // local case, or already has a pending reconciliation row.
                // This is a review count, never an automatic link/exclusion.
                $dup = $pdo->prepare("
                    SELECT COUNT(DISTINCT b.external_id) FROM integration_backfill_rows b
                    WHERE b.sync_run_id = :run AND b.connection_id = :conn
                      AND b.eligibility = 'eligible' AND b.was_present = 0 AND b.external_id IS NOT NULL
                      AND (
                        EXISTS (
                          SELECT 1 FROM integration_reconciliation_candidates r
                          WHERE r.connection_id = b.connection_id AND r.external_id = b.external_id
                            AND r.status = 'pending'
                        )
                        OR (
                          b.upstream_due_date IS NOT NULL AND EXISTS (
                            SELECT 1 FROM cases_cache mc
                            WHERE mc.practice_id = :practice
                              AND mc.created_by_user_id IS NOT NULL
                              AND mc.archived = 0
                              AND DATE(mc.due_date) = DATE(b.upstream_due_date)
                              AND NOT EXISTS (
                                SELECT 1 FROM integration_entity_mappings mm
                                WHERE mm.connection_id = b.connection_id AND mm.internal_id = mc.case_id
                              )
                          )
                        )
                      )
                ");
                $dup->execute([
                    ':run' => $runId,
                    ':conn' => (int)$connection['id'],
                    ':practice' => (int)$connection['practice_id'],
                ]);
                $ledger['potential_duplicates'] = (int)$dup->fetchColumn();
            } catch (Throwable $e) {
                // Projection falls back to event counts when the optional
                // ledger schema is not yet present.
            }
        }

        if (!empty($bf['error'])) {
            $status = 'failed';
        } elseif ($scanPending > 0 || empty($bf['scan_complete'])) {
            $status = 'preview_running';
        } elseif (empty($bf['confirmed_at'])) {
            $status = 'preview_ready';
        } elseif ($pending > 0) {
            $status = 'import_running';
        } elseif ((int)($c['failed'] ?? 0) > 0) {
            $status = 'failed';
        } else {
            $status = 'completed';
        }

        return [
            'status'       => $status,
            'scope_days'   => (int)($bf['scope_days'] ?? 0),
            'started_at'   => $bf['started_at'] ?? null,
            'scan_finished_at' => $bf['scan_finished_at'] ?? null,
            'confirmed_at' => $bf['confirmed_at'] ?? null,
            'scan_complete' => !empty($bf['scan_complete']),
            'confirmation_required' => $status === 'preview_ready',
            'checkpoint'   => is_array($bf['checkpoint'] ?? null) ? $bf['checkpoint'] : [],
            'total_eligible' => $ledger['eligible'],
            'already_present' => $ledger['already_present'],
            'new_cases'    => max(0, $ledger['eligible'] - $ledger['already_present']),
            'completed_upstream' => $ledger['completed'],
            'lifecycle_counts' => $ledger['lifecycle'],
            'potential_duplicates' => $ledger['potential_duplicates'],
            'rows_scanned' => $ledger['rows_scanned'],
            'imported'     => (int)($c['imported'] ?? 0),
            'existing'     => (int)($c['existing'] ?? 0),
            'skipped'      => (int)($c['skipped'] ?? 0),
            'held'         => (int)($c['held'] ?? 0),
            'failed'       => (int)($c['failed'] ?? 0),
            'pending'      => $pending + $scanPending,
        ];
    }

    /**
     * Refresh non-PHI provenance on the case mapping (latest Open Dental
     * lifecycle timestamps + linked entity ids). Sentinels arrive already
     * normalized to null by the adapter.
     */
    private static function updateMappingProvenance(PDO $pdo, int $mappingId, CanonicalCase $canonical, int $eventId, array $extras = []): void {
        $meta = $canonical->metadata;
        $provenance = array_filter([
            'pat_num'           => $canonical->externalPatientId,
            'prov_num'          => $canonical->externalProviderId,
            'laboratory_num'    => $canonical->externalLaboratoryId,
            'apt_num'           => $meta['apt_num'] ?? null,
            'planned_apt_num'   => $meta['planned_apt_num'] ?? null,
            'date_tstamp'       => $meta['date_tstamp'] ?? null,
            'date_time_created' => $meta['date_time_created'] ?? null,
            'date_time_sent'    => $meta['date_time_sent'] ?? null,
            'date_time_recd'    => $meta['date_time_recd'] ?? null,
            'date_time_checked' => $meta['date_time_checked'] ?? null,
            'invoice_num'       => $meta['invoice_num'] ?? null,
            'last_event_id'     => $eventId,
        ], function ($v) { return $v !== null; });

        try {
            // Merge over the existing metadata: keys this writer does not
            // own (outbound_sync echo suppression, upstream_baseline_hash
            // baselines, due_date_present tracking) must survive every
            // update, and the caller's extras layer on top.
            $existing = [];
            $stmt = $pdo->prepare("SELECT metadata_json FROM integration_entity_mappings WHERE id = :id");
            $stmt->execute(['id' => $mappingId]);
            $decoded = json_decode((string)$stmt->fetchColumn(), true);
            if (is_array($decoded)) {
                $existing = $decoded;
            }
            $provenance = array_merge($existing, $provenance, array_filter($extras, function ($v) { return $v !== null; }));
            SyncEngine::assertDetailSafe($provenance);
            $pdo->prepare("UPDATE integration_entity_mappings SET metadata_json = :meta WHERE id = :id")
                ->execute(['meta' => json_encode($provenance), 'id' => $mappingId]);
        } catch (Throwable $e) {
            error_log('[IntegrationEvents] provenance update skipped: ' . $e->getMessage());
        }
    }

    /**
     * Fetch patient/provider/laboratory/appointment records referenced by
     * the LabCase row. Missing/404 resources normalize to null; transient
     * failures return the exception so the caller can schedule a retry.
     *
     * @return array|Throwable normalized-resource bundle for normalizeCase()
     */
    private static function fetchSupportingResources($adapter, array $credentials, array $labcase) {
        $support = ['labcase' => $labcase];

        $fetch = function (string $method, $id) use ($adapter, $credentials) {
            if ($id === null || (int)$id <= 0) {
                return null;
            }
            try {
                return $adapter->$method($credentials, (int)$id);
            } catch (OpenDentalApiException $e) {
                if (in_array($e->category, ['network', 'timeout', 'server_error', 'rate_limited', 'econnector_offline'], true)) {
                    return $e; // transient - caller retries the whole event
                }
                return null;   // permanent/absent - degrade gracefully
            }
        };

        foreach ([
            'patient'     => ['getPatient', $labcase['PatNum'] ?? null],
            'provider'    => ['getProviderByNum', $labcase['ProvNum'] ?? null],
            'laboratory'  => ['getLaboratory', $labcase['LaboratoryNum'] ?? null],
            'appointment' => ['getAppointment', $labcase['AptNum'] ?? ($labcase['PlannedAptNum'] ?? null)],
        ] as $key => [$method, $id]) {
            if (!method_exists($adapter, $method)) {
                continue;
            }
            $value = $fetch($method, $id);
            if ($value instanceof Throwable) {
                return $value;
            }
            $support[$key] = $value;
        }

        return $support;
    }

    /**
     * Reserve mappings for related external entities. These rows carry no
     * PHI; patient/provider rows may later receive opaque hashed identity
     * keys through recordIdentityMappings(), while laboratory/appointment
     * rows remain metadata-only. They exist so future phases can join
     * related records without inventing DentaTrak entities.
     */
    private static function reserveSupportMappings(PDO $pdo, int $connectionId, CanonicalCase $canonical, string $labCaseNum): void {
        $related = [
            [SyncEngine::ENTITY_PATIENT,     $canonical->externalPatientId],
            [SyncEngine::ENTITY_PROVIDER,    $canonical->externalProviderId],
            [SyncEngine::ENTITY_LABORATORY,  $canonical->externalLaboratoryId],
            // The winning appointment link plus the secondary reference
            // (PlannedAptNum when AptNum won, and vice versa) - both are
            // meaningful joins for future phases.
            [SyncEngine::ENTITY_APPOINTMENT, $canonical->externalAppointmentId],
            [SyncEngine::ENTITY_APPOINTMENT, $canonical->metadata['planned_apt_num'] ?? null],
            [SyncEngine::ENTITY_APPOINTMENT, $canonical->metadata['apt_num'] ?? null],
        ];
        foreach ($related as [$entityType, $externalId]) {
            if ($externalId === null || $externalId === '') {
                continue;
            }
            try {
                SyncEngine::reserveMapping(
                    $pdo, $connectionId, $entityType, (string)$externalId,
                    null, null, $labCaseNum, null
                );
            } catch (Throwable $e) {
                // Metadata-only - never let a support mapping block import.
                error_log('[IntegrationEvents] support mapping skipped: ' . $e->getMessage());
            }
        }
    }

    /**
     * Put the event back to 'received' with a bounded backoff, or fail it
     * permanently once MAX_ATTEMPTS is exhausted.
     */
    private static function scheduleRetry(PDO $pdo, int $eventId, array $event, string $message): array {
        if ((int)$event['attempts'] + 1 >= self::MAX_ATTEMPTS) {
            return self::finalize($pdo, $eventId, self::STATUS_FAILED, $message);
        }
        $delay = min(self::DEFAULT_RETRY_SECONDS * ((int)$event['attempts'] + 1), self::MAX_RETRY_SECONDS);
        $pdo->prepare("
            UPDATE integration_external_events
            SET status = :status, next_retry_at = DATE_ADD(NOW(), INTERVAL :delay SECOND), last_error = :err
            WHERE id = :id
        ")->execute([
            ':status' => self::STATUS_RECEIVED,
            ':delay'  => $delay,
            ':err'    => substr($message, 0, 500),
            ':id'     => $eventId,
        ]);
        self::logEventOutcome($pdo, $eventId, 'retry', $message);
        return ['outcome' => 'retry', 'message' => $message];
    }

    /**
     * One safe diagnostics line per event outcome. Carries only ids, the
     * entity type (WatchTable), the numeric external id, attempt count and
     * the already-sanitized message - never credentials, patient data,
     * instructions, or raw API payloads.
     */
    private static function logEventOutcome(PDO $pdo, int $eventId, string $outcome, string $message): void {
        try {
            $e = self::findEvent($pdo, $eventId);
            if (!$e) {
                return;
            }
            error_log('[IntegrationEvents] event=' . $eventId
                . ' conn=' . (int)$e['connection_id']
                . ' entity=' . $e['external_entity_type'] . '/' . $e['external_entity_id']
                . ' outcome=' . $outcome
                . ' attempts=' . (int)$e['attempts']
                . ($message !== '' ? ' detail=' . substr($message, 0, 200) : ''));
        } catch (Throwable $t) {
            // Logging must never break event processing.
        }
    }

    /**
     * Drain pending events whose retry time has arrived, plus crashed
     * 'processing' rows past the stale threshold.
     * @return array {claimed:int, processed:int, entity_gone:int, retry:int, failed:int}
     */
    public static function processDue(PDO $pdo, int $limit = 25): array {
        $limit = max(1, min(200, $limit));
        $stmt = $pdo->prepare("
            SELECT id FROM integration_external_events
            WHERE (status = :received AND (next_retry_at IS NULL OR next_retry_at <= NOW()))
               OR (status = :processing AND (claimed_at IS NULL OR claimed_at <= (NOW() - INTERVAL :stale MINUTE)))
            ORDER BY id ASC
            LIMIT {$limit}
        ");
        $stmt->execute([
            ':received'  => self::STATUS_RECEIVED,
            ':processing'=> self::STATUS_PROCESSING,
            ':stale'     => self::PROCESSING_STALE_MINUTES,
        ]);

        $summary = ['claimed' => 0, 'processed' => 0, 'entity_gone' => 0, 'retry' => 0, 'failed' => 0, 'duplicate' => 0, 'held' => 0];
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) {
            $summary['claimed']++;
            $outcome = self::processEvent($pdo, (int)$id)['outcome'] ?? 'failed';
            if (isset($summary[$outcome])) {
                $summary[$outcome]++;
            }
        }
        return $summary;
    }

    // ----------------------------------------------------------------------
    // Failure classification
    // ----------------------------------------------------------------------

    private static function handleFetchFailure(PDO $pdo, int $eventId, array $event, Throwable $e): array {
        $category = $e instanceof OpenDentalApiException ? $e->category : 'unexpected_response';
        $retryAfter = $e instanceof OpenDentalApiException ? $e->retryAfterSeconds : null;
        $message = substr($e->getMessage(), 0, 500);
        try {
            $pdo->prepare("UPDATE integration_external_events SET failure_category = :cat WHERE id = :id")
                ->execute([':cat' => substr($category, 0, 32), ':id' => $eventId]);
        } catch (Throwable $ignored) {
            // Pre-migration schema - failure classification is additive.
        }

        // econnector_offline is transient too: the office may simply be
        // closed or mid-update; OD's own at-least-once delivery will also
        // resend for up to 3 days, generating fresh events.
        if (in_array($category, ['network', 'timeout', 'server_error', 'rate_limited', 'econnector_offline'], true)) {
            if ((int)$event['attempts'] + 1 >= self::MAX_ATTEMPTS) {
                return self::finalize($pdo, $eventId, self::STATUS_FAILED, $message);
            }
            $delay = $retryAfter ?? min(self::DEFAULT_RETRY_SECONDS * ((int)$event['attempts'] + 1), self::MAX_RETRY_SECONDS);
            $pdo->prepare("
                UPDATE integration_external_events
                SET status = :status, next_retry_at = DATE_ADD(NOW(), INTERVAL :delay SECOND), last_error = :err
                WHERE id = :id
            ")->execute([
                ':status' => self::STATUS_RECEIVED,
                ':delay'  => $delay,
                ':err'    => $message,
                ':id'     => $eventId,
            ]);
            self::logEventOutcome($pdo, $eventId, 'retry', $message);
            return ['outcome' => 'retry', 'message' => $message];
        }

        return self::finalize($pdo, $eventId, self::STATUS_FAILED, $message);
    }

    private static function finalize(PDO $pdo, int $eventId, string $status, ?string $error): array {
        $pdo->prepare("
            UPDATE integration_external_events
            SET status = :status, last_error = :err, next_retry_at = NULL, processed_at = NOW()
            WHERE id = :id
        ")->execute([
            ':status' => $status,
            ':err'    => $error !== null ? substr($error, 0, 500) : null,
            ':id'     => $eventId,
        ]);
        $outcome = $status === self::STATUS_PROCESSED ? 'processed'
            : ($status === self::STATUS_ENTITY_GONE ? 'entity_gone'
            : ($status === self::STATUS_HELD ? 'held' : 'failed'));

        $event = self::findEvent($pdo, $eventId);
        if ($event && preg_match('/^bf:(\d+):/', (string)$event['provider_event_id'], $m)) {
            $ledgerStatus = $status === self::STATUS_PROCESSED
                ? (($error === null || $error === '') ? 'imported' : 'existing')
                : ($status === self::STATUS_ENTITY_GONE ? 'entity_gone'
                : ($status === self::STATUS_HELD ? 'held' : 'failed'));
            self::updateBackfillRowFromEvent($pdo, $event, $ledgerStatus);
            self::finalizeBackfillRunIfComplete($pdo, (int)$event['connection_id'], (int)$m[1]);
        }

        self::logEventOutcome($pdo, $eventId, $outcome, $error ?? '');
        return ['outcome' => $outcome, 'message' => $error ?? ''];
    }

    public static function findEvent(PDO $pdo, int $eventId): ?array {
        $stmt = $pdo->prepare("SELECT * FROM integration_external_events WHERE id = :id LIMIT 1");
        $stmt->execute([':id' => $eventId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    /**
     * Suspend an integration because the practice lost its plan entitlement
     * (e.g. Control/Scale -> Operate downgrade, trial expiry, unpaid). The
     * connection is parked 'disabled' with sync_enabled=0, any remote watch
     * subscriptions are disabled best-effort so Open Dental stops firing,
     * and queued events are drained as failed. Nothing is deleted -
     * credentials, mappings, imported cases, and event history all survive,
     * so a later re-upgrade + re-enable restores the integration without
     * data loss.
     *
     * Invoked lazily by processEvent: the billing flow has no downgrade
     * hook, so the worker path is the enforcement point. Idempotent - the
     * status='disabled' row short-circuits all subsequent processing.
     */
    public static function suspendForPlanEntitlement(PDO $pdo, array $connection): void {
        $connectionId = (int)$connection['id'];

        $pdo->prepare("
            UPDATE integration_connections
            SET status = 'disabled', sync_enabled = 0
            WHERE id = :id
        ")->execute([':id' => $connectionId]);

        // Best-effort: expire the remote watch subscriptions so the office's
        // eConnector stops delivering into a disabled connection. Failures
        // are safe - the webhook still acks-and-drops non-active connections.
        $sub = self::getSubscriptionConfig($connection);
        $subNums = array_filter([
            (int)($sub['subscription_num'] ?? 0),
            (int)($sub['deleted_subscription_num'] ?? 0),
        ]);
        if ($sub !== null && !empty($sub['enabled']) && $subNums) {
            try {
                $adapter = IntegrationManager::getAdapter($connection);
                if (method_exists($adapter, 'disableSubscription')) {
                    $credentials = IntegrationManager::getConnectionCredentials($pdo, $connectionId);
                    foreach ($subNums as $subNum) {
                        $adapter->disableSubscription($credentials, $subNum);
                    }
                }
            } catch (Throwable $e) {
                error_log('[IntegrationEvents] remote subscription disable failed during plan suspension (connection ' . $connectionId . ')');
            }
        }

        self::updateSubscriptionConfig($pdo, $connectionId, [
            'enabled'         => false,
            'disabled_at'     => gmdate('Y-m-d H:i:s'),
            'disabled_reason' => 'plan_entitlement',
        ]);

        // Park every queued event for this connection as failed so the
        // worker does not keep retrying deliveries into a suspended
        // connection. The currently-claimed event is finalized by the
        // caller afterwards, so it is excluded here.
        $pdo->prepare("
            UPDATE integration_external_events
            SET status = :failed, last_error = 'Plan entitlement required for integration.',
                next_retry_at = NULL, processed_at = NOW()
            WHERE connection_id = :id AND status IN (:received, :processing)
        ")->execute([
            ':failed'     => self::STATUS_FAILED,
            ':id'         => $connectionId,
            ':received'   => self::STATUS_RECEIVED,
            ':processing' => self::STATUS_PROCESSING,
        ]);

        error_log('[IntegrationEvents] connection ' . $connectionId
            . ' (practice ' . (int)$connection['practice_id'] . ') suspended - plan entitlement required');
    }

    // ----------------------------------------------------------------------
    // Subscription metadata (stored in config_json.subscription)
    // ----------------------------------------------------------------------

    /**
     * Decoded subscription block from config_json, or null. Contains only
     * non-secret metadata - the callback token exists solely as a hash.
     */
    public static function getSubscriptionConfig(array $connection): ?array {
        $config = json_decode((string)($connection['config_json'] ?? ''), true);
        $sub = is_array($config) ? ($config['subscription'] ?? null) : null;
        return is_array($sub) ? $sub : null;
    }

    /**
     * Merge fields into config_json.subscription, preserving unrelated
     * config keys. Pass ['enabled'=>false] to mark disabled; the block is
     * retained so the admin UI can show "previously configured" state.
     */
    public static function updateSubscriptionConfig(PDO $pdo, int $connectionId, array $fields): void {
        IntegrationManager::patchConfigFields($pdo, $connectionId, 'subscription', $fields);
    }

    /**
     * Build the public callback URL registered as Subscription.EndPointUrl.
     * The token appears in the URL once (at Open Dental); we persist only
     * its sha256 for verification.
     */
    public static function buildCallbackUrl(string $baseUrl, int $connectionId, string $token): string {
        return rtrim($baseUrl, '/') . '/api/integrations/open-dental-events.php'
            . '?c=' . $connectionId . '&k=' . $token;
    }

    public static function generateCallbackToken(): string {
        return bin2hex(random_bytes(24));
    }

    public static function hashCallbackToken(string $token): string {
        return hash('sha256', $token);
    }

    /**
     * Safe projection of subscription state for the settings UI. Contains
     * no token, no endpoint URL, no workstation name (ops detail), and no
     * credential material.
     */
    public static function subscriptionProjection(PDO $pdo, array $connection): ?array {
        $sub = self::getSubscriptionConfig($connection);
        if ($sub === null) {
            return ['status' => 'not_configured'];
        }

        $lastEvent = $pdo->prepare("
            SELECT MAX(received_at) FROM integration_external_events WHERE connection_id = :id
        ");
        $lastEvent->execute([':id' => (int)$connection['id']]);

        // Trustworthy counter: finalized case mappings, never raw events
        // (redeliveries can't inflate it).
        $imported = $pdo->prepare("
            SELECT COUNT(*) FROM integration_entity_mappings
            WHERE connection_id = :id AND entity_type = 'case' AND internal_id IS NOT NULL
        ");
        $imported->execute([':id' => (int)$connection['id']]);

        // Failed events the admin may want to retry (bounded visibility -
        // count only, retried via the repair/retry actions).
        $failedEvents = $pdo->prepare("
            SELECT COUNT(*) FROM integration_external_events
            WHERE connection_id = :id AND status = 'failed'
              AND processed_at >= (NOW() - INTERVAL 30 DAY)
        ");
        $failedEvents->execute([':id' => (int)$connection['id']]);

        // Truthful remote health: polled subscription state, aggregate
        // status, open alerts and pending reconciliations. Null when the
        // health tables are pre-migration - the legacy fields still apply.
        $health = null;
        try {
            $health = IntegrationHealth::healthProjection($pdo, $connection);
        } catch (Throwable $e) {
            $health = null;
        }

        return [
            'status'                => !empty($sub['enabled']) ? 'active' : 'disabled',
            // Aggregate remote health: healthy | degraded | stopped |
            // unavailable | disconnected | disabled | unknown. The legacy
            // 'status' field above stays for backward compatibility - it
            // only reflects the LOCAL enabled flag and must not be read as
            // "sync is working".
            'health_status'         => $health['status'] ?? 'unknown',
            'health'                => $health,
            'failed_events'         => (int)$failedEvents->fetchColumn(),
            'watch_table'           => $sub['watch_table'] ?? null,
            'polling_seconds'       => isset($sub['polling_seconds']) ? (int)$sub['polling_seconds'] : null,
            'subscribed_at'         => $sub['subscribed_at'] ?? null,
            'disabled_at'           => $sub['disabled_at'] ?? null,
            'disabled_reason'       => $sub['disabled_reason'] ?? null,
            'subsequent_failures'   => isset($sub['subsequent_failures']) ? (int)$sub['subsequent_failures'] : 0,
            'last_failure_reason'   => $sub['last_failure_reason'] ?? null,
            'last_event_received_at'=> $lastEvent->fetchColumn() ?: null,
            'cases_imported'        => (int)$imported->fetchColumn(),
            // LabCaseDeleted watch: 'active' when a delete subscription is
            // registered, 'unsupported' when the office's OD version is too
            // old (v26.1.6+ required), 'not_configured' otherwise.
            'deletion_watch'        => !empty($sub['enabled']) && !empty($sub['deleted_subscription_num']) ? 'active'
                : (($sub['deleted_watch'] ?? null) === 'unsupported' ? 'unsupported' : 'not_configured'),
            // Daily deletion-reconciliation sweep state (counts/timestamps
            // only) + the connection's notification channel. Both are
            // operational metadata - no PHI, no credentials.
            'delete_reconciliation' => IntegrationDeleteReconcile::statusProjection($connection),
            'case_reconciliation'  => IntegrationCaseReconcile::statusProjection($connection),
            'case_discovery'       => IntegrationCaseDiscovery::statusProjection($connection),
            'notification_channel'  => IntegrationAlerts::notificationChannel($connection),
        ];
    }
}
