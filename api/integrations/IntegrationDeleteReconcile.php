<?php
/**
 * IntegrationDeleteReconcile
 *
 * Daily backstop for missed upstream LabCase deletions (Dec 2026 finding:
 * ten mapped cases deleted in Open Dental produced no LabCaseDeleted watch
 * event - deletedobj coverage is conditional on the delete path and
 * workstation version, so push watches alone are not complete coverage).
 *
 * MODEL:
 *  - Sweeps integration_entity_mappings for the connection's imported
 *    cases (entity_type='case', internal_id set, source_deleted_at NULL)
 *    with a persisted cursor, so a pass is resumable and re-runs are
 *    idempotent.
 *  - Each mapping's external LabCaseNum is verified with a strict GET
 *    (OpenDentalAdapter::verifyLabCaseExists) that separates:
 *      exists            - real LabCase row returned
 *      missing           - 404 not_found (candidate deletion)
 *      inconclusive      - 2xx payload that is not a LabCase row
 *      transient         - network/auth/rate_limited/timeout/server_error
 *                          /econnector_offline/credentials_missing/...
 *    Only 'missing' advances the deletion counter; inconclusive and
 *    transient NEVER do - an outage must not mark cases deleted.
 *  - A deletion is confirmed only after CONFIRMATIONS_REQUIRED (default
 *    2) independent missing observations at least RECONFIRM_GAP_SECONDS
 *    apart (default 12h) - i.e. two separate sweep passes. A case that
 *    reappears (transient 404) resets its counter. On confirmation the
 *    EXISTING markSourceDeleted mechanism stamps source_deleted_at; the
 *    DentaTrak case, its mapping, workflow status, notes and history are
 *    NEVER touched.
 *  - POSITIVE CONTROL: before any mapping is checked, one clean
 *    list-read (verifyApiReadable, GET /labcases Limit=1) must succeed.
 *    A provider state that breaks reads entirely (credentials revoked,
 *    permission change, API rework) fails the control and aborts the
 *    pass - 404s are only trusted while reads demonstrably work. An
 *    empty list still passes: a genuinely empty practice is healthy.
 *  - MASS-MISSING CAP: if a pass observes more than
 *    MAX_MISSING_PER_PASS missing records it aborts as 'mass_missing'
 *    and alerts - an unexpectedly large missing set needs human review,
 *    not an automated sweep.
 *  - STALE-EVIDENCE INVALIDATION: a successful retrieval resets the
 *    mapping's counter here, and ANY inbound webhook event for the
 *    record clears source_deleted_at + the missing counters in
 *    IntegrationEvents (the event proves the record exists).
 *  - Per-connection GET_LOCK prevents concurrent workers; a transient
 *    failure aborts ONLY that connection's pass with a bounded backoff
 *    (resume_at) so one unavailable practice cannot disrupt others.
 *    Individual verification requests additionally retry inline once
 *    (REQUEST_RETRIES/RETRY_DELAY_MS) before the pass is aborted, so a
 *    single sporadic vendor error no longer costs a whole pass.
 *  - COMPLETION GUARANTEE: the daily interval gates only sweeps that
 *    COMPLETED. An incomplete sweep continues at CONTINUE_SECONDS
 *    cadence with its persisted cursor, so completion never depends on
 *    consecutive uninterrupted passes - vendor interruptions delay
 *    completion by hours at most, they cannot prevent it. (The pre-
 *    remediation design gated on last pass time instead: 20 mappings
 *    per 24h at best, so a few hundred mappings mathematically required
 *    weeks of uninterrupted passes and full sweeps never completed.)
 *  - STALL-AGED ALERTING: deletion_reconcile_failing no longer fires on
 *    individual interrupted passes (routine, self-healing vendor noise).
 *    It fires when reconciliation is excessively aged - no sweep
 *    completed within STALLED_AGE_SECONDS - while no verified progress
 *    is recent (PROGRESS_WINDOW_SECONDS), i.e. genuinely stalled or
 *    persistently failing. A sweep that completes resolves it with a
 *    recovery record.
 *  - Rate limiting: requests are paced (REQUEST_DELAY_MS) under the
 *    ApiReadAll ~1 req/5s guidance shared with the health check, and the
 *    batch is bounded (BATCH_SIZE + TIME_BUDGET_SECONDS); the cursor
 *    carries unfinished work to the next pass.
 *  - Run state lives in config_json.delete_reconcile (no table needed for
 *    the cursor); per-mapping confirmation state lives on the mapping row
 *    (upstream_missing_count / upstream_missing_checked_at, added by
 *    migrations/2026_12_10_delete_reconcile.php).
 *  - Administrative visibility: statusProjection() surfaces the config
 *    block; confirmations emit a resolved info alert
 *    (deletion_reconcile_confirmed) and persistent sweep failures emit a
 *    deduplicated warning (deletion_reconcile_failing).
 *
 * FEATURE GATE: the worker only calls processDue() when the
 * OD_DELETE_RECONCILE flag is enabled - the mechanism ships dark until
 * deliberately turned on.
 *
 * READ-ONLY CONTRACT: the sweep only ever GETs against the provider API
 * and only ever WRITES local bookkeeping (mapping flags, config, alerts).
 */

