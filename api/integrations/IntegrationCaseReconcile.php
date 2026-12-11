<?php
/**
 * Periodic independent reconciliation of already-mapped PMS cases.
 *
 * This sweep deliberately iterates EXISTING case mappings only. It never
 * enumerates or imports unmapped upstream history, so it cannot resurrect
 * the explicitly excluded historical backlog. Each mapped case is turned
 * into a deduplicated normal labcase event; the ordinary event pipeline
 * then re-fetches the upstream lab case AND its linked appointment,
 * synchronizes provider-owned fields, and applies the existing deletion /
 * reconciliation safeguards.
 */
class IntegrationCaseReconcile {
    const DEFAULT_INTERVAL_SECONDS = 21600; // 6h between sweep slices
    const DEFAULT_BATCH = 25;

    private static function config(array $connection): array {
        $cfg = json_decode((string)($connection['config_json'] ?? ''), true);
        return is_array($cfg) && is_array($cfg['case_reconcile'] ?? null) ? $cfg['case_reconcile'] : [];
    }

    private static function patch(PDO $pdo, int $connectionId, array $fields): void {
        IntegrationManager::patchConfigFields($pdo, $connectionId, 'case_reconcile', $fields);
    }

    public static function processDue(PDO $pdo): array {
        $interval = max(3600, min(86400, (int)(getenv('INTEGRATION_CASE_RECONCILE_INTERVAL_SEC') ?: self::DEFAULT_INTERVAL_SECONDS)));
        $batch = max(1, min(100, (int)(getenv('INTEGRATION_CASE_RECONCILE_BATCH') ?: self::DEFAULT_BATCH)));
        $connections = $pdo->query("
            SELECT * FROM integration_connections
            WHERE provider = 'open_dental' AND status = 'active' AND sync_enabled = 1
        ")->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $summary = ['checked' => 0, 'queued' => 0, 'skipped_fresh' => 0, 'locked' => 0];
        foreach ($connections as $connection) {
            $connectionId = (int)$connection['id'];
            $cfg = self::config($connection);
            $last = strtotime((string)($cfg['last_sweep_at'] ?? '')) ?: 0;
            $cursor = (int)($cfg['cursor_mapping_id'] ?? 0);
            // The interval throttles only the start of a NEW sweep. A
            // partially advanced cursor continues on subsequent worker
            // ticks; otherwise even a few hundred mappings would take days
            // to reconcile one batch every six hours.
            if ($cursor === 0 && $last > 0 && time() - $last < $interval) {
                $summary['skipped_fresh']++;
                continue;
            }
            $lock = $pdo->prepare('SELECT GET_LOCK(:n, 0)');
            $lock->execute([':n' => 'integration_case_reconcile_' . $connectionId]);
            if ((int)$lock->fetchColumn() !== 1) {
                $summary['locked']++;
                continue;
            }
            try {
                $cursor = (int)($cfg['cursor_mapping_id'] ?? 0);
                $select = $pdo->prepare("
                    SELECT id, external_id FROM integration_entity_mappings
                    WHERE connection_id = :c AND entity_type = 'case'
                      AND internal_id IS NOT NULL AND id > :cursor
                    ORDER BY id ASC LIMIT {$batch}
                ");
                $select->execute([':c' => $connectionId, ':cursor' => $cursor]);
                $rows = $select->fetchAll(PDO::FETCH_ASSOC) ?: [];
                $wrapped = false;
                if (!$rows) {
                    // No rows beyond the cursor means the sweep is complete.
                    // In particular, when the mapping count is an exact
                    // multiple of the batch size this must close the sweep
                    // rather than immediately re-queue the first batch.
                    $wrapped = true;
                }
                $queued = 0;
                $maxId = $cursor;
                $day = gmdate('Ymd');
                foreach ($rows as $row) {
                    $maxId = max($maxId, (int)$row['id']);
                    $result = IntegrationEvents::record($pdo, $connectionId,
                        IntegrationEvents::EVENT_ENTITY_LABCASE,
                        (string)$row['external_id'],
                        'rc:' . $day . ':' . (int)$row['id'], null);
                    if (!empty($result['inserted'])) {
                        $queued++;
                    }
                }
                $complete = $wrapped || count($rows) < $batch;
                self::patch($pdo, $connectionId, [
                    'last_sweep_at' => gmdate('Y-m-d H:i:s'),
                    'cursor_mapping_id' => $complete ? 0 : $maxId,
                    'last_batch' => count($rows),
                    'last_queued' => $queued,
                    'last_completed_at' => $complete ? gmdate('Y-m-d H:i:s') : ($cfg['last_completed_at'] ?? null),
                ]);
                $summary['checked']++;
                $summary['queued'] += $queued;
                if ($queued > 0) {
                    IntegrationEvents::recordRecoveryAction($pdo, $connectionId, (int)$connection['practice_id'],
                        'periodic_case_reconciliation', 'connection', (string)$connectionId, 'queued', 'system', null, [
                            'count' => $queued,
                        ]);
                }
            } catch (Throwable $e) {
                error_log('[IntegrationCaseReconcile] pass failed for connection ' . $connectionId . ': ' . substr($e->getMessage(), 0, 160));
            } finally {
                try {
                    $pdo->prepare('SELECT RELEASE_LOCK(:n)')->execute([':n' => 'integration_case_reconcile_' . $connectionId]);
                } catch (Throwable $ignored) {}
            }
        }
        return $summary;
    }

    public static function statusProjection(array $connection): array {
        $cfg = self::config($connection);
        return [
            'last_sweep_at' => $cfg['last_sweep_at'] ?? null,
            'last_completed_at' => $cfg['last_completed_at'] ?? null,
            'last_batch' => (int)($cfg['last_batch'] ?? 0),
            'last_queued' => (int)($cfg['last_queued'] ?? 0),
        ];
    }
}
