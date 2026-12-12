<?php
/**
 * IntegrationAlerts
 *
 * Lifecycle manager for proactive integration-health alerts aimed at the
 * DentaTrak operations team (and, where actionable, the practice admin).
 *
 * MODEL:
 *  - Every alert is a row in integration_admin_alerts with a lifecycle:
 *    open -> (acknowledged) -> resolved. Recurrences of the same
 *    (connection_id, alert_type) while open do NOT create new rows - they
 *    bump occurrence_count/last_seen_at, so a flapping subscription can
 *    never flood the table.
 *  - Every state transition also emits one structured error_log() line
 *    tagged [IntegrationAlert]. That marker is the documented hook for a
 *    Cloud Logging -> alert-policy pipeline (see
 *    docs/cloud-armor-monitoring.md); dedup means the log line is emitted
 *    at open, on recurrence ONLY when the condition materially changed
 *    (severity escalation or changed content - never merely because time
 *    passed), and at resolution/recovery.
 *  - Recovery emits a dedicated info-level alert type
 *    (subscription_recovered etc.) that is created already resolved: the
 *    record exists for audit/reporting and the log marker exists for the
 *    alerting pipeline, but nothing sits open demanding attention.
 *
 * CONTENT CONTRACT: titles/messages carry practice id, connection id,
 * provider, alert category, timestamps and a recommended action ONLY.
 * Never PHI, patient identifiers, credentials, or callback tokens.
 */

class IntegrationAlerts {

    const STATUS_OPEN         = 'open';
    const STATUS_ACKNOWLEDGED = 'acknowledged';
    const STATUS_RESOLVED     = 'resolved';

    const SEVERITY_INFO     = 'info';
    const SEVERITY_WARNING  = 'warning';
    const SEVERITY_CRITICAL = 'critical';

    /**
     * Notification channels. 'external' (default) emits the
     * [IntegrationAlert] marker the Cloud Logging alert policies match;
     * 'internal' emits [IntegrationSuppressedAlert] instead - the alert
     * row, history and dedup are identical, but the external e-mail
     * pipeline never sees it. Designated per connection via
     * config_json.notifications.channel (super-user managed); NO
     * practice ids are hardcoded anywhere.
     */
    const CHANNEL_EXTERNAL = 'external';
    const CHANNEL_INTERNAL = 'internal';
    const MARKER_TAG             = '[IntegrationAlert]';
    // Deliberately shares NO contiguous substring with MARKER_TAG:
    // even a sloppy substring filter on 'IntegrationAlert' can never
    // match the suppressed tag.
    const MARKER_TAG_SUPPRESSED  = '[IntegrationSuppressedAlert]';

    /**
     * Rate limit for recurrence re-emission. Re-emission additionally
     * requires a material change (severity escalation or a changed
     * message); an unchanged condition never re-emits, so known/steady
     * problems do not produce repeated notifications.
     */
    const LOG_COOLDOWN_SECONDS = 21600; // 6h

    /** Severity ordering for escalation detection. */
    private static function severityRank(string $severity): int {
        switch ($severity) {
            case self::SEVERITY_CRITICAL: return 2;
            case self::SEVERITY_WARNING:  return 1;
            default:                      return 0;
        }
    }

    /** Per-request cache for notificationPolicy()/alertContext(). */
    private static array $alertContextCache = [];

    /**
     * The connection's notification channel. Reads
     * config_json.notifications.channel; anything unrecognized fails open
     * to 'external' so a malformed flag can never silence customer alerts.
     */
    public static function notificationChannel(array $connection): string {
        $cfg = json_decode((string)($connection['config_json'] ?? ''), true);
        $channel = is_array($cfg)
            ? (string)($cfg['notifications']['channel'] ?? '')
            : '';
        return $channel === self::CHANNEL_INTERNAL
            ? self::CHANNEL_INTERNAL
            : self::CHANNEL_EXTERNAL;
    }

