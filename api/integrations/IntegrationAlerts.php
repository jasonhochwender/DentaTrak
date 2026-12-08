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
 *    at open, at most once per cooldown window while still open, and at
 *    resolution/recovery.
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

    /** Re-emit the log marker for a still-open alert at most this often. */
    const LOG_COOLDOWN_SECONDS = 21600; // 6h

    /**
     * Raise (or dedup-bump) an alert. Returns ['id'=>int,'deduplicated'=>bool].
     * $kind keys the dedup: identical (connection_id, alert_type) rows share
     * one open alert. Safe to call on every health pass.
     */
    public static function raise(PDO $pdo, int $connectionId, int $practiceId,
                                 string $alertType, string $severity,
                                 string $title, string $message,
                                 ?string $recommendedAction = null): array {
        $stmt = $pdo->prepare("
            SELECT id, occurrence_count, cooldown_until FROM integration_admin_alerts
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
            $inCooldown = !empty($existing['cooldown_until'])
                && strtotime((string)$existing['cooldown_until']) > time();
            if (!$inCooldown) {
                $pdo->prepare("UPDATE integration_admin_alerts SET cooldown_until = DATE_ADD(NOW(), INTERVAL :s SECOND) WHERE id = :id")
                    ->execute([':s' => self::LOG_COOLDOWN_SECONDS, ':id' => (int)$existing['id']]);
                self::emitMarker($alertType, $severity, $connectionId, $practiceId,
                    $title . ' (recurrence x' . ((int)$existing['occurrence_count'] + 1) . ')', $message);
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
        self::emitMarker($alertType, $severity, $connectionId, $practiceId, $title, $message);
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
            error_log('[IntegrationAlert] type=' . $alertType . ' severity=info conn=' . $connectionId
                . ' resolution=' . $resolution . ' message="Alert resolved"');
        }
        return $count;
    }

    /**
     * Emit a recovery notification: an info-severity alert created already
     * resolved (record for audit + one log marker, nothing left open).
     */
    public static function recovered(PDO $pdo, int $connectionId, int $practiceId,
                                     string $alertType, string $title, string $message): void {
        $pdo->prepare("
            INSERT INTO integration_admin_alerts
                (connection_id, practice_id, alert_type, severity, title, message,
                 status, occurrence_count, first_seen_at, last_seen_at, resolved_at, resolution)
            VALUES (:c, :p, :t, 'info', :title, :m, 'resolved', 1, NOW(), NOW(), NOW(), 'auto_recovered')
        ")->execute([
            ':c' => $connectionId, ':p' => $practiceId, ':t' => substr($alertType, 0, 48),
            ':title' => substr($title, 0, 200), ':m' => substr($message, 0, 1000),
        ]);
        self::emitMarker($alertType, self::SEVERITY_INFO, $connectionId, $practiceId, $title, $message);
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

    /** One structured log line - the Cloud Logging alert-policy hook. */
    private static function emitMarker(string $alertType, string $severity, int $connectionId,
                                       int $practiceId, string $title, string $message): void {
        error_log('[IntegrationAlert] type=' . $alertType
            . ' severity=' . $severity
            . ' conn=' . $connectionId
            . ' practice=' . $practiceId
            . ' title="' . str_replace('"', "'", $title) . '"'
            . ' message="' . str_replace('"', "'", substr($message, 0, 300)) . '"');
    }
}
