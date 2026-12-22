<?php
/**
 * IntegrationHealth
 *
 * Periodic verification of REMOTE Open Dental subscription state and a
 * truthful aggregate health model for the integration status surfaces.
 *
 * WHY THIS EXISTS (Dec 2026 incident): Open Dental auto-stops a watch
 * subscription after repeated delivery failures (e.g. an edge WAF 403).
 * The local subscription.enabled flag stays true, test_connection still
 * passes (GET /clinics only), and a healthy sibling watch keeps stamping
 * last_delivery_at - so a dead LabCase watch reported "normal" for days.
 * This class polls GET /subscriptions (read-only, free ApiReadAll tier)
 * inside the per-minute worker pass, interval-gated and per-connection
 * locked, and keeps integration_subscription_health current.
 *
 * AGGREGATE HEALTH MODEL (health_status):
 *   healthy      - every expected watch is remotely active with no
 *                  current failures, and the last health check succeeded
 *   degraded     - a non-primary watch is unhealthy, or a watch shows
 *                  current (non-stale) delivery failures
 *   stopped      - the primary LabCase watch is remotely stopped
 *                  (DateTimeStop set) - synchronization is NOT running
 *   unavailable  - the remote API could not be checked repeatedly
 *                  (consecutive check failures) - state unknown because
 *                  we cannot see it, distinct from a real failure
 *   disconnected - connection not in 'active' status
 *   disabled     - subscription block exists but enabled=false
 *   unknown      - subscription configured but never health-checked yet
 *                  (pre-migration, first minute after deploy, or remote
 *                  API never reachable)
 *
 * A STALE FailureReason on an ACTIVE subscription is historical text,
 * not a current failure - it only counts when the watch is stopped or
 * SubsequentFailures is rising. Absence of recent events is never a
 * failure signal: quiet practices legitimately send nothing.
 *
 * READ-ONLY CONTRACT: checkConnection only ever GETs. The single
 * supported write operation lives in repairSubscription(), which is
 * invoked exclusively by an authorized admin action.
 *
 * REPAIR SAFETY: repairSubscription verifies remote state first, never
 * creates a second subscription for a watch that already has one,
 * preserves the registered callback URL/credentials, verifies remote
 * state again after the write, and is cooldown-limited so a broken
 * upstream cannot trigger a repair loop.
 */

require_once __DIR__ . '/IntegrationManager.php';
require_once __DIR__ . '/IntegrationEvents.php';
require_once __DIR__ . '/IntegrationAlerts.php';
require_once __DIR__ . '/SyncEngine.php';

class IntegrationHealth {

    // Aggregate health states (see class docblock).
    const STATUS_HEALTHY      = 'healthy';
    const STATUS_DEGRADED     = 'degraded';
    const STATUS_STOPPED      = 'stopped';
    const STATUS_UNAVAILABLE  = 'unavailable';
    const STATUS_DISCONNECTED = 'disconnected';
    const STATUS_DISABLED     = 'disabled';
    const STATUS_UNKNOWN      = 'unknown';

    /** Default remote-check interval (env-overridable). */
    const HEALTH_INTERVAL_SECONDS = 900; // 15 minutes
    /** Consecutive failed remote checks before reporting 'unavailable'. */
    const UNAVAILABLE_THRESHOLD = 3;
    /** Failed processed events within this window trip an alert. */
    const EVENT_FAILURE_WINDOW_MINUTES = 60;
    const EVENT_FAILURE_THRESHOLD = 3;
    /** A 'received' event older than this is a backlog signal. */
    const QUEUE_BACKLOG_MINUTES = 30;

    /** Pending reconciliation candidates older than this escalate severity. */
    const RECONCILE_STALE_SECONDS = 172800; // 48h

    /**
     * Field-conflict escalation thresholds. Open conflicts are a routine
     * support-review queue (info-severity diagnostics); the alert only
     * becomes warning-actionable when the queue is aged beyond review
     * expectations or unusually large - the support-process signal.
     */
    const CONFLICT_ESCALATE_AGE_SECONDS = 604800; // 7d
    const CONFLICT_ESCALATE_COUNT = 10;
    /** Minimum seconds between repair attempts (per connection). */
    const REPAIR_COOLDOWN_SECONDS = 900;
    /** Open Dental's "not set" datetime sentinel. */
    const OD_NULL_DATE = '0001-01-01 00:00:00';
    /** Manual-case match lookback - only recent user-created cases can be
     *  a stand-in for an incoming lab case. */
    const RECONCILE_LOOKBACK_DAYS = 45;

    const ALERT_SUB_STOPPED        = 'subscription_stopped';
    const ALERT_SUB_DEGRADED       = 'subscription_delivery_failing';
    const ALERT_SUB_ORPHANED       = 'subscription_orphaned';
    const ALERT_CHECK_FAILING      = 'health_check_failing';
    const ALERT_EVENTS_FAILING     = 'event_processing_failing';
    const ALERT_QUEUE_BACKLOG      = 'queue_backlog';
    const ALERT_RECONCILE_PENDING  = 'reconciliation_pending';
    const ALERT_RECOVERY_EXHAUSTED = 'automatic_recovery_exhausted';
    const ALERT_BACKFILL_FAILED    = 'historical_import_failed';
    const ALERT_FIELD_CONFLICTS    = 'field_conflicts_pending';
    const ALERT_IDENTITY_AMBIGUITY = 'patient_identity_ambiguity';
    const ALERT_DISCOVERY_FAILING  = 'case_discovery_failing';
    const ALERT_RECOVERED          = 'subscription_recovered';
    // Token-provider credential health (medit, ds_core) - shared generic
    // types so one policy covers every provider and dedup holds whoever
    // raises first (health check vs the provider's own refresh sweep).
    const ALERT_AUTH_EXPIRING      = 'auth_expiring';
    const ALERT_RECONNECT_REQUIRED = 'auth_reconnect_required';
    const ALERT_CONNECTION_ERROR   = 'connection_error';
    /** Refresh-token expiry this close counts as the actionable window. */
    const AUTH_EXPIRY_ALERT_SECONDS = 86400; // 24h

    // ----------------------------------------------------------------------
    // Worker entry point (per-minute pass; interval-gated + locked)
    // ----------------------------------------------------------------------