    /**
     * Enrichment context for one connection: provider, practice name,
     * notification channel. One bounded query per alert transition,
     * request-cached; PHI-free by construction (practice name and
     * provider are operational metadata, never patient data).
     */
    private static function alertContext(PDO $pdo, int $connectionId, int $practiceId): array {
        if (isset(self::$alertContextCache[$connectionId])) {
            return self::$alertContextCache[$connectionId];
        }
        $ctx = ['provider' => '', 'practice_name' => '', 'channel' => self::CHANNEL_EXTERNAL];
        try {
            $stmt = $pdo->prepare("SELECT provider, config_json, practice_id FROM integration_connections WHERE id = :id LIMIT 1");
            $stmt->execute([':id' => $connectionId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                $ctx['provider'] = (string)($row['provider'] ?? '');
                $ctx['channel'] = self::notificationChannel($row);
            }
        } catch (Throwable $e) {
            // Schema drift must never block alerting - degrade to defaults.
        }
        // Practice name is best-effort enrichment - a schema difference
        // must never cost the alert its channel or provider.
        try {
            $stmt = $pdo->prepare("SELECT practice_name FROM practices WHERE id = :id LIMIT 1");
            $stmt->execute([':id' => $practiceId]);
            $ctx['practice_name'] = trim((string)($stmt->fetchColumn() ?: ''));
        } catch (Throwable $e) {
            $ctx['practice_name'] = '';
        }
        self::$alertContextCache[$connectionId] = $ctx;
        return $ctx;
    }

    /**
     * Raise (or dedup-bump) an alert. Returns ['id'=>int,'deduplicated'=>bool].
     * $kind keys the dedup: identical (connection_id, alert_type) rows share
     * one open alert. Safe to call on every health pass.
     */
    public static function raise(PDO $pdo, int $connectionId, int $practiceId,
                                 string $alertType, string $severity,
                                 string $title, string $message,
                                 ?string $recommendedAction = null,
                                 array $context = []): array {
        $ctx = self::alertContext($pdo, $connectionId, $practiceId);
        $stmt = $pdo->prepare("
            SELECT id, occurrence_count, cooldown_until, severity, message FROM integration_admin_alerts
            WHERE connection_id = :c AND alert_type = :t AND status IN ('open','acknowledged')
            ORDER BY id DESC LIMIT 1
        ");
        $stmt->execute([':c' => $connectionId, ':t' => $alertType]);
        $existing = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($existing) {
            $pdo->prepare("
                UPDATE integration_admin_alerts
                SET occurrence_count = occurrence_count + 1, last_seen_at = NOW(),
                    message = :m, recommended_action = :a, severity = :s
                WHERE id = :id
            ")->execute([
                ':m'  => substr($message, 0, 1000),
                ':a'  => $recommendedAction !== null ? substr($recommendedAction, 0, 500) : null,
                ':s'  => $severity,
                ':id' => (int)$existing['id'],
            ]);
            // Re-notify ONLY on material change - never for an unchanged
            // condition. Escalation to a higher severity or a changed
            // message (e.g. more reconciliation candidates or field
            // conflicts) is material; mere passage of time is not.
            // Acknowledged rows follow the same rule, so reviewed
            // conditions stay silent until something genuinely changes.
            $escalated = self::severityRank($severity)
                > self::severityRank((string)($existing['severity'] ?? self::SEVERITY_INFO));
            $messageChanged = substr($message, 0, 1000) !== (string)($existing['message'] ?? '');
            $inCooldown = !empty($existing['cooldown_until'])
                && strtotime((string)$existing['cooldown_until']) > time();
            if (($escalated || $messageChanged) && !$inCooldown) {
                $pdo->prepare("UPDATE integration_admin_alerts SET cooldown_until = DATE_ADD(NOW(), INTERVAL :s SECOND) WHERE id = :id")
                    ->execute([':s' => self::LOG_COOLDOWN_SECONDS, ':id' => (int)$existing['id']]);
                self::emitMarker($alertType, $severity, $connectionId, $practiceId,
                    $title . ' (recurrence x' . ((int)$existing['occurrence_count'] + 1) . ')',
                    $message, $ctx, $context);
            }
            return ['id' => (int)$existing['id'], 'deduplicated' => true];
        }

        $pdo->prepare("
            INSERT INTO integration_admin_alerts
                (connection_id, practice_id, alert_type, severity, title, message,
                 recommended_action, status, occurrence_count, first_seen_at,
                 last_seen_at, cooldown_until)
            VALUES
                (:c, :p, :t, :s, :title, :m, :a, 'open', 1, NOW(), NOW(),
                 DATE_ADD(NOW(), INTERVAL :cd SECOND))
        ")->execute([
            ':c' => $connectionId, ':p' => $practiceId, ':t' => substr($alertType, 0, 48),
            ':s' => $severity, ':title' => substr($title, 0, 200),
            ':m' => substr($message, 0, 1000),
            ':a' => $recommendedAction !== null ? substr($recommendedAction, 0, 500) : null,
            ':cd' => self::LOG_COOLDOWN_SECONDS,
        ]);
        self::emitMarker($alertType, $severity, $connectionId, $practiceId, $title, $message, $ctx, $context);
        return ['id' => (int)$pdo->lastInsertId(), 'deduplicated' => false];
    }