require_once __DIR__ . '/IntegrationManager.php';
require_once __DIR__ . '/IntegrationEvents.php';
require_once __DIR__ . '/IntegrationAlerts.php';
require_once __DIR__ . '/SyncEngine.php';
require_once __DIR__ . '/adapters/OpenDentalAdapter.php';

class IntegrationDeleteReconcile {

    const PROVIDER           = 'open_dental';
    const CONFIG_BLOCK       = 'delete_reconcile';
    const ALERT_CONFIRMED    = 'deletion_reconcile_confirmed';
    const ALERT_FAILING      = 'deletion_reconcile_failing';

    /** Seconds between full sweeps of one connection (default 24h). */
    const INTERVAL_SECONDS = 86400;
    /** Minimum spacing between independent deletion confirmations. */
    const RECONFIRM_GAP_SECONDS = 43200; // 12h
    /** Missing observations required before marking source_deleted_at. */
    const CONFIRMATIONS_REQUIRED = 2;
    /** Max mappings verified per connection per pass. */
    const BATCH_SIZE = 20;
    /** Delay between upstream requests (pacing under ApiReadAll rate). */
    const REQUEST_DELAY_MS = 1100;
    /** Wall-clock cap for one connection pass; cursor carries the rest. */
    const TIME_BUDGET_SECONDS = 90;
    /**
     * Wall-clock cap for the WHOLE invocation across connections. As the
     * customer base grows the per-connection budgets would otherwise stack
     * inside a single worker tick; unprocessed connections simply run on
     * the next tick (interval-gated, so each still sweeps ~daily).
     */
    const GLOBAL_BUDGET_SECONDS = 240;
    /**
     * More than this many missing observations in one pass is treated as
     * a provider-side anomaly (or a genuine mass deletion needing human
     * review), never an automatic mass-marking. Env-tunable.
     */
    const MAX_MISSING_PER_PASS = 5;
    /** Backoff before retrying a connection after a transient failure. */
    const BACKOFF_SECONDS = 900;
    /** Longer backoff after a suspicious pass (mass-missing / no control). */
    const SUSPICIOUS_BACKOFF_SECONDS = 21600; // 6h
    /**
     * Cadence for continuing an INCOMPLETE sweep. Completion of the whole
     * fleet must never depend on uninterrupted passes: progress persists
     * in the cursor and a partially-advanced sweep continues at this
     * cadence until it completes, so recurring vendor interruptions only
     * delay completion (hours), never prevent it. The daily INTERVAL
     * gates only sweeps that actually COMPLETED.
     */
    const CONTINUE_SECONDS = 900;
    /** Inline retries for one verification request before aborting. */
    const REQUEST_RETRIES = 1;
    /** Delay before an inline retry of a failed verification request. */
    const RETRY_DELAY_MS = 4000;
    /**
     * A sweep completion older than this means reconciliation is
     * excessively aged - the genuinely actionable alert condition.
     * Generous on purpose: a healthy sweep completes within hours of
     * starting, so even two consecutively interrupted daily sweeps do
     * not breach it.
     */
    const STALLED_AGE_SECONDS = 172800; // 48h
    /**
     * Verified progress inside this window suppresses the stall alert:
     * a sweep that is actively advancing is completing late, not
     * stalling, and interruptions are tolerated while progress continues.
     */
    const PROGRESS_WINDOW_SECONDS = 86400; // 24h