    /**
     * Poll remote subscription state for every due Open Dental connection.
     * Read-only with respect to Open Dental and to customer case data; the
     * only writes are health bookkeeping rows and alert records.
     */
    public static function processDue(PDO $pdo): array {
        $interval = (int)(getenv('INTEGRATION_HEALTH_INTERVAL_SEC') ?: self::HEALTH_INTERVAL_SECONDS);
        $interval = max(60, min(3600, $interval));

        $conns = $pdo->query("
            SELECT * FROM integration_connections
            WHERE (provider = 'open_dental' AND status = 'active' AND sync_enabled = 1)
               OR (provider IN ('medit', 'ds_core') AND status IN ('active', 'error', 'reconnect_required') AND sync_enabled = 1)
        ")->fetchAll(PDO::FETCH_ASSOC);

        $summary = ['checked' => 0, 'skipped_fresh' => 0, 'locked' => 0, 'errors' => 0];
        foreach ($conns as $connection) {
            $provider = (string)($connection['provider'] ?? '');
            $isOpenDental = $provider === 'open_dental';
            if ($isOpenDental) {
                $sub = IntegrationEvents::getSubscriptionConfig($connection);
                if ($sub === null || empty($sub['enabled'])) {
                    continue;
                }
                $healthCfg = is_array($sub['health_check'] ?? null) ? $sub['health_check'] : [];
            } else {
                // Token providers have no subscription block - bookkeeping
                // lives at config_json.health_check instead.
                $cfg = json_decode((string)($connection['config_json'] ?? ''), true);
                $healthCfg = is_array($cfg) && is_array($cfg['health_check'] ?? null) ? $cfg['health_check'] : [];
            }
            $lastCheck = strtotime((string)($healthCfg['last_check_at'] ?? '')) ?: 0;
            if ($lastCheck > 0 && (time() - $lastCheck) < $interval) {
                $summary['skipped_fresh']++;
                continue;
            }
            // Per-connection lock mirrors the DS Core/Medit sync pattern.
            $lock = $pdo->prepare('SELECT GET_LOCK(:n, 0)');
            $lock->execute([':n' => 'integration_health_' . (int)$connection['id']]);
            if ((int)$lock->fetchColumn() !== 1) {
                $summary['locked']++;
                continue;
            }
            try {
                if ($isOpenDental) {
                    self::checkConnection($pdo, $connection);
                } else {
                    self::checkTokenConnection($pdo, $connection);
                }
                $summary['checked']++;
            } catch (Throwable $e) {
                $summary['errors']++;
                error_log('[IntegrationHealth] check failed for connection ' . (int)$connection['id']
                    . ': ' . substr($e->getMessage(), 0, 200));
            } finally {
                try {
                    $pdo->prepare('SELECT RELEASE_LOCK(:n)')
                        ->execute([':n' => 'integration_health_' . (int)$connection['id']]);
                } catch (Throwable $t) { /* connection dropped - lock dies with it */ }
            }
        }
        return $summary;
    }

    /**
     * Local-only health evaluation for token-based providers (medit,
     * ds_core): reads the connection row's stored credential metadata -
     * NO remote calls, so this can never mutate provider data or customer
     * cases. Open Dental uses checkConnection() with a remote
     * subscription poll instead.
     *
     * Signals evaluated:
     *   - status 'reconnect_required'   -> critical auth_reconnect_required
     *   - refresh_token_exp already past -> critical (dead credential not
     *     yet flipped - e.g. flagged before the sweep's next attempt)
     *   - refresh_token_exp within 24h   -> warning auth_expiring (the
     *     rotation sweep is already trying; this is the actionable window)
     *   - status 'error'                 -> warning connection_error
     *   - otherwise                      -> all three resolved
     */
    public static function checkTokenConnection(PDO $pdo, array $connection): array {
        $connectionId = (int)$connection['id'];
        $practiceId   = (int)$connection['practice_id'];
        $provider     = (string)($connection['provider'] ?? 'unknown');
        $label        = $provider === 'medit' ? 'Medit Link' : ($provider === 'ds_core' ? 'DS Core' : $provider);
        $status       = (string)($connection['status'] ?? '');
        $cfg          = json_decode((string)($connection['config_json'] ?? ''), true);
        if (!is_array($cfg)) {
            $cfg = [];
        }
        $refreshExp = isset($cfg['refresh_token_exp']) && is_numeric($cfg['refresh_token_exp'])
            ? (int)$cfg['refresh_token_exp'] : null;

        // Bookkeeping: token providers record the check at top-level
        // config.health_check (no subscription block exists for them).
        IntegrationManager::patchConfigFields($pdo, $connectionId, 'health_check', [
            'last_check_at'    => gmdate('Y-m-d H:i:s'),
            'last_check_ok_at' => gmdate('Y-m-d H:i:s'),
        ]);

        $now = time();
        if ($status === 'reconnect_required'
            || ($refreshExp !== null && $refreshExp <= $now)) {
            IntegrationAlerts::raise($pdo, $connectionId, $practiceId,
                self::ALERT_RECONNECT_REQUIRED, IntegrationAlerts::SEVERITY_CRITICAL,
                $label . ' connection requires re-authorization',
                'The ' . $label . ' connection cannot refresh its credentials'
                . ($refreshExp !== null && $refreshExp <= $now
                    ? ' - the refresh token expired ' . gmdate('Y-m-d H:i:s', $refreshExp) . ' UTC.'
                    : ' and is flagged reconnect_required.'),
                'A practice admin must reconnect ' . $label . ' from Settings > Integrations.');
            IntegrationAlerts::resolve($pdo, $connectionId, self::ALERT_AUTH_EXPIRING, 'superseded');
            IntegrationAlerts::resolve($pdo, $connectionId, self::ALERT_CONNECTION_ERROR, 'superseded');
            return ['outcome' => 'checked', 'state' => 'reconnect_required'];
        }
        $unchanged = $provider === 'medit' && $refreshExp !== null
            && ($cfg['unchanged_refresh_exp'] ?? null) === $refreshExp;
        if ($refreshExp !== null && $refreshExp <= $now + self::AUTH_EXPIRY_ALERT_SECONDS) {
            IntegrationAlerts::raise($pdo, $connectionId, $practiceId,
                self::ALERT_AUTH_EXPIRING, IntegrationAlerts::SEVERITY_WARNING,
                $label . ' authorization expiring',
                'The ' . $label . ' refresh credential expires ' . gmdate('Y-m-d H:i:s', $refreshExp)
                . ($unchanged ? ' UTC. Refreshing access did not extend this deadline.' : ' UTC; rotation is being attempted automatically.'),
                $unchanged ? 'Reconnect Medit Link in Settings > Integrations before expiry to avoid a sync interruption.'
                    : 'If rotation does not recover before expiry, reconnect the integration from Settings > Integrations.');
        } else {
            self::resolveWithRecovery($pdo, $connectionId, $practiceId,
                self::ALERT_AUTH_EXPIRING,
                $label . ' authorization renewed',
                'The ' . $label . ' credentials are valid again.');
        }
        if ($status === 'error') {
            IntegrationAlerts::raise($pdo, $connectionId, $practiceId,
                self::ALERT_CONNECTION_ERROR, IntegrationAlerts::SEVERITY_WARNING,
                $label . ' connection in error state',
                'The ' . $label . ' connection reports an error: ' . substr((string)($connection['last_error'] ?? 'unspecified'), 0, 200),
                'Inspect the integration card and recent worker logs.');
        } else {
            self::resolveWithRecovery($pdo, $connectionId, $practiceId,
                self::ALERT_CONNECTION_ERROR,
                $label . ' connection error cleared',
                'The ' . $label . ' connection is no longer in an error state.');
        }
        self::resolveWithRecovery($pdo, $connectionId, $practiceId,
            self::ALERT_RECONNECT_REQUIRED,
            $label . ' connection re-authorized',
            'The ' . $label . ' connection credentials are healthy again.');
        return ['outcome' => 'checked', 'state' => $status];
    }

    /**
     * Resolve an alert type and, ONLY when open rows were actually
     * closed, emit the matching recovery notification. 'superseded'
     * resolutions never produce recovery noise - the superseding alert
     * is itself the notification.
     */
    private static function resolveWithRecovery(PDO $pdo, int $connectionId, int $practiceId,
                                                string $alertType, string $recoveredTitle,
                                                string $recoveredMessage): void {
        if (IntegrationAlerts::resolve($pdo, $connectionId, $alertType, 'auto_recovered') > 0) {
            IntegrationAlerts::recovered($pdo, $connectionId, $practiceId,
                self::ALERT_RECOVERED, $recoveredTitle, $recoveredMessage);
        }
    }

    /**
     * One remote check for a connection: listSubscriptions (read-only),
     * upsert health rows, then raise/resolve alerts on status transitions.
     * Records the check outcome in config_json.subscription.health_check
     * so the aggregate model can report 'unavailable' when the remote API
     * itself is unreachable.
     */
    public static function checkConnection(PDO $pdo, array $connection): array {
        $connectionId = (int)$connection['id'];
        $practiceId   = (int)$connection['practice_id'];
        $sub          = IntegrationEvents::getSubscriptionConfig($connection) ?? [];
        $healthCfg    = is_array($sub['health_check'] ?? null) ? $sub['health_check'] : [];

        $adapter = null;
        try {
            $adapter = IntegrationManager::getAdapter($connection);
        } catch (Throwable $e) {
            $adapter = null;
        }

        $remoteSubs = null;
        $checkError = null;
        if ($adapter !== null && method_exists($adapter, 'listSubscriptions')) {
            try {
                $credentials = IntegrationManager::getConnectionCredentials($pdo, $connectionId);
                $remoteSubs = $adapter->listSubscriptions($credentials);
            } catch (Throwable $e) {
                $checkError = $e;
            }
        } else {
            $checkError = new RuntimeException('Adapter does not support subscription listing.');
        }

        if ($checkError !== null || !is_array($remoteSubs)) {
            // Check itself failed - the connection's remote state is
            // genuinely unknown. Escalate only after repeated failures so
            // transient blips stay quiet.
            $failures = (int)($healthCfg['consecutive_failures'] ?? 0) + 1;
            // Failure-duration bookkeeping: first_failure_at anchors the
            // current outage so alert notifications can carry a real
            // duration_s; it resets when the check succeeds again.
            $firstFailureAt = $failures === 1
                ? gmdate('Y-m-d H:i:s')
                : (string)($healthCfg['first_failure_at'] ?? gmdate('Y-m-d H:i:s'));
            IntegrationManager::patchConfigFields($pdo, $connectionId, 'subscription.health_check', [
                'last_check_at'       => gmdate('Y-m-d H:i:s'),
                'consecutive_failures'=> $failures,
                'first_failure_at'    => $firstFailureAt,
                'last_check_error'    => substr($checkError ? $checkError->getMessage() : 'unreachable', 0, 300),
            ]);
            self::bumpHealthRowFailures($pdo, $connectionId);
            if ($failures >= self::UNAVAILABLE_THRESHOLD) {
                // Severity: an unreachable CUSTOMER connection means sync
                // is down - critical. Internal/test connections keep a
                // warning-level record and their external notification is
                // suppressed by the notification channel inside raise().
                $severity = IntegrationAlerts::notificationChannel($connection)
                    === IntegrationAlerts::CHANNEL_INTERNAL
                    ? IntegrationAlerts::SEVERITY_WARNING
                    : IntegrationAlerts::SEVERITY_CRITICAL;
                $duration = max(0, time() - (strtotime($firstFailureAt) ?: time()));
                IntegrationAlerts::raise($pdo, $connectionId, $practiceId,
                    self::ALERT_CHECK_FAILING, $severity,
                    'Integration health check failing',
                    'Remote Open Dental API could not be verified in repeated consecutive checks.',
                    'Verify outbound connectivity and credentials; inspect the Open Dental API status.',
                    [
                        'category'    => $checkError instanceof OpenDentalApiException
                            ? $checkError->category : 'unexpected_response',
                        'consecutive' => $failures,
                        'duration_s'  => $duration,
                    ]);
            }
            return ['outcome' => 'check_failed', 'consecutive_failures' => $failures];
        }

        // Successful check.
        $priorFailures = (int)($healthCfg['consecutive_failures'] ?? 0);
        IntegrationEvents::updateSubscriptionConfig($pdo, $connectionId, [
            'health_check' => array_merge($healthCfg, [
                'last_check_at'    => gmdate('Y-m-d H:i:s'),
                'last_check_ok_at' => gmdate('Y-m-d H:i:s'),
                'consecutive_failures' => 0,
                'first_failure_at'  => null,
                'last_check_error' => null,
            ]),
        ]);
        if ($priorFailures >= self::UNAVAILABLE_THRESHOLD) {
            $firstFailureAt = strtotime((string)($healthCfg['first_failure_at'] ?? '')) ?: null;
            IntegrationAlerts::resolve($pdo, $connectionId, self::ALERT_CHECK_FAILING, 'auto_recovered');
            IntegrationAlerts::recovered($pdo, $connectionId, $practiceId,
                self::ALERT_RECOVERED, 'Integration health checks recovered',
                'Remote Open Dental API is reachable again.',
                [
                    'consecutive' => $priorFailures,
                    'duration_s'  => $firstFailureAt !== null ? max(0, time() - $firstFailureAt) : 0,
                ]);
        }

        // Registered subscriptions are the ones DentaTrak actually
        // re-registered and uses - the numbers stored in subscription
        // config. Anything else remotely present (an older registration
        // left stopped upstream, or a third-party watch on the same key)
        // is an ORPHAN: it cannot be the live delivery path, so a stopped
        // orphan is administrative noise, not a critical outage.
        $registeredNums = array_filter([
            (int)($sub['subscription_num'] ?? 0),
            (int)($sub['deleted_subscription_num'] ?? 0),
        ]);

        $seenNums = [];
        $registeredStopped = 0;
        $registeredDegraded = 0;
        $orphans = [];
        foreach ($remoteSubs as $remote) {
            if (!is_array($remote) || empty($remote['SubscriptionNum'])) {
                continue;
            }
            $num = (int)$remote['SubscriptionNum'];
            $seenNums[] = $num;
            $registered = in_array($num, $registeredNums, true);
            $eval = self::evaluateRemoteSubscription($remote);
            $prior = self::healthRow($pdo, $connectionId, $num);
            self::upsertHealthRow($pdo, $connectionId, $num, $remote, $eval);
            self::alertOnTransition($pdo, $connectionId, $practiceId, $remote, $eval, $prior, $registered);
            if (!$registered) {
                $orphans[] = ['num' => $num, 'watch' => (string)($remote['WatchTable'] ?? ''), 'status' => $eval['status']];
            } elseif ($eval['stopped']) {
                $registeredStopped++;
            } elseif ($eval['status'] === 'degraded') {
                $registeredDegraded++;
            }
        }

        // No registered subscription stopped -> any standing critical is
        // stale (covers reclassification of previously-alerting orphans
        // and ordinary recovery).
        if ($registeredStopped === 0) {
            IntegrationAlerts::resolve($pdo, $connectionId, self::ALERT_SUB_STOPPED, 'auto_recovered');
        }
        if ($registeredDegraded === 0) {
            self::resolveWithRecovery($pdo, $connectionId, $practiceId,
                self::ALERT_SUB_DEGRADED,
                'Subscription delivery recovered',
                'Remote subscriptions are delivering normally again.');
        }
        if ($orphans) {
            $active = array_filter($orphans, fn($o) => $o['status'] !== 'stopped');
            $desc = implode(', ', array_map(
                fn($o) => '#' . $o['num'] . ' ' . $o['watch'] . ' (' . $o['status'] . ')', $orphans));
            IntegrationAlerts::raise($pdo, $connectionId, $practiceId,
                self::ALERT_SUB_ORPHANED,
                $active ? IntegrationAlerts::SEVERITY_WARNING : IntegrationAlerts::SEVERITY_INFO,
                $active ? 'Unregistered remote subscription active' : 'Unregistered remote subscriptions present',
                'Remote subscription(s) not registered to this connection: ' . $desc . '.'
                . ($active ? ' An active unregistered watch may conflict with the registered subscription.' : ''),
                'Review the remote subscription list; unregistered watches are managed outside DentaTrak.');
        } else {
            self::resolveWithRecovery($pdo, $connectionId, $practiceId,
                self::ALERT_SUB_ORPHANED,
                'Unregistered remote subscriptions cleared',
                'No unregistered remote subscriptions remain on this connection.');
        }

        // A locally-registered watch whose remote row vanished is a real
        // problem (deleted upstream, wrong customer key, etc).
        $missing = array_diff($registeredNums, $seenNums);
        if ($missing) {
            IntegrationAlerts::raise($pdo, $connectionId, $practiceId,
                self::ALERT_SUB_STOPPED, IntegrationAlerts::SEVERITY_CRITICAL,
                'Subscription missing remotely',
                'Subscription number(s) ' . implode(', ', $missing) . ' are registered locally but absent in Open Dental.',
                'Review the connection and re-subscribe if the remote watch was removed.');
        }

        self::evaluateEventPipeline($pdo, $connectionId, $practiceId);
        return ['outcome' => 'checked', 'subscriptions' => count($seenNums)];
    }

    // ----------------------------------------------------------------------
    // Pure evaluation helpers (unit-testable without a database)
    // ----------------------------------------------------------------------

    /**
     * Classify one remote subscription row.
     * @return array {status: healthy|degraded|stopped, stopped: bool,
     *                current_failure: ?string}
     */
    public static function evaluateRemoteSubscription(array $remote): array {
        $stop = (string)($remote['DateTimeStop'] ?? '');
        $stopped = $stop !== '' && $stop !== self::OD_NULL_DATE;
        $subsequent = (int)($remote['SubsequentFailures'] ?? 0);
        $reason = trim((string)($remote['FailureReason'] ?? ''));

        if ($stopped) {
            return ['status' => 'stopped', 'stopped' => true,
                    'current_failure' => $reason !== '' ? substr($reason, 0, 200) : 'Remote subscription stopped.'];
        }
        if ($subsequent > 0) {
            return ['status' => 'degraded', 'stopped' => false,
                    'current_failure' => $reason !== '' ? substr($reason, 0, 200)
                        : 'Remote subscription reports ' . $subsequent . ' consecutive failure(s).'];
        }
        // FailureReason without stop/failures is stale history, not a
        // current failure (the incident's lingering "Forbidden" text).
        return ['status' => 'healthy', 'stopped' => false, 'current_failure' => null];
    }

    /**
     * Aggregate connection health from connection status, local
     * subscription config, and health rows. Pure given its inputs so the
     * full status matrix is unit-testable.
     *
     * @param array $connection  integration_connections row
     * @param ?array $sub        decoded config_json.subscription block
     * @param array  $healthRows integration_subscription_health rows
     * @param array  $healthCfg  config health_check block
     */
    public static function aggregateStatus(array $connection, ?array $sub,
                                           array $healthRows, array $healthCfg): string {
        $connStatus = (string)($connection['status'] ?? '');
        if ($connStatus === 'disabled') {
            return self::STATUS_DISABLED;
        }
        if ($connStatus !== 'active') {
            return self::STATUS_DISCONNECTED;
        }
        if ($sub === null) {
            return self::STATUS_UNKNOWN;
        }
        if (empty($sub['enabled'])) {
            return self::STATUS_DISABLED;
        }
        if ((int)($healthCfg['consecutive_failures'] ?? 0) >= self::UNAVAILABLE_THRESHOLD) {
            return self::STATUS_UNAVAILABLE;
        }
        if (empty($healthRows)) {
            return self::STATUS_UNKNOWN;
        }

        // Only registered subscriptions drive operational health. Orphan
        // remote watches (prior registrations, third-party watches) are
        // surfaced separately via the orphan alert, not the status.
        $registeredNums = array_filter([
            (int)($sub['subscription_num'] ?? 0),
            (int)($sub['deleted_subscription_num'] ?? 0),
        ]);
        $primaryStopped = false;
        $anyUnhealthy   = false;
        $anyRegistered  = false;
        foreach ($healthRows as $row) {
            if ($registeredNums && !in_array((int)($row['subscription_num'] ?? 0), $registeredNums, true)) {
                continue;
            }
            $anyRegistered = true;
            $st = (string)($row['status'] ?? 'unknown');
            if ($st === 'stopped' && strcasecmp((string)($row['watch_table'] ?? ''), 'LabCase') === 0) {
                $primaryStopped = true;
            }
            if ($st !== 'healthy') {
                $anyUnhealthy = true;
            }
        }
        if (!$anyRegistered) {
            // Registered watches were never observed remotely - the missing
            // check in checkConnection reports the real problem.
            return self::STATUS_UNKNOWN;
        }
        if ($primaryStopped) {
            return self::STATUS_STOPPED;
        }
        if ($anyUnhealthy) {
            return self::STATUS_DEGRADED;
        }
        return self::STATUS_HEALTHY;
    }

    // ----------------------------------------------------------------------
    // Projection (feeds IntegrationEvents::subscriptionProjection)
    // ----------------------------------------------------------------------

    /**
     * Health block for the public connection projection. Returns null when
     * the table is unavailable (pre-migration) so callers degrade to the
     * legacy projection rather than breaking the settings surface.
     */
    public static function healthProjection(PDO $pdo, array $connection): ?array {
        try {
            $rows = self::healthRows($pdo, (int)$connection['id']);
        } catch (Throwable $e) {
            return null;
        }
        $sub = IntegrationEvents::getSubscriptionConfig($connection);
        $healthCfg = is_array($sub['health_check'] ?? null) ? $sub['health_check'] : [];
        $status = self::aggregateStatus($connection, $sub, $rows, $healthCfg);

        $registeredNums = array_filter([
            (int)($sub['subscription_num'] ?? 0),
            (int)($sub['deleted_subscription_num'] ?? 0),
        ]);
        $watches = [];
        foreach ($rows as $row) {
            $watches[] = [
                'watch_table'         => $row['watch_table'],
                'registered'          => !$registeredNums || in_array((int)($row['subscription_num'] ?? 0), $registeredNums, true),
                'status'              => $row['status'],
                'remote_active'       => (bool)$row['remote_active'],
                'subsequent_failures' => (int)$row['subsequent_failures'],
                'current_failure'     => $row['status'] === 'healthy' ? null : $row['failure_reason'],
                'last_check_at'       => $row['last_check_at'],
                'last_delivery_at'    => $row['last_delivery_at'],
            ];
        }
        return [
            'status'                 => $status,
            'watches'                => $watches,
            'last_check_at'          => $healthCfg['last_check_at'] ?? null,
            'last_check_ok_at'       => $healthCfg['last_check_ok_at'] ?? null,
            'consecutive_failures'   => (int)($healthCfg['consecutive_failures'] ?? 0),
            'open_alerts'            => IntegrationAlerts::openForConnection($pdo, (int)$connection['id']),
            'pending_reconciliations'=> self::pendingReconciliations($pdo, (int)$connection['id']),
            'repairable'             => self::isRepairable($connection, $sub, $rows),
        ];
    }

    /** True when an admin repair attempt is meaningful right now. */
    private static function isRepairable(array $connection, ?array $sub, array $healthRows): bool {
        if ($sub === null || empty($sub['enabled']) || empty($sub['subscription_num'])) {
            return false;
        }
        if (($connection['status'] ?? '') !== 'active') {
            return false;
        }
        foreach ($healthRows as $row) {
            if ((int)$row['subscription_num'] === (int)$sub['subscription_num']) {
                return !$row['remote_active'];
            }
        }
        // No remote row observed yet - repairable only when we've seen the
        // remote list and the expected watch is missing; unknown = offer it.
        return true;
    }

    // ----------------------------------------------------------------------
    // Authorized repair (admin action only; see integrations.php)
    // ----------------------------------------------------------------------

    /**
     * Restore a remotely-stopped subscription through the supported
     * PUT /subscriptions/{num} operation.
     *
     * Guarantees: verifies remote state before and after the write; never
     * creates a new subscription while any remote row exists for the
     * watch (no duplicates); preserves the registered EndPointUrl and
     * local callback hash (nothing is rotated); cooldown-limited per
     * connection so a still-broken upstream cannot loop repairs.
     *
     * @return array {success:bool, code:string, message:string}
     */
    public static function repairSubscription(PDO $pdo, array $connection, ?int $userId): array {
        $connectionId = (int)$connection['id'];
        $practiceId   = (int)$connection['practice_id'];
        $sub          = IntegrationEvents::getSubscriptionConfig($connection);
        $subNum       = (int)($sub['subscription_num'] ?? 0);

        if ($sub === null || $subNum <= 0) {
            return ['success' => false, 'code' => 'not_configured',
                    'message' => 'No subscription is configured for this connection.'];
        }
        if (($connection['status'] ?? '') !== 'active' || empty($connection['sync_enabled'])) {
            return ['success' => false, 'code' => 'connection_inactive',
                    'message' => 'The integration connection must be active to repair its subscription.'];
        }
        $lastRepair = strtotime((string)($sub['last_repair_at'] ?? '')) ?: 0;
        if ($lastRepair > 0 && (time() - $lastRepair) < self::REPAIR_COOLDOWN_SECONDS) {
            return ['success' => false, 'code' => 'repair_cooldown',
                    'message' => 'A repair was attempted recently. Investigate the cause of the stop before retrying.'];
        }

        try {
            $adapter = IntegrationManager::getAdapter($connection);
        } catch (Throwable $e) {
            return ['success' => false, 'code' => 'no_adapter',
                    'message' => 'No adapter is available for this provider.'];
        }
        if (!method_exists($adapter, 'listSubscriptions') || !method_exists($adapter, 'updateSubscription')) {
            return ['success' => false, 'code' => 'unsupported',
                    'message' => 'This provider does not support subscription repair.'];
        }
        $credentials = IntegrationManager::getConnectionCredentials($pdo, $connectionId);

        try {
            $remoteSubs = $adapter->listSubscriptions($credentials);
        } catch (Throwable $e) {
            return ['success' => false, 'code' => 'remote_unreachable',
                    'message' => 'Could not read the remote subscription state; nothing was changed.'];
        }
        if (!is_array($remoteSubs)) {
            return ['success' => false, 'code' => 'remote_unreachable',
                    'message' => 'Remote subscription state was unreadable; nothing was changed.'];
        }

        $watchTable = (string)($sub['watch_table'] ?? 'LabCase');
        $matching = [];
        $sameWatch = [];
        foreach ($remoteSubs as $remote) {
            if (!is_array($remote)) {
                continue;
            }
            if (strcasecmp((string)($remote['WatchTable'] ?? ''), $watchTable) === 0) {
                $sameWatch[] = $remote;
                if ((int)($remote['SubscriptionNum'] ?? 0) === $subNum) {
                    $matching[] = $remote;
                }
            }
        }

        if (count($matching) === 0) {
            // Never auto-create: a missing remote row could mean a new
            // subscription already exists under a different number, and a
            // blind create risks duplicate watches on the same callback.
            return ['success' => false, 'code' => 'remote_missing',
                    'message' => 'The registered subscription no longer exists remotely. Use Subscribe to re-register; a new subscription will not be created automatically.'];
        }
        if (count($matching) > 1) {
            return ['success' => false, 'code' => 'duplicate_remote',
                    'message' => 'Multiple remote subscriptions share the registered number. Manual investigation is required before changing anything.'];
        }
        // Another same-watch subscription that is still ACTIVE could double
        // deliver to the callback - that is a real conflict. Stopped rows
        // (orphaned prior registrations) deliver nothing and do not block.
        foreach ($sameWatch as $other) {
            if ((int)($other['SubscriptionNum'] ?? 0) === $subNum) {
                continue;
            }
            if (!self::evaluateRemoteSubscription($other)['stopped']) {
                return ['success' => false, 'code' => 'duplicate_remote',
                        'message' => 'Another active remote subscription exists for this watch table. Manual investigation is required before changing anything.'];
            }
        }

        $remote = $matching[0];
        $eval = self::evaluateRemoteSubscription($remote);
        if (!$eval['stopped']) {
            self::upsertHealthRow($pdo, $connectionId, $subNum, $remote, $eval);
            return ['success' => true, 'code' => 'already_active',
                    'message' => 'The remote subscription is already active; no repair was needed.'];
        }

        // Clear DateTimeStop through the supported PUT operation. The
        // registered EndPointUrl is sent back unchanged so the existing
        // callback token keeps working - no rotation, no duplication.
        try {
            $adapter->updateSubscription($credentials, $subNum, [
                'DateTimeStop' => self::OD_NULL_DATE,
            ]);
        } catch (Throwable $e) {
            IntegrationEvents::updateSubscriptionConfig($pdo, $connectionId, [
                'last_repair_at' => gmdate('Y-m-d H:i:s'),
            ]);
            return ['success' => false, 'code' => 'repair_failed',
                    'message' => 'Remote repair request was rejected: ' . substr($e->getMessage(), 0, 200)];
        }
        IntegrationEvents::updateSubscriptionConfig($pdo, $connectionId, [
            'last_repair_at' => gmdate('Y-m-d H:i:s'),
        ]);

        // Verify remotely before reporting success.
        try {
            $verify = $adapter->listSubscriptions($credentials);
        } catch (Throwable $e) {
            return ['success' => false, 'code' => 'verify_failed',
                    'message' => 'Repair was submitted but remote verification failed; check subscription state manually.'];
        }
        $verified = false;
        foreach ((array)$verify as $remoteAfter) {
            if (is_array($remoteAfter) && (int)($remoteAfter['SubscriptionNum'] ?? 0) === $subNum) {
                $after = self::evaluateRemoteSubscription($remoteAfter);
                $verified = !$after['stopped'];
                self::upsertHealthRow($pdo, $connectionId, $subNum, $remoteAfter, $after);
            }
        }
        if (!$verified) {
            return ['success' => false, 'code' => 'verify_failed',
                    'message' => 'Remote subscription still reports stopped after repair; the underlying delivery failure likely persists.'];
        }

        IntegrationAlerts::resolve($pdo, $connectionId, self::ALERT_SUB_STOPPED, 'admin_repair', $userId);
        IntegrationAlerts::recovered($pdo, $connectionId, $practiceId,
            self::ALERT_RECOVERED, 'Subscription restored by administrator',
            'The remotely stopped ' . $watchTable . ' subscription was re-enabled and verified active.');
        return ['success' => true, 'code' => 'repaired',
                'message' => 'Remote subscription re-enabled and verified active.'];
    }

    // ----------------------------------------------------------------------
    // Event pipeline health (worker-driven signals)
    // ----------------------------------------------------------------------

    /** Alert on event-processing failures and queue backlog for a connection. */
    private static function evaluateEventPipeline(PDO $pdo, int $connectionId, int $practiceId): void {
        try {
            self::autoRecoverEligibleEvents($pdo, $connectionId, $practiceId);

            // Exhausted automatic recovery is a distinct operational state:
            // the event is transient by category, but the bounded safety
            // policy deliberately stopped resurrecting it. This must be
            // visible separately from ordinary permanent validation/auth
            // failures because an authorized retry is the intended action.
            $exhausted = $pdo->prepare("
                SELECT COUNT(*) FROM integration_external_events
                WHERE connection_id = :c AND status = 'failed'
                  AND failure_category IN ('network','timeout','server_error','rate_limited','econnector_offline')
                  AND auto_recovery_count >= 2
                  AND processed_at >= (NOW() - INTERVAL 3 DAY)
            ");
            $exhausted->execute([':c' => $connectionId]);
            $exhaustedCount = (int)$exhausted->fetchColumn();
            if ($exhaustedCount > 0) {
                IntegrationAlerts::raise($pdo, $connectionId, $practiceId,
                    self::ALERT_RECOVERY_EXHAUSTED, IntegrationAlerts::SEVERITY_WARNING,
                    'Automatic event recovery exhausted',
                    $exhaustedCount . ' transient integration event failure(s) reached the automatic recovery limit.',
                    'Review the connection health in Practice Administration and retry eligible failures after the upstream cause is resolved.');
            } else {
                self::resolveWithRecovery($pdo, $connectionId, $practiceId,
                    self::ALERT_RECOVERY_EXHAUSTED,
                    'Automatic recovery backlog cleared',
                    'No transient integration failures remain at the automatic recovery limit.');
            }

            $failed = $pdo->prepare("
                SELECT COUNT(*) FROM integration_external_events
                WHERE connection_id = :c AND status = 'failed'
                  AND processed_at >= (NOW() - INTERVAL :w MINUTE)
            ");
            $failed->execute([':c' => $connectionId, ':w' => self::EVENT_FAILURE_WINDOW_MINUTES]);
            $failedCount = (int)$failed->fetchColumn();
            if ($failedCount >= self::EVENT_FAILURE_THRESHOLD) {
                IntegrationAlerts::raise($pdo, $connectionId, $practiceId,
                    self::ALERT_EVENTS_FAILING, IntegrationAlerts::SEVERITY_CRITICAL,
                    'Event processing repeatedly failing',
                    'Integration events are repeatedly failing within a ' . self::EVENT_FAILURE_WINDOW_MINUTES . '-minute window.',
                    'Inspect failed events and the provider API; retry after resolving the cause.',
                    ['consecutive' => $failedCount]);
            } else {
                self::resolveWithRecovery($pdo, $connectionId, $practiceId,
                    self::ALERT_EVENTS_FAILING,
                    'Event processing recovered',
                    'Integration events are processing normally again.');
            }

            $backlog = $pdo->prepare("
                SELECT COUNT(*) FROM integration_external_events
                WHERE connection_id = :c AND status IN ('received','processing')
                  AND received_at <= (NOW() - INTERVAL :b MINUTE)
            ");
            $backlog->execute([':c' => $connectionId, ':b' => self::QUEUE_BACKLOG_MINUTES]);
            $backlogCount = (int)$backlog->fetchColumn();
            if ($backlogCount > 0) {
                IntegrationAlerts::raise($pdo, $connectionId, $practiceId,
                    self::ALERT_QUEUE_BACKLOG, IntegrationAlerts::SEVERITY_WARNING,
                    'Integration event backlog',
                    'Integration events have been pending for over ' . self::QUEUE_BACKLOG_MINUTES . ' minutes.',
                    'Verify the event worker scheduler is running and the connection is entitled.',
                    ['consecutive' => $backlogCount]);
            } else {
                self::resolveWithRecovery($pdo, $connectionId, $practiceId,
                    self::ALERT_QUEUE_BACKLOG,
                    'Integration event backlog cleared',
                    'The integration event queue is draining normally again.');
            }

            // Unresolved reconciliation candidates: keep the alert open and
            // re-emit the marker every log cooldown (a standing reminder);
            // escalate severity once the oldest candidate is stale.
            $pending = $pdo->prepare("
                SELECT COUNT(*) AS n, MIN(created_at) AS oldest
                FROM integration_reconciliation_candidates
                WHERE connection_id = :c AND status = 'pending'
            ");
            $pending->execute([':c' => $connectionId]);
            $pendingRow = $pending->fetch(PDO::FETCH_ASSOC) ?: [];
            $pendingCount = (int)($pendingRow['n'] ?? 0);
            if ($pendingCount > 0) {
                $stale = !empty($pendingRow['oldest'])
                    && strtotime((string)$pendingRow['oldest']) <= time() - self::RECONCILE_STALE_SECONDS;
                // Count/age ride in the context, never the message text:
                // queue-size flapping must not qualify as a material change
                // that re-emits the notification marker. Severity escalation
                // (fresh info -> stale warning) remains the material signal.
                IntegrationAlerts::raise($pdo, $connectionId, $practiceId,
                    self::ALERT_RECONCILE_PENDING,
                    $stale ? IntegrationAlerts::SEVERITY_WARNING : IntegrationAlerts::SEVERITY_INFO,
                    'Possible manually-created case needs review',
                    'Reconciliation candidate(s) await admin review.'
                        . ' Severity escalates when the oldest candidate is open over '
                        . (int)(self::RECONCILE_STALE_SECONDS / 3600) . 'h.',
                    'Open Integrations > review pending reconciliations.',
                    [
                        'category'    => 'reconciliation_pending',
                        'consecutive' => $pendingCount,
                        'duration_s'  => !empty($pendingRow['oldest'])
                            ? max(0, time() - (strtotime((string)$pendingRow['oldest']) ?: time())) : 0,
                    ]);
            } else {
                IntegrationAlerts::resolve($pdo, $connectionId, self::ALERT_RECONCILE_PENDING, 'resolved');
            }

            // Field-ownership conflicts mean synchronization is deliberately
            // preserving an intentional local edit. They are not failures -
            // they are a support-review queue with no time pressure and no
            // practice-visible effect. Routine presence is therefore
            // info-severity diagnostics only; the alert escalates to
            // warning solely when the QUEUE itself becomes operationally
            // meaningful (aged beyond review expectations or unusually
            // large), which is the support-process signal worth paging.
            // The message text is deliberately stable - the count and age
            // ride in the context, so queue-size flapping can never
            // re-emit the marker as a "material change".
            $conflictStmt = $pdo->prepare("
                SELECT COUNT(*) AS n, MIN(first_seen_at) AS oldest
                FROM integration_field_conflicts
                WHERE connection_id = :c AND status = 'open'
            ");
            $conflictStmt->execute([':c' => $connectionId]);
            $conflictRow = $conflictStmt->fetch(PDO::FETCH_ASSOC) ?: [];
            $conflictCount = (int)($conflictRow['n'] ?? 0);
            if ($conflictCount > 0) {
                $oldestTs = !empty($conflictRow['oldest']) ? strtotime((string)$conflictRow['oldest']) : time();
                $conflictAge = max(0, time() - ($oldestTs ?: time()));
                $escalateAge = (int)(getenv('INTEGRATION_CONFLICT_ESCALATE_AGE_SEC') ?: self::CONFLICT_ESCALATE_AGE_SECONDS);
                $escalateCount = (int)(getenv('INTEGRATION_CONFLICT_ESCALATE_COUNT') ?: self::CONFLICT_ESCALATE_COUNT);
                $escalated = $conflictAge >= $escalateAge || $conflictCount >= $escalateCount;
                IntegrationAlerts::raise($pdo, $connectionId, $practiceId,
                    self::ALERT_FIELD_CONFLICTS,
                    $escalated ? IntegrationAlerts::SEVERITY_WARNING : IntegrationAlerts::SEVERITY_INFO,
                    'Integration field conflicts need support review',
                    'Genuinely ambiguous field discrepancies are preserved pending DentaTrak support review.'
                        . ' Deterministic ownership rules resolve routine divergence automatically; only true ambiguity reaches this queue.'
                        . ' Severity escalates only when the queue itself is aged or unusually large.',
                    'Internal: review open rows in integration_field_conflicts via the platform administration surface, determine the correct value with upstream evidence, and correct deliberately. Never involves the practice.',
                    [
                        'category'    => 'field_conflicts',
                        'consecutive' => $conflictCount,
                        'duration_s'  => $conflictAge,
                    ]);
            } else {
                self::resolveWithRecovery($pdo, $connectionId, $practiceId,
                    self::ALERT_FIELD_CONFLICTS,
                    'Integration field conflicts resolved',
                    'No open provider-owned field conflicts remain.');
            }
        } catch (Throwable $e) {
            // Pipeline evaluation must never break the health pass.
            error_log('[IntegrationHealth] pipeline evaluation failed: ' . substr($e->getMessage(), 0, 200));
        }
    }

    // ----------------------------------------------------------------------
    // Reconciliation (manually-created cases during an outage)
    // ----------------------------------------------------------------------

    /**
     * Find existing UNMAPPED, user-created cases that plausibly correspond
     * to an incoming external record. Confidence signals only - the caller
     * (import path) holds the import; an admin resolves link/import/deny.
     *
     * Matching rule: normalized patient first+last name equality AND a DOB
     * match whenever both sides carry one (a DOB mismatch disqualifies).
     * Additional identifying signals (due/appointment date overlap) raise
     * confidence but never substitute for identity.
     *
     * @return array<int,array{case_id:string,confidence:string,signals:array}>
     */
    public static function findCandidateCases(PDO $pdo, int $connectionId, int $practiceId,
                                              CanonicalCase $canonical): array {
        $extFirst = self::normName((string)($canonical->patientFirstName ?? ''));
        $extLast  = self::normName((string)($canonical->patientLastName ?? ''));
        if ($extFirst === '' && $extLast === '') {
            return []; // cannot establish identity at all - import normally
        }
        $extDob = self::normDate((string)($canonical->patientDob ?? ''));
        $externalId = (string)($canonical->externalCaseId ?? '');

        $stmt = $pdo->prepare("
            SELECT c.case_id, c.patient_first_name, c.patient_last_name, c.patient_dob,
                   c.due_date, c.patient_appointment_date, c.created_at
            FROM cases_cache c
            WHERE c.practice_id = :p
              AND c.archived = 0
              AND c.created_by_user_id IS NOT NULL
              AND c.created_at >= (NOW() - INTERVAL :d DAY)
              AND NOT EXISTS (
                    SELECT 1 FROM integration_entity_mappings m
                    WHERE m.connection_id = :c AND m.internal_id = c.case_id)
              AND NOT EXISTS (
                    SELECT 1 FROM integration_reconciliation_candidates r
                    WHERE r.connection_id = :c2 AND r.external_id = :e
                      AND r.candidate_case_id = c.case_id AND r.status <> 'pending')
        ");
        $stmt->execute([':p' => $practiceId, ':d' => self::RECONCILE_LOOKBACK_DAYS,
                        ':c' => $connectionId, ':c2' => $connectionId, ':e' => $externalId]);

        $candidates = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $first = self::normName(self::decryptField((string)($row['patient_first_name'] ?? '')));
            $last  = self::normName(self::decryptField((string)($row['patient_last_name'] ?? '')));
            if ($first !== $extFirst || $last !== $extLast) {
                continue;
            }
            $signals = ['name_exact'];
            $dob = self::normDate(self::decryptField((string)($row['patient_dob'] ?? '')));
            if ($extDob !== null && $dob !== null) {
                if ($dob !== $extDob) {
                    continue; // same name, different person - do not hold
                }
                $signals[] = 'dob_match';
            } else {
                $signals[] = 'dob_unverified';
            }
            if (self::datesOverlap((string)($row['due_date'] ?? ''), (string)($row['patient_appointment_date'] ?? ''), $canonical)) {
                $signals[] = 'date_overlap';
            }
            $candidates[] = [
                'case_id'    => (string)$row['case_id'],
                'confidence' => in_array('dob_match', $signals, true) ? 'strong' : 'possible',
                'signals'    => $signals,
                'case_created_at' => $row['created_at'],
            ];
        }
        return $candidates;
    }

    /**
     * Record reconciliation candidates (idempotent per
     * connection+external+case) and raise the admin-visible alert once.
     */
    public static function holdForReconciliation(PDO $pdo, array $connection,
                                                 CanonicalCase $canonical, array $candidates, int $eventId): void {
        $connectionId = (int)$connection['id'];
        $practiceId   = (int)$connection['practice_id'];
        $externalId   = (string)$canonical->externalCaseId;
        foreach ($candidates as $cand) {
            $pdo->prepare("
                INSERT IGNORE INTO integration_reconciliation_candidates
                    (connection_id, practice_id, external_id, candidate_case_id,
                     match_signals_json, status, created_event_id)
                VALUES (:c, :p, :e, :case, :sig, 'pending', :ev)
            ")->execute([
                ':c' => $connectionId, ':p' => $practiceId, ':e' => substr($externalId, 0, 128),
                ':case' => substr($cand['case_id'], 0, 64),
                ':sig' => json_encode(['confidence' => $cand['confidence'], 'signals' => $cand['signals'],
                                       'case_created_at' => $cand['case_created_at'] ?? null]),
                ':ev' => $eventId,
            ]);
        }
        IntegrationAlerts::raise($pdo, $connectionId, $practiceId,
            self::ALERT_RECONCILE_PENDING, IntegrationAlerts::SEVERITY_INFO,
            'Possible manually-created case needs review',
            'An incoming lab case appears to match an existing manually-created case. The import is held pending review - link it or import as new.',
            'Open Integrations > review pending reconciliations.');
    }

    /** Pending candidates for the connection (projection-safe, no PHI). */
    public static function pendingReconciliations(PDO $pdo, int $connectionId): array {
        try {
            $stmt = $pdo->prepare("
                SELECT r.id, r.external_id, r.candidate_case_id, r.match_signals_json,
                       r.created_at, c.status AS case_status, c.case_type,
                       c.due_date AS case_due_date, c.created_at AS case_created_at
                FROM integration_reconciliation_candidates r
                LEFT JOIN cases_cache c ON c.case_id = r.candidate_case_id
                WHERE r.connection_id = :c AND r.status = 'pending'
                ORDER BY r.id ASC
            ");
            $stmt->execute([':c' => $connectionId]);
            $out = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $sig = json_decode((string)($row['match_signals_json'] ?? ''), true);
                $out[] = [
                    'id'               => (int)$row['id'],
                    'external_id'      => $row['external_id'],
                    'case_id'          => $row['candidate_case_id'],
                    'confidence'       => $sig['confidence'] ?? 'possible',
                    'case_status'      => $row['case_status'],
                    'case_type'        => $row['case_type'],
                    'case_due_date'    => $row['case_due_date'],
                    'case_created_at'  => $row['case_created_at'],
                    'detected_at'      => $row['created_at'],
                ];
            }
            return $out;
        } catch (Throwable $e) {
            return []; // pre-migration
        }
    }

    /**
     * Resolve a pending reconciliation candidate.
     *
     *  - link:    bind the external record to the existing case (mapping +
     *             a resync event so OD-owned fields converge); sibling
     *             candidates for the same external id are superseded.
     *  - import:  the external record is genuinely new - all pending
     *             candidates for it resolve and a fresh import event runs.
     *  - dismiss: this candidate is not a match; if no pending candidates
     *             remain for the external id, import proceeds.
     *
     * @return array {success:bool, message:string}
     */
    public static function resolveReconciliation(PDO $pdo, array $connection, int $candidateId,
                                                 string $action, ?int $userId): array {
        $connectionId = (int)$connection['id'];
        $stmt = $pdo->prepare("
            SELECT * FROM integration_reconciliation_candidates
            WHERE id = :id AND connection_id = :c AND status = 'pending'
        ");
        $stmt->execute([':id' => $candidateId, ':c' => $connectionId]);
        $cand = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$cand) {
            return ['success' => false, 'message' => 'Candidate not found or already resolved.'];
        }
        $externalId = (string)$cand['external_id'];

        if ($action === 'link') {
            $caseId = (string)$cand['candidate_case_id'];
            // The case must still exist, belong to the practice, and be
            // unmapped - anything else is an admin-visible conflict.
            // Archived cases are deliberately linkable: archiving is a
            // workflow state (typically completed work), not absence. A
            // manually-created case the office delivered and archived
            // before the integration activated is exactly the historical
            // record the upstream record corresponds to - refusing the
            // link would strand the candidate forever or force a duplicate
            // import. Linking never unarchives; sync writes converge into
            // the archived case harmlessly.
            $check = $pdo->prepare("
                SELECT 1 FROM cases_cache WHERE case_id = :id AND practice_id = :p
            ");
            $check->execute([':id' => $caseId, ':p' => (int)$connection['practice_id']]);
            if (!$check->fetchColumn()) {
                return ['success' => false, 'message' => 'The candidate case no longer exists.'];
            }
            $existing = SyncEngine::findMapping($pdo, $connectionId, SyncEngine::ENTITY_CASE, $externalId);
            if ($existing && !empty($existing['internal_id']) && $existing['internal_id'] !== $caseId) {
                return ['success' => false, 'message' => 'External record is already mapped to a different case.'];
            }
            $reservation = SyncEngine::reserveMapping(
                $pdo, $connectionId, SyncEngine::ENTITY_CASE, $externalId, null, null, null);
            if (!SyncEngine::attachInternalId($pdo, (int)$reservation['mapping']['id'], 'case', $caseId)) {
                return ['success' => false, 'message' => 'Mapping could not be attached; another process may have resolved it.'];
            }
            self::resolveCandidateRows($pdo, $connectionId, $externalId, $candidateId, 'linked', $userId, 'superseded');
            // Queue a resync so OD-owned fields converge onto the linked case.
            IntegrationEvents::record($pdo, $connectionId, IntegrationEvents::EVENT_ENTITY_LABCASE,
                $externalId, 'reconlink:' . $candidateId, null);
            self::resolveAlertIfClear($pdo, $connectionId);
            return ['success' => true, 'message' => 'External record linked to the existing case; a resync event is queued.'];
        }

        if ($action === 'import') {
            self::resolveCandidateRows($pdo, $connectionId, $externalId, $candidateId, 'import_new', $userId, 'superseded');
            IntegrationEvents::record($pdo, $connectionId, IntegrationEvents::EVENT_ENTITY_LABCASE,
                $externalId, 'reconimport:' . $candidateId, null);
            self::resolveAlertIfClear($pdo, $connectionId);
            return ['success' => true, 'message' => 'Candidate dismissed; the external record will be imported as a new case.'];
        }

        if ($action === 'dismiss') {
            self::resolveCandidateRows($pdo, $connectionId, $externalId, $candidateId, 'not_a_match', $userId, null);
            // If nothing else is pending for this external id, let the
            // import proceed - it was only held on account of candidates.
            $pending = $pdo->prepare("
                SELECT COUNT(*) FROM integration_reconciliation_candidates
                WHERE connection_id = :c AND external_id = :e AND status = 'pending'
            ");
            $pending->execute([':c' => $connectionId, ':e' => $externalId]);
            if ((int)$pending->fetchColumn() === 0) {
                IntegrationEvents::record($pdo, $connectionId, IntegrationEvents::EVENT_ENTITY_LABCASE,
                    $externalId, 'recondismiss:' . $candidateId . ':' . time(), null);
                self::resolveAlertIfClear($pdo, $connectionId);
            }
            return ['success' => true, 'message' => 'Candidate dismissed as not a match.'];
        }

        return ['success' => false, 'message' => 'Unknown resolution action.'];
    }

    /**
     * Candidates that must hold an unmapped import for this external id:
     * already-pending rows win (re-deliveries stay held), otherwise fresh
     * matches are detected and recorded.
     */
    public static function findPendingHolds(PDO $pdo, array $connection,
                                            CanonicalCase $canonical, int $eventId): array {
        $connectionId = (int)$connection['id'];
        try {
            $existing = $pdo->prepare("
                SELECT candidate_case_id, match_signals_json, created_at
                FROM integration_reconciliation_candidates
                WHERE connection_id = :c AND external_id = :e AND status = 'pending'
            ");
            $existing->execute([':c' => $connectionId, ':e' => (string)$canonical->externalCaseId]);
            $pending = $existing->fetchAll(PDO::FETCH_ASSOC);
            if ($pending) {
                $out = [];
                foreach ($pending as $row) {
                    $sig = json_decode((string)($row['match_signals_json'] ?? ''), true) ?: [];
                    $out[] = ['case_id' => $row['candidate_case_id'],
                              'confidence' => $sig['confidence'] ?? 'possible',
                              'signals' => $sig['signals'] ?? [],
                              'case_created_at' => $sig['case_created_at'] ?? null];
                }
                return $out;
            }
        } catch (Throwable $e) {
            return []; // pre-migration schema - never block imports
        }

        $candidates = self::findCandidateCases($pdo, $connectionId, (int)$connection['practice_id'], $canonical);
        if (!empty($candidates)) {
            self::holdForReconciliation($pdo, $connection, $canonical, $candidates, $eventId);
        }
        return $candidates;
    }

    // ----------------------------------------------------------------------
    // Retry of failed events (automatic bounded + admin-visible recovery)
    // ----------------------------------------------------------------------

    /**
     * Bounded automatic recovery for failures whose category is known to be
     * transient upstream instability. At most two automatic resurrections
     * per event, five events per connection/pass, and only recent rows.
     * Auth, validation, malformed-data and conflict outcomes are never
     * automatically retried.
     */
    public static function autoRecoverEligibleEvents(PDO $pdo, int $connectionId, int $practiceId): array {
        try {
            $stmt = $pdo->prepare("
                SELECT id FROM integration_external_events
                WHERE connection_id = :c AND status = 'failed'
                  AND failure_category IN ('network','timeout','server_error','rate_limited','econnector_offline')
                  AND auto_recovery_count < 2
                  AND processed_at >= (NOW() - INTERVAL 3 DAY)
                ORDER BY id ASC LIMIT 5
            ");
            $stmt->execute([':c' => $connectionId]);
            $ids = $stmt->fetchAll(PDO::FETCH_COLUMN) ?: [];
            $requeued = 0;
            foreach ($ids as $id) {
                $upd = $pdo->prepare("
                    UPDATE integration_external_events
                    SET status = 'received', attempts = 0, last_error = NULL,
                        next_retry_at = DATE_ADD(NOW(), INTERVAL 5 MINUTE),
                        claimed_at = NULL, processed_at = NULL,
                        auto_recovery_count = auto_recovery_count + 1
                    WHERE id = :id AND status = 'failed' AND auto_recovery_count < 2
                ");
                $upd->execute([':id' => (int)$id]);
                if ($upd->rowCount() > 0) {
                    $requeued++;
                    IntegrationEvents::recordRecoveryAction($pdo, $connectionId, $practiceId,
                        'automatic_event_recovery', 'external_event', (string)$id, 'requeued');
                }
            }
            return ['requeued' => $requeued];
        } catch (Throwable $e) {
            return ['requeued' => 0]; // pre-migration or lock contention must not break health checks
        }
    }

    /**
     * Requeue terminally-failed events for a connection so the normal
     * claim/retry path re-attempts them. Bounded: only 'failed' rows from
     * the recent window, capped, and never 'entity_gone' (deleted upstream
     * is a fact, not a failure).
     * @return int number of events requeued
     */
    public static function retryFailedEvents(PDO $pdo, int $connectionId, int $max = 50): array {
        $stmt = $pdo->prepare("
            SELECT id FROM integration_external_events
            WHERE connection_id = :c AND status = 'failed'
              AND processed_at >= (NOW() - INTERVAL 30 DAY)
            ORDER BY id DESC LIMIT :lim
        ");
        $stmt->bindValue(':c', $connectionId, PDO::PARAM_INT);
        $stmt->bindValue(':lim', max(1, min(200, $max)), PDO::PARAM_INT);
        $stmt->execute();
        $ids = $stmt->fetchAll(PDO::FETCH_COLUMN);
        if (!$ids) {
            return ['requeued' => 0];
        }
        $in = implode(',', array_map('intval', $ids));
        $upd = $pdo->exec("
            UPDATE integration_external_events
            SET status = 'received', attempts = 0, last_error = NULL,
                next_retry_at = NOW(), claimed_at = NULL
            WHERE id IN ({$in}) AND status = 'failed'
        ");
        return ['requeued' => (int)$upd];
    }

    // ----------------------------------------------------------------------
    // Internals
    // ----------------------------------------------------------------------

    private static function healthRow(PDO $pdo, int $connectionId, int $subNum): ?array {
        try {
            $stmt = $pdo->prepare("SELECT * FROM integration_subscription_health WHERE connection_id = :c AND subscription_num = :n");
            $stmt->execute([':c' => $connectionId, ':n' => $subNum]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            return $row === false ? null : $row;
        } catch (Throwable $e) {
            return null;
        }
    }

    private static function healthRows(PDO $pdo, int $connectionId): array {
        $stmt = $pdo->prepare("SELECT * FROM integration_subscription_health WHERE connection_id = :c");
        $stmt->execute([':c' => $connectionId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    private static function upsertHealthRow(PDO $pdo, int $connectionId, int $subNum,
                                            array $remote, array $eval): void {
        $pdo->prepare("
            INSERT INTO integration_subscription_health
                (connection_id, subscription_num, watch_table, remote_active,
                 date_time_stop, subsequent_failures, failure_reason,
                 last_delivery_at, last_check_at, last_check_ok_at,
                 consecutive_failures, status)
            VALUES
                (:c, :n, :w, :active, :stop, :sf, :fr,
                 :ld, NOW(), NOW(), 0, :st)
            ON DUPLICATE KEY UPDATE
                watch_table = VALUES(watch_table),
                remote_active = VALUES(remote_active),
                date_time_stop = VALUES(date_time_stop),
                subsequent_failures = VALUES(subsequent_failures),
                failure_reason = VALUES(failure_reason),
                last_delivery_at = VALUES(last_delivery_at),
                last_check_at = NOW(),
                last_check_ok_at = NOW(),
                consecutive_failures = 0,
                status = VALUES(status)
        ")->execute([
            ':c' => $connectionId, ':n' => $subNum,
            ':w' => substr((string)($remote['WatchTable'] ?? ''), 0, 64),
            ':active' => $eval['stopped'] ? 0 : 1,
            ':stop' => (string)($remote['DateTimeStop'] ?? '') !== '' && $remote['DateTimeStop'] !== self::OD_NULL_DATE
                ? substr((string)$remote['DateTimeStop'], 0, 32) : null,
            ':sf' => (int)($remote['SubsequentFailures'] ?? 0),
            ':fr' => isset($remote['FailureReason']) && $remote['FailureReason'] !== ''
                ? substr((string)$remote['FailureReason'], 0, 500) : null,
            ':ld' => isset($remote['DateTimeLastDelivery']) && $remote['DateTimeLastDelivery'] !== self::OD_NULL_DATE
                ? substr((string)$remote['DateTimeLastDelivery'], 0, 32) : null,
            ':st' => $eval['status'],
        ]);
    }

    private static function bumpHealthRowFailures(PDO $pdo, int $connectionId): void {
        try {
            $pdo->prepare("
                UPDATE integration_subscription_health
                SET consecutive_failures = consecutive_failures + 1, last_check_at = NOW()
                WHERE connection_id = :c
            ")->execute([':c' => $connectionId]);
        } catch (Throwable $e) { /* pre-migration */ }
    }

    /** Raise/resolve alerts when a watch's evaluated status changes. */
    private static function alertOnTransition(PDO $pdo, int $connectionId, int $practiceId,
                                              array $remote, array $eval, ?array $prior,
                                              bool $registered = true): void {
        $watch   = (string)($remote['WatchTable'] ?? 'LabCase');
        $priorSt = $prior['status'] ?? null;
        $newSt   = $eval['status'];

        // Unregistered (orphan) remote subscriptions are not the delivery
        // path DentaTrak uses: their state never warrants the critical
        // stopped alert or the recovered marker. They are surfaced once
        // per pass by the orphan check in checkConnection.
        if (!$registered) {
            return;
        }

        if ($newSt === 'stopped') {
            IntegrationAlerts::raise($pdo, $connectionId, $practiceId,
                self::ALERT_SUB_STOPPED, IntegrationAlerts::SEVERITY_CRITICAL,
                'Remote subscription stopped (' . $watch . ')',
                'Open Dental stopped the ' . $watch . ' subscription: ' . ($eval['current_failure'] ?? 'reason unknown'),
                'Investigate delivery failures, then use Repair Subscription to re-enable.');
        } elseif ($priorSt === 'stopped') {
            IntegrationAlerts::resolve($pdo, $connectionId, self::ALERT_SUB_STOPPED, 'auto_recovered');
            IntegrationAlerts::recovered($pdo, $connectionId, $practiceId,
                self::ALERT_RECOVERED, 'Subscription recovered (' . $watch . ')',
                'The ' . $watch . ' subscription is active again.');
        }

        if ($newSt === 'degraded') {
            IntegrationAlerts::raise($pdo, $connectionId, $practiceId,
                self::ALERT_SUB_DEGRADED, IntegrationAlerts::SEVERITY_WARNING,
                'Subscription delivery failures (' . $watch . ')',
                'Open Dental reports consecutive delivery failures on the ' . $watch . ' subscription.',
                'Check the webhook endpoint and edge WAF before Open Dental stops the subscription.');
        } elseif ($priorSt === 'degraded') {
            IntegrationAlerts::resolve($pdo, $connectionId, self::ALERT_SUB_DEGRADED, 'auto_recovered');
        }
    }

    private static function resolveCandidateRows(PDO $pdo, int $connectionId, string $externalId,
                                                 int $resolvedId, string $resolution, ?int $userId,
                                                 ?string $siblingResolution): void {
        $pdo->prepare("
            UPDATE integration_reconciliation_candidates
            SET status = 'resolved', resolution = :r, resolved_at = NOW(), resolved_by_user_id = :u
            WHERE id = :id AND status = 'pending'
        ")->execute([':r' => $resolution, ':u' => $userId, ':id' => $resolvedId]);
        if ($siblingResolution !== null) {
            $pdo->prepare("
                UPDATE integration_reconciliation_candidates
                SET status = 'resolved', resolution = :r, resolved_at = NOW(), resolved_by_user_id = :u
                WHERE connection_id = :c AND external_id = :e AND id <> :id AND status = 'pending'
            ")->execute([':r' => $siblingResolution, ':u' => $userId, ':c' => $connectionId,
                         ':e' => $externalId, ':id' => $resolvedId]);
        }
    }

    private static function resolveAlertIfClear(PDO $pdo, int $connectionId): void {
        $stmt = $pdo->prepare("
            SELECT COUNT(*) FROM integration_reconciliation_candidates
            WHERE connection_id = :c AND status = 'pending'
        ");
        $stmt->execute([':c' => $connectionId]);
        if ((int)$stmt->fetchColumn() === 0) {
            IntegrationAlerts::resolve($pdo, $connectionId, self::ALERT_RECONCILE_PENDING, 'resolved');
        }
    }

    private static function normName(string $s): string {
        $s = strtolower(trim($s));
        return (string)preg_replace('/[^a-z0-9]/', '', $s);
    }

    private static function normDate(string $s): ?string {
        $s = trim($s);
        if ($s === '') {
            return null;
        }
        $ts = strtotime($s);
        return $ts === false ? null : gmdate('Y-m-d', $ts);
    }

    private static function decryptField(string $v): string {
        if ($v === '') {
            return '';
        }
        try {
            $d = PIIEncryption::decrypt($v);
            return is_string($d) && $d !== '' ? $d : $v;
        } catch (Throwable $e) {
            return $v;
        }
    }

    /** Loose date corroboration - a supporting signal only, never required. */
    private static function datesOverlap(string $caseDue, string $caseAppt, CanonicalCase $canonical): bool {
        $cands = [];
        foreach ([$caseDue, $caseAppt] as $d) {
            $t = strtotime(trim($d));
            if ($t !== false) {
                $cands[] = gmdate('Y-m-d', $t);
            }
        }
        $exts = [];
        foreach ([(string)($canonical->dueDate ?? ''), (string)($canonical->appointmentDate ?? '')] as $d) {
            $t = strtotime(trim($d));
            if ($t !== false) {
                $exts[] = gmdate('Y-m-d', $t);
            }
        }
        return (bool)array_intersect($cands, $exts);
    }
}