    /**
     * Resolve open alerts of a type on a connection. $resolution records
     * WHY ('auto_recovered' when the health check sees it healthy again,
     * 'admin_repair', 'manual'). Emits the recovery marker once per open
     * alert actually closed.
     * @return int number of alerts resolved
     */
    public static function resolve(PDO $pdo, int $connectionId, string $alertType,
                                   string $resolution, ?int $userId = null): int {
        $stmt = $pdo->prepare("
            UPDATE integration_admin_alerts
            SET status = 'resolved', resolved_at = NOW(), resolved_by_user_id = :u, resolution = :r
            WHERE connection_id = :c AND alert_type = :t AND status IN ('open','acknowledged')
        ");
        $stmt->execute([':u' => $userId, ':r' => $resolution, ':c' => $connectionId, ':t' => $alertType]);
        $count = $stmt->rowCount();
        if ($count > 0) {
            $practiceId = self::alertPracticeId($pdo, $connectionId);
            $ctx = self::alertContext($pdo, $connectionId, $practiceId);
            self::emitMarker($alertType, self::SEVERITY_INFO, $connectionId, $practiceId,
                'Alert resolved', 'Alert resolved', $ctx,
                ['resolution' => $resolution]);
        }
        return $count;
    }

    /** Practice id for a connection - 0 when unavailable. */
    private static function alertPracticeId(PDO $pdo, int $connectionId): int {
        try {
            $stmt = $pdo->prepare("SELECT practice_id FROM integration_connections WHERE id = :id");
            $stmt->execute([':id' => $connectionId]);
            return (int)($stmt->fetchColumn() ?: 0);
        } catch (Throwable $e) {
            return 0;
        }
    }

    /**
     * Emit a recovery notification: an info-severity alert created already
     * resolved (record for audit + one log marker, nothing left open).
     */
    public static function recovered(PDO $pdo, int $connectionId, int $practiceId,
                                     string $alertType, string $title, string $message,
                                     array $context = []): void {
        $ctx = self::alertContext($pdo, $connectionId, $practiceId);
        $pdo->prepare("
            INSERT INTO integration_admin_alerts
                (connection_id, practice_id, alert_type, severity, title, message,
                 status, occurrence_count, first_seen_at, last_seen_at, resolved_at, resolution)
            VALUES (:c, :p, :t, 'info', :title, :m, 'resolved', 1, NOW(), NOW(), NOW(), 'auto_recovered')
        ")->execute([
            ':c' => $connectionId, ':p' => $practiceId, ':t' => substr($alertType, 0, 48),
            ':title' => substr($title, 0, 200), ':m' => substr($message, 0, 1000),
        ]);
        self::emitMarker($alertType, self::SEVERITY_INFO, $connectionId, $practiceId,
            $title, $message, $ctx, $context);
    }

    /**
     * Open alert rows for a connection (newest first) - projection-safe:
     * contains no PHI by construction of raise().
     */
    public static function openForConnection(PDO $pdo, int $connectionId): array {
        $stmt = $pdo->prepare("
            SELECT id, alert_type, severity, title, message, recommended_action,
                   occurrence_count, first_seen_at, last_seen_at
            FROM integration_admin_alerts
            WHERE connection_id = :c AND status IN ('open','acknowledged')
            ORDER BY severity = 'critical' DESC, id DESC
        ");
        try {
            $stmt->execute([':c' => $connectionId]);
        } catch (Throwable $e) {
            return []; // pre-migration schema
        }
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /**
     * One structured log line - the Cloud Logging alert-policy hook.
     *
     * Suppression: internal/test connections (config_json.notifications
     * .channel = 'internal') emit MARKER_TAG_SUPPRESSED instead of
     * MARKER_TAG. The suppressed tag shares no contiguous substring with
     * "[IntegrationAlert]", so neither the exact-match production filters
     * nor a substring filter on 'IntegrationAlert' can match it - no
     * external notification fires while the alert row/history stays
     * complete for the admin surface.
     *
     * Enrichment: provider, practice name, failure category, consecutive
     * count and duration ride in the marker alongside ids. All values
     * are operational metadata - never PHI or credentials.
     */
    private static function emitMarker(string $alertType, string $severity, int $connectionId,
                                       int $practiceId, string $title, string $message,
                                       array $ctx = [], array $context = []): void {
        $channel = $ctx['channel'] ?? self::CHANNEL_EXTERNAL;
        $tag = $channel === self::CHANNEL_INTERNAL
            ? self::MARKER_TAG_SUPPRESSED
            : self::MARKER_TAG;
        $line = $tag . ' type=' . $alertType
            . ' severity=' . $severity
            . ' conn=' . $connectionId
            . ' practice=' . $practiceId;
        if (($ctx['provider'] ?? '') !== '') {
            $line .= ' provider=' . preg_replace('/[^a-z0-9_]/i', '', (string)$ctx['provider']);
        }
        if (($ctx['practice_name'] ?? '') !== '') {
            $line .= ' practice_name="' . str_replace('"', "'", (string)$ctx['practice_name']) . '"';
        }
        foreach (['category', 'resolution'] as $k) {
            if (isset($context[$k]) && $context[$k] !== '') {
                $line .= ' ' . $k . '=' . preg_replace('/[^a-z0-9_]/i', '', (string)$context[$k]);
            }
        }
        if (isset($context['consecutive'])) {
            $line .= ' consecutive=' . (int)$context['consecutive'];
        }
        if (isset($context['duration_s'])) {
            $line .= ' duration_s=' . (int)$context['duration_s'];
        }
        if ($channel === self::CHANNEL_INTERNAL) {
            $line .= ' external=suppressed';
        }
        $line .= ' title="' . str_replace('"', "'", $title) . '"'
            . ' message="' . str_replace('"', "'", substr($message, 0, 300)) . '"';
        error_log($line);
    }
}