    /**
     * Upstream-error categories that mean "couldn't check" - never
     * evidence of deletion. Aborts the connection pass with backoff.
     */
    const TRANSIENT_CATEGORIES = [
        'network', 'auth', 'rate_limited', 'timeout', 'server_error',
        'econnector_offline', 'credentials_missing', 'unsupported_version',
        'bad_request', 'gone', 'unexpected_response',
    ];


    /**
     * Shared missing-observation ledger for every automatic deletion path.
     * One observation never marks a mapping; confirmation requires the
     * configured independent count and spacing. Returns evidence state for
     * callers without exposing PHI or upstream payloads.
     */
    private static function recordMissingObservation(PDO $pdo, int $connectionId, array $connection,
                                                     array $mapping, int $eventId = 0): array {
        $confirmReq   = max(1, self::intEnv('OD_DELETE_RECONCILE_CONFIRMATIONS', self::CONFIRMATIONS_REQUIRED));
        $reconfirmGap = self::intEnv('OD_DELETE_RECONCILE_RECONFIRM_GAP', self::RECONFIRM_GAP_SECONDS);
        $mappingId    = (int)$mapping['id'];
        $checkedAt    = strtotime((string)($mapping['upstream_missing_checked_at'] ?? '')) ?: 0;
        $priorCount   = (int)($mapping['upstream_missing_count'] ?? 0);

        if ($priorCount > 0 && $checkedAt > 0 && (time() - $checkedAt) < $reconfirmGap) {
            return ['status' => 'awaiting_independent_confirmation', 'counted' => false,
                    'confirmed' => false, 'count' => $priorCount];
        }

        $newCount = $priorCount + 1;
        if ($newCount >= $confirmReq) {
            $confirmed = IntegrationEvents::markSourceDeleted($pdo, $connectionId,
                $connection, (string)$mapping['external_id'], $eventId, 'delete_reconcile_verified');
            if ($confirmed) {
                // Terminal state reached: clear the pending-observation
                // bookkeeping so diagnostics never show a confirmed row
                // as still accumulating evidence.
                $pdo->prepare("
                    UPDATE integration_entity_mappings
                    SET upstream_missing_count = 0, upstream_missing_checked_at = NULL
                    WHERE id = :id
                ")->execute([':id' => $mappingId]);
                IntegrationAlerts::recovered($pdo, $connectionId, (int)$connection['practice_id'],
                    self::ALERT_CONFIRMED, 'Upstream LabCase deletion verified',
                    'Repeated upstream checks confirmed mapped LabCase #'
                    . (int)$mapping['external_id'] . ' no longer exists;'
                    . ' the case mapping is marked source-deleted.',
                    ['category' => 'missing_confirmed', 'consecutive' => $newCount]);
            }
            return ['status' => 'confirmed', 'counted' => true,
                    'confirmed' => $confirmed, 'count' => $newCount];
        }

        $pdo->prepare("
            UPDATE integration_entity_mappings
            SET upstream_missing_count = :n, upstream_missing_checked_at = NOW()
            WHERE id = :id
        ")->execute([':n' => $newCount, ':id' => $mappingId]);
        return ['status' => 'evidence_recorded', 'counted' => true,
                'confirmed' => false, 'count' => $newCount];
    }

    /**
     * Evaluate an event-driven deletion signal (an ordinary fetch 404 or a
     * LabCaseDeleted notification) through the same safeguards as the
     * periodic sweep. The signal itself is never deletion evidence: the API
     * positive control must be readable and a strict current-record GET must
     * independently return not_found before the shared missing counter is
     * advanced. Exists clears stale evidence; transient/malformed responses
     * count as nothing.
     */
    public static function observeDeletionSignal(PDO $pdo, array $connection, object $adapter,
                                                 array $credentials, string $externalId, int $eventId = 0): array {
        $connectionId = (int)$connection['id'];
        $mapping = SyncEngine::findMapping($pdo, $connectionId, SyncEngine::ENTITY_CASE, $externalId);
        if (!$mapping || empty($mapping['internal_id'])) {
            return ['status' => 'unmapped', 'counted' => false, 'confirmed' => false, 'count' => 0];
        }
        if (!empty($mapping['source_deleted_at'])) {
            return ['status' => 'already_confirmed', 'counted' => false, 'confirmed' => true,
                    'count' => (int)($mapping['upstream_missing_count'] ?? 0)];
        }
        if (!method_exists($adapter, 'verifyApiReadable') || !method_exists($adapter, 'verifyLabCaseExists')) {
            return ['status' => 'verification_unsupported', 'counted' => false, 'confirmed' => false, 'count' => 0];
        }

        try {
            $adapter->verifyApiReadable($credentials);
        } catch (Throwable $e) {
            return ['status' => 'positive_control_failed', 'counted' => false, 'confirmed' => false, 'count' => 0];
        }

        try {
            if ($adapter->verifyLabCaseExists($credentials, (int)$externalId) === true) {
                IntegrationEvents::clearDeletionEvidence($pdo, (int)$mapping['id']);
                return ['status' => 'exists', 'counted' => false, 'confirmed' => false, 'count' => 0];
            }
        } catch (OpenDentalApiException $e) {
            if ($e->category !== 'not_found') {
                return ['status' => 'inconclusive', 'category' => $e->category,
                        'counted' => false, 'confirmed' => false, 'count' => 0];
            }
        } catch (Throwable $e) {
            return ['status' => 'inconclusive', 'category' => 'unexpected_response',
                    'counted' => false, 'confirmed' => false, 'count' => 0];
        }

        return self::recordMissingObservation($pdo, $connectionId, $connection, $mapping, $eventId);
    }

    private static function intEnv(string $name, int $default): int {
        $v = getenv($name);
        return ($v !== false && is_numeric($v)) ? max(0, (int)$v) : $default;
    }

    /** Decoded config_json.delete_reconcile block (empty array when absent). */
    public static function reconcileConfig(array $connection): array {
        $cfg = json_decode((string)($connection['config_json'] ?? ''), true);
        return (is_array($cfg) && is_array($cfg[self::CONFIG_BLOCK] ?? null))
            ? $cfg[self::CONFIG_BLOCK] : [];
    }

    /**
     * Safe projection for admin surfaces (subscription projection /
     * DevTools). Counts and timestamps only - no PHI, no credentials.
     */
    public static function statusProjection(array $connection): ?array {
        $cfg = self::reconcileConfig($connection);
        if ($cfg === []) {
            return null;
        }
        return [
            'last_completed_at' => $cfg['last_completed_at'] ?? null,
            'last_run_at'       => $cfg['last_run_at'] ?? null,
            'last_progress_at'  => $cfg['last_progress_at'] ?? null,
            'sweep_active'      => !empty($cfg['sweep_active']) || (int)($cfg['cursor'] ?? 0) > 0,
            'sweep_started_at'  => $cfg['sweep_started_at'] ?? null,
            'consecutive_aborts' => (int)($cfg['consecutive_aborts'] ?? 0),
            'resume_at'         => $cfg['resume_at'] ?? null,
            'last_error'        => $cfg['last_error'] ?? null,
            'last_checked'      => (int)($cfg['last_checked'] ?? 0),
            'last_missing'      => (int)($cfg['last_missing'] ?? 0),
            'last_confirmed'    => (int)($cfg['last_confirmed'] ?? 0),
            'total_confirmed'   => (int)($cfg['total_confirmed'] ?? 0),
        ];
    }

    /**
     * One reconciliation pass across all active Open Dental connections.
     * Interval-gated per connection; overlapping invocations converge via
     * GET_LOCK. $adapterResolver/$credentialsResolver are test seams.
     */
    public static function processDue(PDO $pdo, ?callable $adapterResolver = null,
                                      ?callable $credentialsResolver = null): array {
        $interval = self::intEnv('OD_DELETE_RECONCILE_INTERVAL_SEC', self::INTERVAL_SECONDS);
        $globalBudget = self::intEnv('OD_DELETE_RECONCILE_GLOBAL_BUDGET', self::GLOBAL_BUDGET_SECONDS);
        $globalDeadline = $globalBudget > 0 ? time() + $globalBudget : PHP_INT_MAX;
        $summary = ['checked' => 0, 'skipped_fresh' => 0, 'deferred' => 0,
                    'budget_deferred' => 0, 'locked' => 0, 'errors' => 0,
                    'verified' => 0, 'missing' => 0, 'confirmed' => 0, 'aborted' => 0];

        $conns = $pdo->query("
            SELECT * FROM integration_connections
            WHERE provider = '" . self::PROVIDER . "' AND status = 'active'
            ORDER BY id
        ")->fetchAll(PDO::FETCH_ASSOC) ?: [];

        foreach ($conns as $connection) {
            // Whole-invocation budget: later connections wait for the next
            // worker tick so the sweep can never crowd out event drains.
            if (time() >= $globalDeadline) {
                $summary['budget_deferred']++;
                continue;
            }
            $connectionId = (int)$connection['id'];
            $cfg = self::reconcileConfig($connection);
            $now = time();

            // Deferral (transient backoff) wins over every cadence.
            $resumeAt = strtotime((string)($cfg['resume_at'] ?? '')) ?: 0;
            if ($resumeAt > $now) {
                $summary['deferred']++;
                continue;
            }
            // Scheduling keys off sweep COMPLETION, never pass attempts.
            // A sweep in progress (active flag, a mid-sweep cursor, or
            // never yet completed) continues at the continuation cadence
            // so completion is guaranteed despite interruptions; only a
            // completed sweep waits out the daily interval.
            $cursorPos    = (int)($cfg['cursor'] ?? 0);
            $lastRun      = strtotime((string)($cfg['last_run_at'] ?? '')) ?: 0;
            $lastComplete = strtotime((string)($cfg['last_completed_at'] ?? '')) ?: 0;
            $inProgress   = !empty($cfg['sweep_active']) || $cursorPos > 0 || $lastComplete === 0;
            $continueSec  = self::intEnv('OD_DELETE_RECONCILE_CONTINUE_SEC', self::CONTINUE_SECONDS);
            if ($inProgress) {
                if ($lastRun > 0 && ($now - $lastRun) < $continueSec) {
                    $summary['skipped_fresh']++;
                    continue;
                }
            } elseif (($now - $lastComplete) < $interval) {
                $summary['skipped_fresh']++;
                continue;
            }

            $lock = $pdo->prepare('SELECT GET_LOCK(:n, 0)');
            $lock->execute([':n' => 'od_delete_reconcile_' . $connectionId]);
            if ((int)$lock->fetchColumn() !== 1) {
                $summary['locked']++;
                continue;
            }
            try {
                $adapter = $adapterResolver !== null
                    ? $adapterResolver($connection)
                    : IntegrationManager::getAdapter($connection);
                $credentials = $credentialsResolver !== null
                    ? $credentialsResolver($connection)
                    : IntegrationManager::getConnectionCredentials($pdo, $connectionId);
                $r = self::reconcileConnection($pdo, $connection, $adapter, $credentials);
                $summary['checked']++;
                foreach (['verified', 'missing', 'confirmed'] as $k) {
                    $summary[$k] += (int)($r[$k] ?? 0);
                }
                if (!empty($r['aborted'])) {
                    $summary['aborted']++;
                }
            } catch (Throwable $e) {
                $summary['errors']++;
                error_log('[IntegrationDeleteReconcile] pass failed for connection '
                    . $connectionId . ': ' . substr($e->getMessage(), 0, 200));
                IntegrationManager::updateConfigBlock($pdo, $connectionId, self::CONFIG_BLOCK,
                    array_merge(self::reconcileConfig(IntegrationManager::findConnection($pdo, $connectionId) ?? $connection), [
                        'last_run_at' => gmdate('Y-m-d H:i:s'),
                        'last_error'  => substr($e->getMessage(), 0, 300),
                        'resume_at'   => gmdate('Y-m-d H:i:s', $now + self::BACKOFF_SECONDS),
                    ]));
            } finally {
                try {
                    $pdo->prepare('SELECT RELEASE_LOCK(:n)')
                        ->execute([':n' => 'od_delete_reconcile_' . $connectionId]);
                } catch (Throwable $e) { /* connection lost - lock is gone anyway */ }
            }
        }
        return $summary;
    }

    /**
     * Sweep one connection: verify a bounded batch of mapped cases against
     * upstream existence. Returns counters; persists cursor + run state in
     * config_json.delete_reconcile.
     */
    public static function reconcileConnection(PDO $pdo, array $connection,
                                               object $adapter, array $credentials): array {
        $connectionId = (int)$connection['id'];
        $practiceId   = (int)$connection['practice_id'];
        $cfg          = self::reconcileConfig($connection);
        $cursor       = (int)($cfg['cursor'] ?? 0);
        $batch        = self::intEnv('OD_DELETE_RECONCILE_BATCH', self::BATCH_SIZE);
        $delayMs      = self::intEnv('OD_DELETE_RECONCILE_DELAY_MS', self::REQUEST_DELAY_MS);
        $budget       = self::intEnv('OD_DELETE_RECONCILE_TIME_BUDGET', self::TIME_BUDGET_SECONDS);
        $confirmReq   = max(1, self::intEnv('OD_DELETE_RECONCILE_CONFIRMATIONS', self::CONFIRMATIONS_REQUIRED));
        $reconfirmGap = self::intEnv('OD_DELETE_RECONCILE_RECONFIRM_GAP', self::RECONFIRM_GAP_SECONDS);
        $maxMissing   = max(1, self::intEnv('OD_DELETE_RECONCILE_MAX_MISSING', self::MAX_MISSING_PER_PASS));
        $deadline     = time() + $budget;

        $out = ['verified' => 0, 'missing' => 0, 'confirmed' => 0,
                'exists' => 0, 'aborted' => false, 'sweep_complete' => false];
        $processed = 0;
        $first = true;
        $lastError = null;
        $abortCategory = null;
        $resumeAt = null;

        // POSITIVE CONTROL: one clean list-read proves the API responds
        // correctly BEFORE any 404 is trusted as a deletion. A provider
        // state that 404s everything (credential/permission/API change)
        // fails the control and aborts the pass; a genuine mass deletion
        // still passes (an empty list is a healthy response), bounded by
        // MAX_MISSING_PER_PASS below.
        try {
            $adapter->verifyApiReadable($credentials);
        } catch (OpenDentalApiException $e) {
            if ($e->category === 'not_found') {
                $lastError = 'no_positive_control: list read returned not_found';
                $abortCategory = 'no_positive_control';
            } else {
                $lastError = 'control_' . $e->category . ': ' . substr($e->getMessage(), 0, 180);
                $abortCategory = $e->category;
            }
            $backoff = ($e->category === 'rate_limited' && ($e->retryAfterSeconds ?? 0) > 0)
                ? min(3600, (int)$e->retryAfterSeconds)
                : ($abortCategory === 'no_positive_control'
                    ? self::SUSPICIOUS_BACKOFF_SECONDS : self::BACKOFF_SECONDS);
            $resumeAt = gmdate('Y-m-d H:i:s', time() + $backoff);
            $out['aborted'] = true;
        } catch (Throwable $e) {
            $lastError = 'control_unexpected: ' . substr($e->getMessage(), 0, 180);
            $abortCategory = 'unexpected_response';
            $resumeAt = gmdate('Y-m-d H:i:s', time() + self::BACKOFF_SECONDS);
            $out['aborted'] = true;
        }

        while (!$out['aborted'] && $processed < $batch && time() < $deadline) {
            $stmt = $pdo->prepare("
                SELECT id, external_id, upstream_missing_count, upstream_missing_checked_at
                FROM integration_entity_mappings
                WHERE connection_id = :c AND entity_type = 'case'
                  AND internal_id IS NOT NULL AND source_deleted_at IS NULL
                  AND id > :cursor
                ORDER BY id LIMIT :lim
            ");
            $stmt->bindValue(':c', $connectionId, PDO::PARAM_INT);
            $stmt->bindValue(':cursor', $cursor, PDO::PARAM_INT);
            $stmt->bindValue(':lim', $batch - $processed, PDO::PARAM_INT);
            $stmt->execute();
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

            if (!$rows) {
                // Wrapped (or nothing to check): sweep complete.
                $out['sweep_complete'] = true;
                break;
            }

            foreach ($rows as $mapping) {
                if ($processed >= $batch || time() >= $deadline) {
                    break 2;
                }
                $mappingId = (int)$mapping['id'];
                if (!$first && $delayMs > 0) {
                    usleep($delayMs * 1000);
                }
                $first = false;

                // One verification with bounded inline retries: a single
                // sporadic vendor error (masked-400 server_error flaps
                // are routine) must not cost the whole pass. A 404 is a
                // definitive answer category and never retried; persistent
                // failure after the retries still aborts the pass.
                $retries = self::intEnv('OD_DELETE_RECONCILE_REQUEST_RETRIES', self::REQUEST_RETRIES);
                $retryDelayMs = self::intEnv('OD_DELETE_RECONCILE_RETRY_DELAY_MS', self::RETRY_DELAY_MS);
                $exists = false;
                $failure = null;
                for ($attempt = 0; $attempt <= $retries; $attempt++) {
                    if ($attempt > 0 && $retryDelayMs > 0) {
                        usleep($retryDelayMs * 1000);
                    }
                    try {
                        $exists = $adapter->verifyLabCaseExists($credentials, (int)$mapping['external_id']);
                        $failure = null;
                        break;
                    } catch (OpenDentalApiException $e) {
                        if ($e->category === 'not_found') {
                            $exists = null; // candidate deletion - see below
                            $failure = null;
                            break;
                        }
                        $failure = $e;
                    } catch (Throwable $e) {
                        $failure = $e;
                        break; // unexpected errors are never retried inline
                    }
                }

                if ($failure !== null) {
                    // Persistent failure across inline retries: abort THIS
                    // connection's pass, backoff, leave others alone.
                    if ($failure instanceof OpenDentalApiException) {
                        $lastError = $failure->category . ': ' . substr($failure->getMessage(), 0, 200);
                        $abortCategory = $failure->category;
                        $backoff = ($failure->category === 'rate_limited' && ($failure->retryAfterSeconds ?? 0) > 0)
                            ? min(3600, (int)$failure->retryAfterSeconds)
                            : self::BACKOFF_SECONDS;
                    } else {
                        $lastError = 'unexpected: ' . substr($failure->getMessage(), 0, 200);
                        $abortCategory = 'unexpected_response';
                        $backoff = self::BACKOFF_SECONDS;
                    }
                    $resumeAt = gmdate('Y-m-d H:i:s', time() + $backoff);
                    $out['aborted'] = true;
                    break 2;
                }

                $cursor = $mappingId;
                $processed++;
                $out['verified']++;

                if ($exists === true) {
                    $out['exists']++;
                    if ((int)($mapping['upstream_missing_count'] ?? 0) > 0) {
                        // The "deleted" case reappeared - a 404 was
                        // transient. Reset; never counts toward deletion.
                        $pdo->prepare("
                            UPDATE integration_entity_mappings
                            SET upstream_missing_count = 0, upstream_missing_checked_at = NULL
                            WHERE id = :id
                        ")->execute([':id' => $mappingId]);
                    }
                    continue;
                }

                // Candidate deletion: one independent observation per pass.
                // A re-observation inside RECONFIRM_GAP does not stack.
                $out['missing']++;
                if ($out['missing'] > $maxMissing) {
                    // Mass-missing is a provider-side anomaly or a genuine
                    // mass deletion - either way it needs human review via
                    // the alert, not an automated marking run.
                    $lastError = 'mass_missing: ' . $out['missing'] . ' missing observations in one pass';
                    $abortCategory = 'mass_missing';
                    $resumeAt = gmdate('Y-m-d H:i:s', time() + self::SUSPICIOUS_BACKOFF_SECONDS);
                    $out['aborted'] = true;
                    break 2;
                }
                $evidence = self::recordMissingObservation($pdo, $connectionId, $connection, $mapping, 0);
                if (!empty($evidence['confirmed'])) {
                    $out['confirmed']++;
                }
            }
        }

        // Sweep lifecycle bookkeeping. A pass with a zero cursor and no
        // active sweep begins a new sweep (sweep_started_at); completion
        // clears the active flag and rewinds the cursor. last_progress_at
        // records verified upstream progress - it is the evidence that
        // separates "completing late" from "stalled". consecutive_aborts
        // is diagnostic context for the stall alert.
        $wasActive   = !empty($cfg['sweep_active']) || (int)($cfg['cursor'] ?? 0) > 0;
        $startedAt   = !$wasActive && !$out['sweep_complete']
            ? gmdate('Y-m-d H:i:s')
            : ($cfg['sweep_started_at'] ?? null);
        $newState = array_merge($cfg, [
            'last_run_at'       => gmdate('Y-m-d H:i:s'),
            'last_completed_at' => $out['sweep_complete'] ? gmdate('Y-m-d H:i:s')
                                                          : ($cfg['last_completed_at'] ?? null),
            'sweep_active'      => $out['sweep_complete'] ? 0 : 1,
            'sweep_started_at'  => $out['sweep_complete'] ? null : $startedAt,
            'last_progress_at'  => $out['verified'] > 0 ? gmdate('Y-m-d H:i:s')
                                                        : ($cfg['last_progress_at'] ?? null),
            'consecutive_aborts' => $out['aborted'] ? (int)($cfg['consecutive_aborts'] ?? 0) + 1 : 0,
            'cursor'            => $out['sweep_complete'] ? 0 : $cursor,
            'resume_at'         => $resumeAt,
            'last_error'        => $lastError,
            'last_checked'      => $out['verified'],
            'last_missing'      => $out['missing'],
            'last_confirmed'    => $out['confirmed'],
            'total_confirmed'   => (int)($cfg['total_confirmed'] ?? 0) + $out['confirmed'],
        ]);
        IntegrationManager::updateConfigBlock($pdo, $connectionId, self::CONFIG_BLOCK, $newState);

        // Alerting is stall/age-aware, never per-pass: individual
        // interrupted passes are routine self-healing vendor noise and
        // raise nothing. The warning fires only when no sweep has
        // completed for STALLED_AGE_SECONDS AND no verified progress is
        // recent - genuinely stalled or persistently failing. A sweep
        // completion resolves it with a recovery record. External
        // emission still follows the connection's notification channel.
        if ($out['sweep_complete']) {
            if (IntegrationAlerts::resolve($pdo, $connectionId, self::ALERT_FAILING, 'auto_recovered') > 0) {
                IntegrationAlerts::recovered($pdo, $connectionId, $practiceId,
                    'deletion_reconcile_recovered',
                    'Deletion reconciliation recovered',
                    'A full upstream verification sweep completed normally.');
            }
        } else {
            self::evaluateStallAlert($pdo, $connectionId, $practiceId, $newState);
        }
        return $out;
    }

    /**
     * Raise the stall warning when reconciliation is excessively aged with
     * no recent verified progress. Title/message are deliberately stable
     * (no volatile counters or error excerpts) so dedup can never
     * re-emit on content flapping; evidence rides in the context.
     */
    private static function evaluateStallAlert(PDO $pdo, int $connectionId, int $practiceId, array $state): void {
        $stalledAge = self::intEnv('OD_DELETE_RECONCILE_STALLED_AGE_SEC', self::STALLED_AGE_SECONDS);
        $progressWindow = self::intEnv('OD_DELETE_RECONCILE_PROGRESS_WINDOW_SEC', self::PROGRESS_WINDOW_SECONDS);
        $completedAt = strtotime((string)($state['last_completed_at'] ?? '')) ?: 0;
        $startedAt   = strtotime((string)($state['sweep_started_at'] ?? '')) ?: 0;
        $progressAt  = strtotime((string)($state['last_progress_at'] ?? '')) ?: 0;
        $ageBase = $completedAt > 0 ? $completedAt : $startedAt;
        if ($ageBase <= 0 || (time() - $ageBase) <= $stalledAge) {
            return; // coverage is fresh enough (or sweeping never began)
        }
        if ($progressAt > 0 && (time() - $progressAt) < $progressWindow) {
            return; // actively advancing - completing late, not stalled
        }
        IntegrationAlerts::raise($pdo, $connectionId, $practiceId,
            self::ALERT_FAILING, IntegrationAlerts::SEVERITY_WARNING,
            'Deletion reconciliation stalled',
            'No upstream deletion-verification sweep has completed in over '
                . (int)($stalledAge / 3600) . ' hours and no verified progress is recent.'
                . ' Upstream deletion coverage is degraded until a sweep completes.',
            'Inspect the connection and the recorded deletion_reconcile state; persistent vendor or'
                . ' credential failures must be repaired before sweeps can complete.',
            [
                'category'    => 'stalled',
                'consecutive' => (int)($state['consecutive_aborts'] ?? 0),
                'duration_s'  => time() - $ageBase,
            ]);
    }
}
