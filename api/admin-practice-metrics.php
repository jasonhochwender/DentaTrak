<?php
/**
 * Shared aggregate metrics for platform administration.
 *
 * These helpers are read-only and batch-oriented. They intentionally use the
 * canonical cases_cache record and cached practice_storage_usage rows; they
 * never scan object storage, enumerate files, or expose patient/file data.
 */

require_once __DIR__ . '/workflow-stages.php';

function apmTableExists(PDO $pdo, string $table): bool {
    try {
        $stmt = $pdo->prepare("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1");
        $stmt->execute([$table]);
        return (bool)$stmt->fetchColumn();
    } catch (Throwable $e) {
        return false;
    }
}

function apmColumnExists(PDO $pdo, string $table, string $column): bool {
    try {
        $stmt = $pdo->prepare("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1");
        $stmt->execute([$table, $column]);
        return (bool)$stmt->fetchColumn();
    } catch (Throwable $e) {
        return false;
    }
}

function apmPlaceholders(array $ids): string {
    return implode(',', array_fill(0, count($ids), '?'));
}

/**
 * Resolve the terminal (last active) workflow status for each practice in one
 * practices query. Missing workflow configuration uses the standard defaults.
 *
 * @return array<int,string>
 */
function apmTerminalStatuses(PDO $pdo, array $practiceIds): array {
    $practiceIds = array_values(array_unique(array_map('intval', $practiceIds)));
    if (!$practiceIds) return [];

    $columnsByPractice = [];
    if (!apmColumnExists($pdo, 'practices', 'workflow_columns')) {
        foreach ($practiceIds as $id) {
            $columns = getDefaultWorkflowColumns();
            $last = 'Delivered';
            foreach ($columns as $column) {
                if (empty($column['archived'])) $last = $column['id'];
            }
            $columnsByPractice[$id] = $last;
        }
        return $columnsByPractice;
    }

    $stmt = $pdo->prepare("SELECT id, workflow_columns FROM practices WHERE id IN (" . apmPlaceholders($practiceIds) . ")");
    $stmt->execute($practiceIds);
    $rawById = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $rawById[(int)$row['id']] = $row['workflow_columns'];
    }

    foreach ($practiceIds as $id) {
        $columns = null;
        $raw = $rawById[$id] ?? null;
        if (is_string($raw) && $raw !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded) && $decoded) {
                $columns = normalizeWorkflowColumns($decoded);
            }
        }
        if (!$columns) {
            $columns = getDefaultWorkflowColumns();
        }
        $last = 'Delivered';
        foreach ($columns as $column) {
            if (empty($column['archived'])) {
                $last = (string)$column['id'];
            }
        }
        $columnsByPractice[$id] = $last;
    }
    return $columnsByPractice;
}

/**
 * Fold grouped case rows into the canonical inventory model used by admin:
 * active = not archived and not in the practice's terminal workflow column;
 * delivered = not archived and in that terminal column; archived = archived.
 *
 * Pure function kept separate for regression tests.
 */
function apmFoldCaseInventory(array $groupedRows, array $terminalStatuses, array $activityRows = []): array {
    $out = [];
    foreach ($groupedRows as $row) {
        $pid = (int)$row['practice_id'];
        if (!isset($out[$pid])) {
            $out[$pid] = [
                'total_cases' => 0,
                'active_cases' => 0,
                'delivered_cases' => 0,
                'archived_cases' => 0,
                'demo_cases' => 0,
                'created_last_30_days' => 0,
                'last_case_created_at' => null,
                'last_case_activity' => null,
            ];
        }
        $terminal = $terminalStatuses[$pid] ?? 'Delivered';
        $count = (int)($row['case_count'] ?? 0);
        $demo = (int)($row['demo_cases'] ?? 0);
        $created30 = (int)($row['created_last_30_days'] ?? 0);
        $archived = !empty($row['archived']);
        $status = (string)($row['status'] ?? '');

        $out[$pid]['total_cases'] += $count;
        $out[$pid]['demo_cases'] += $demo;
        $out[$pid]['created_last_30_days'] += $created30;
        if ($archived) {
            $out[$pid]['archived_cases'] += $count;
        } elseif ($status === $terminal) {
            $out[$pid]['delivered_cases'] += $count;
        } else {
            $out[$pid]['active_cases'] += $count;
        }

        $created = $row['last_case_created_at'] ?? null;
        if ($created && (!$out[$pid]['last_case_created_at'] || $created > $out[$pid]['last_case_created_at'])) {
            $out[$pid]['last_case_created_at'] = $created;
        }
    }

    foreach ($activityRows as $row) {
        $pid = (int)($row['practice_id'] ?? 0);
        if (!$pid) continue;
        if (!isset($out[$pid])) {
            $out[$pid] = [
                'total_cases' => 0,
                'active_cases' => 0,
                'delivered_cases' => 0,
                'archived_cases' => 0,
                'demo_cases' => 0,
                'created_last_30_days' => 0,
                'last_case_created_at' => null,
                'last_case_activity' => null,
            ];
        }
        $activity = $row['last_case_activity'] ?? null;
        if ($activity && (!$out[$pid]['last_case_activity'] || $activity > $out[$pid]['last_case_activity'])) {
            $out[$pid]['last_case_activity'] = $activity;
        }
    }

    foreach ($out as $pid => &$m) {
        $last = $m['last_case_created_at'];
        if ($m['last_case_activity'] && (!$last || $m['last_case_activity'] > $last)) {
            $last = $m['last_case_activity'];
        }
        $m['last_activity_at'] = $last;
        $m['is_demo_cases_only'] = $m['total_cases'] > 0 && $m['demo_cases'] === $m['total_cases'];
    }
    unset($m);
    return $out;
}

/**
 * Batch case inventory for a set of practices.
 *
 * @return array<int,array>
 */
function apmBatchCaseInventory(PDO $pdo, array $practiceIds): array {
    $practiceIds = array_values(array_unique(array_map('intval', $practiceIds)));
    if (!$practiceIds) return [];
    $ph = apmPlaceholders($practiceIds);

    $grouped = [];
    try {
        $stmt = $pdo->prepare("
            SELECT practice_id, status, archived,
                   COUNT(*) AS case_count,
                   SUM(DATE(STR_TO_DATE(LEFT(creation_date, 10), '%Y-%m-%d')) >= DATE_SUB(CURDATE(), INTERVAL 30 DAY)) AS created_last_30_days,
                   SUM(demo_generation_run_id IS NOT NULL OR LEFT(case_id, 5) = 'demo_') AS demo_cases,
                   MAX(STR_TO_DATE(LEFT(creation_date, 10), '%Y-%m-%d')) AS last_case_created_at
            FROM cases_cache
            WHERE practice_id IN ($ph)
            GROUP BY practice_id, status, archived
        ");
        $stmt->execute($practiceIds);
        $grouped = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        error_log('[admin-metrics] case inventory failed: ' . $e->getMessage());
    }

    $activity = [];
    try {
        if (apmTableExists($pdo, 'case_activity_log')) {
            $stmt = $pdo->prepare("
                SELECT c.practice_id, MAX(l.created_at) AS last_case_activity
                FROM cases_cache c
                JOIN case_activity_log l ON l.case_id = c.case_id
                WHERE c.practice_id IN ($ph)
                GROUP BY c.practice_id
            ");
            $stmt->execute($practiceIds);
            $activity = $stmt->fetchAll(PDO::FETCH_ASSOC);
        }
    } catch (Throwable $e) {
        error_log('[admin-metrics] case activity scan failed: ' . $e->getMessage());
    }

    return apmFoldCaseInventory($grouped, apmTerminalStatuses($pdo, $practiceIds), $activity);
}

/** Normalize one cached storage row into the admin status vocabulary. */
function apmStorageStatus(?array $row): array {
    if (!$row) {
        return [
            'status' => 'uncalculated',
            'total_bytes' => null,
            'calculated_at' => null,
            'unmeasured_files' => 0,
            'complete' => false,
            'last_error' => null,
            'measurement_notes' => [],
        ];
    }
    $status = 'uncalculated';
    $notes = json_decode($row['measurement_notes'] ?? '', true);
    if (!is_array($notes)) $notes = [];
    if (($row['status'] ?? '') === 'running') {
        $status = 'refreshing';
    } elseif (!empty($row['last_error'])) {
        $status = 'error';
    } elseif (($row['calculated_at'] ?? null) !== null) {
        $status = ((int)($row['unmeasured_files'] ?? 0) > 0 || !empty($notes)) ? 'partial' : 'measured';
    }
    return [
        'status' => $status,
        'total_bytes' => $row['total_bytes'] !== null ? (int)$row['total_bytes'] : null,
        'calculated_at' => $row['calculated_at'] ?? null,
        'unmeasured_files' => (int)($row['unmeasured_files'] ?? 0),
        'complete' => $status === 'measured',
        'last_error' => !empty($row['last_error']) ? (string)$row['last_error'] : null,
        'measurement_notes' => array_values($notes),
    ];
}

/** Batch cached storage usage by practice. Never calculates or scans storage. */
function apmBatchStorageUsage(PDO $pdo, array $practiceIds): array {
    $practiceIds = array_values(array_unique(array_map('intval', $practiceIds)));
    if (!$practiceIds || !apmTableExists($pdo, 'practice_storage_usage')) return [];
    $stmt = $pdo->prepare("SELECT * FROM practice_storage_usage WHERE practice_id IN (" . apmPlaceholders($practiceIds) . ")");
    $stmt->execute($practiceIds);
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $out[(int)$row['practice_id']] = apmStorageStatus($row);
    }
    return $out;
}

/**
 * Identify demo/test practices using all existing metadata signals: explicit
 * practices.is_demo, non-deleted demo generation runs, and practices whose
 * stored cases are exclusively demo-marked.
 *
 * @return array<int,bool> practice id => true
 */
function apmDemoPracticeMap(PDO $pdo, array $practiceIds, array $caseInventory = []): array {
    $practiceIds = array_values(array_unique(array_map('intval', $practiceIds)));
    $map = array_fill_keys($practiceIds, false);
    if (!$practiceIds) return $map;
    $ph = apmPlaceholders($practiceIds);

    try {
        if (apmColumnExists($pdo, 'practices', 'is_demo')) {
            $stmt = $pdo->prepare("SELECT id FROM practices WHERE is_demo = 1 AND id IN ($ph)");
            $stmt->execute($practiceIds);
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) $map[(int)$id] = true;
        }
    } catch (Throwable $e) { /* guarded */ }

    try {
        if (apmTableExists($pdo, 'demo_generation_runs')) {
            $stmt = $pdo->prepare("SELECT DISTINCT practice_id FROM demo_generation_runs WHERE status <> 'deleted' AND practice_id IN ($ph)");
            $stmt->execute($practiceIds);
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) $map[(int)$id] = true;
        }
    } catch (Throwable $e) { /* guarded */ }

    foreach ($caseInventory as $pid => $inventory) {
        if (!empty($inventory['is_demo_cases_only'])) {
            $map[(int)$pid] = true;
        }
    }
    return $map;
}

/**
 * Resolution-aware failed-event counts. Historical failure totals are retained
 * separately; a failed row is treated as superseded only when the same entity
 * later reached a non-failed terminal outcome. No external ids are exposed.
 *
 * @return array<int,array{failed_events:int,resolved_failed_events:int,unresolved_failed_events:int,unresolved_failed_entities:int}>
 */
function apmBatchIntegrationFailureResolution(PDO $pdo, array $connectionIds): array {
    $connectionIds = array_values(array_unique(array_map('intval', $connectionIds)));
    if (!$connectionIds || !apmTableExists($pdo, 'integration_external_events')) return [];
    $ph = apmPlaceholders($connectionIds);
    $out = [];
    foreach ($connectionIds as $cid) {
        $out[$cid] = ['failed_events' => 0, 'resolved_failed_events' => 0, 'unresolved_failed_events' => 0, 'unresolved_failed_entities' => 0];
    }
    try {
        $f = $pdo->prepare("SELECT connection_id, external_entity_type, external_entity_id, processed_at FROM integration_external_events WHERE connection_id IN ($ph) AND status='failed' AND processed_at >= (NOW() - INTERVAL 30 DAY)");
        $f->execute($connectionIds);
        $failedRows = $f->fetchAll(PDO::FETCH_ASSOC);
        if (!$failedRows) return $out;

        $s = $pdo->prepare("SELECT connection_id, external_entity_type, external_entity_id, processed_at FROM integration_external_events WHERE connection_id IN ($ph) AND status <> 'failed' AND processed_at IS NOT NULL AND processed_at >= (NOW() - INTERVAL 45 DAY)");
        $s->execute($connectionIds);
        $success = [];
        foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $key = (int)$row['connection_id'] . '|' . (string)$row['external_entity_type'] . '|' . (string)$row['external_entity_id'];
            $success[$key][] = (string)$row['processed_at'];
        }
        $unresolvedEntities = [];
        foreach ($failedRows as $row) {
            $cid = (int)$row['connection_id'];
            if (!isset($out[$cid])) continue;
            $out[$cid]['failed_events']++;
            $key = $cid . '|' . (string)$row['external_entity_type'] . '|' . (string)$row['external_entity_id'];
            $resolved = false;
            foreach ($success[$key] ?? [] as $successAt) {
                if ($successAt > (string)$row['processed_at']) { $resolved = true; break; }
            }
            if ($resolved) $out[$cid]['resolved_failed_events']++;
            else {
                $out[$cid]['unresolved_failed_events']++;
                $unresolvedEntities[$cid][$key] = true;
            }
        }
        foreach ($unresolvedEntities as $cid => $entities) {
            $out[$cid]['unresolved_failed_entities'] = count($entities);
        }
    } catch (Throwable $e) { /* optional diagnostic rollup */ }
    return $out;
}

/**
 * Lightweight batch integration health for directory rows. This deliberately
 * avoids IntegrationManager::toPublicConnection(), whose detailed projection
 * performs several per-connection queries. Detail screens lazy-load that full
 * projection only for the selected practice.
 */
/**
 * Registration-aware sync status from per-subscription health rows.
 * Mirrors the canonical rule in IntegrationHealth::aggregateStatus: only
 * subscriptions the connection itself registered drive operational health.
 * Orphan remote watches (leftover prior registrations, third-party watches
 * on the same key) are surfaced through the orphan alert, never through the
 * sync status - otherwise a healthy connection with stopped orphans
 * permanently misreports as "stopped" (observed on the internal demo
 * practice, and reachable by any customer who re-registers).
 *
 * Returns null when no usable rows exist at all so the caller can apply
 * its own fallbacks; 'unknown' when rows exist but none are registered.
 */
function apmSyncStatusFromHealthRows(?array $rows, array $registeredNums): ?string {
    if (!$rows) return null;
    $rank = ['stopped' => 5, 'disconnected' => 5, 'degraded' => 4, 'unavailable' => 3, 'disabled' => 3, 'unknown' => 2, 'healthy' => 1];
    $best = null;
    $bestRank = 0;
    $sawRegistered = false;
    foreach ($rows as $row) {
        if ($registeredNums && !in_array((int)($row['subscription_num'] ?? 0), $registeredNums, true)) {
            continue;
        }
        $sawRegistered = true;
        $st = (string)($row['status'] ?? 'unknown');
        $r = $rank[$st] ?? 2;
        if ($r > $bestRank) { $bestRank = $r; $best = $st; }
    }
    if (!$sawRegistered) return 'unknown';
    return $best ?? 'unknown';
}

function apmBatchIntegrationHealth(PDO $pdo, array $practiceIds): array {
    $practiceIds = array_values(array_unique(array_map('intval', $practiceIds)));
    if (!$practiceIds || !apmTableExists($pdo, 'integration_connections')) return [];
    $ph = apmPlaceholders($practiceIds);

    $stmt = $pdo->prepare("SELECT * FROM integration_connections WHERE practice_id IN ($ph) ORDER BY practice_id, provider");
    $stmt->execute($practiceIds);
    $connections = $stmt->fetchAll(PDO::FETCH_ASSOC);
    if (!$connections) return [];

    $connIds = array_map(fn($r) => (int)$r['id'], $connections);
    $cph = apmPlaceholders($connIds);
    $failureResolution = apmBatchIntegrationFailureResolution($pdo, $connIds);
    $failed = [];
    $lastEvents = [];
    $imported = [];
    $healthRows = [];
    $alerts = [];
    $reconcile = [];

    if (apmTableExists($pdo, 'integration_external_events')) {
        try {
            $q = $pdo->prepare("SELECT connection_id, COUNT(*) AS n, MAX(received_at) AS last_event FROM integration_external_events WHERE connection_id IN ($cph) AND status = 'failed' AND processed_at >= (NOW() - INTERVAL 30 DAY) GROUP BY connection_id");
            $q->execute($connIds);
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $failed[(int)$r['connection_id']] = (int)$r['n'];
            $q = $pdo->prepare("SELECT connection_id, MAX(received_at) AS last_event FROM integration_external_events WHERE connection_id IN ($cph) GROUP BY connection_id");
            $q->execute($connIds);
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $lastEvents[(int)$r['connection_id']] = $r['last_event'];
        } catch (Throwable $e) { /* optional */ }
    }
    if (apmTableExists($pdo, 'integration_entity_mappings')) {
        try {
            $q = $pdo->prepare("SELECT connection_id, COUNT(*) AS n FROM integration_entity_mappings WHERE connection_id IN ($cph) AND entity_type = 'case' AND internal_id IS NOT NULL GROUP BY connection_id");
            $q->execute($connIds);
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $imported[(int)$r['connection_id']] = (int)$r['n'];
        } catch (Throwable $e) { /* optional */ }
    }
    if (apmTableExists($pdo, 'integration_subscription_health')) {
        try {
            $q = $pdo->prepare("SELECT connection_id, subscription_num, watch_table, status, last_delivery_at, last_check_ok_at, consecutive_failures FROM integration_subscription_health WHERE connection_id IN ($cph)");
            $q->execute($connIds);
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $cid = (int)$r['connection_id'];
                if (!isset($healthRows[$cid])) $healthRows[$cid] = ['rows' => [], 'last_delivery_at' => null, 'last_check_ok_at' => null, 'consecutive_failures' => 0];
                $healthRows[$cid]['rows'][] = [
                    'subscription_num' => (int)$r['subscription_num'],
                    'status'           => (string)$r['status'],
                ];
                foreach (['last_delivery_at', 'last_check_ok_at'] as $k) {
                    if (!empty($r[$k]) && (!$healthRows[$cid][$k] || $r[$k] > $healthRows[$cid][$k])) $healthRows[$cid][$k] = $r[$k];
                }
                $healthRows[$cid]['consecutive_failures'] += (int)$r['consecutive_failures'];
            }
        } catch (Throwable $e) { /* optional */ }
    }
    if (apmTableExists($pdo, 'integration_admin_alerts')) {
        try {
            $q = $pdo->prepare("SELECT connection_id, severity, COUNT(*) AS n, MAX(last_seen_at) AS last_seen_at FROM integration_admin_alerts WHERE connection_id IN ($cph) AND status = 'open' GROUP BY connection_id, severity");
            $q->execute($connIds);
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $cid = (int)$r['connection_id'];
                if (!isset($alerts[$cid])) $alerts[$cid] = ['open' => 0, 'critical' => 0, 'actionable' => 0, 'last_seen_at' => null];
                $n = (int)$r['n'];
                $alerts[$cid]['open'] += $n;
                if (in_array(strtolower((string)$r['severity']), ['critical', 'error'], true)) $alerts[$cid]['critical'] += $n;
                // Info-severity rows are diagnostics/review-queue items,
                // not integration-health problems; only warning and
                // above may degrade the health assessment.
                if (strtolower((string)$r['severity']) !== 'info') $alerts[$cid]['actionable'] += $n;
                if (!empty($r['last_seen_at']) && (!$alerts[$cid]['last_seen_at'] || $r['last_seen_at'] > $alerts[$cid]['last_seen_at'])) $alerts[$cid]['last_seen_at'] = $r['last_seen_at'];
            }
        } catch (Throwable $e) { /* optional */ }
    }
    if (apmTableExists($pdo, 'integration_reconciliation_candidates')) {
        try {
            $q = $pdo->prepare("SELECT connection_id, COUNT(*) AS n FROM integration_reconciliation_candidates WHERE connection_id IN ($cph) AND status = 'pending' GROUP BY connection_id");
            $q->execute($connIds);
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $reconcile[(int)$r['connection_id']] = (int)$r['n'];
        } catch (Throwable $e) { /* optional */ }
    }
    $lastCaseWrites = [];
    if (apmTableExists($pdo, 'case_updates') && apmTableExists($pdo, 'integration_entity_mappings')) {
        try {
            $q = $pdo->prepare("SELECT m.connection_id, MAX(cu.updated_at) AS last_case_write_at
                FROM case_updates cu
                JOIN integration_entity_mappings m
                  ON m.internal_id = cu.case_id
                 AND m.entity_type = 'case'
                WHERE m.connection_id IN ($cph)
                  AND cu.update_type IN ('create', 'update')
                  AND cu.updated_by LIKE 'integration:%'
                GROUP BY m.connection_id");
            $q->execute($connIds);
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $lastCaseWrites[(int)$r['connection_id']] = $r['last_case_write_at'];
        } catch (Throwable $e) { /* optional */ }
    }

    $out = [];
    foreach ($connections as $conn) {
        $pid = (int)$conn['practice_id'];
        $cid = (int)$conn['id'];
        $provider = (string)$conn['provider'];
        $config = json_decode($conn['config_json'] ?? '', true);
        if (!is_array($config)) $config = [];
        $subscription = is_array($config['subscription'] ?? null) ? $config['subscription'] : [];
        $status = (string)($conn['status'] ?? 'pending');
        $stateMap = ['active' => 'connected', 'pending' => 'pending', 'error' => 'error', 'disabled' => 'disabled'];
        $state = $stateMap[$status] ?? 'pending';

        $h = $healthRows[$cid] ?? null;
        $registeredNums = array_filter([
            (int)($subscription['subscription_num'] ?? 0),
            (int)($subscription['deleted_subscription_num'] ?? 0),
        ]);
        $sync = apmSyncStatusFromHealthRows($h['rows'] ?? null, $registeredNums);
        if ($sync === null && !empty($subscription) && empty($subscription['enabled'])) {
            $sync = 'disabled';
        }
        if ($sync === null) {
            $sync = 'unknown';
        }

        $alertInfo = $alerts[$cid] ?? ['open' => 0, 'critical' => 0, 'actionable' => 0, 'last_seen_at' => null];
        $item = [
            'connection_id' => $cid,
            'provider' => $provider,
            'state' => $state,
            'connection_status' => $status,
            'sync_enabled' => !empty($conn['sync_enabled']),
            'subscription_enabled' => !empty($subscription['enabled']),
            'sync_status' => $sync,
            'last_sync_at' => $conn['last_sync_at'] ?? null,
            'last_success_at' => $conn['last_success_at'] ?? null,
            'last_error' => $conn['last_error'] ?? null,
            'last_event_received_at' => $lastEvents[$cid] ?? null,
            'last_case_write_at' => $lastCaseWrites[$cid] ?? null,
            'failed_events' => $failed[$cid] ?? 0,
            'resolved_failed_events' => (int)($failureResolution[$cid]['resolved_failed_events'] ?? 0),
            'unresolved_failed_events' => (int)($failureResolution[$cid]['unresolved_failed_events'] ?? 0),
            'unresolved_failed_entities' => (int)($failureResolution[$cid]['unresolved_failed_entities'] ?? 0),
            'cases_imported' => $imported[$cid] ?? 0,
            'open_alert_count' => $alertInfo['open'],
            'actionable_alert_count' => $alertInfo['actionable'],
            'critical_alert_count' => $alertInfo['critical'],
            'pending_reconciliations' => $reconcile[$cid] ?? 0,
            'notification_channel' => (string)($config['notifications']['channel'] ?? 'external'),
            'consecutive_failures' => (int)($h['consecutive_failures'] ?? 0),
        ];
        $out[$pid][$provider] = $item;
    }
    return $out;
}

/** Return a specific, admin-actionable assessment for one provider status. */
function apmIntegrationAssessment(array $status): array {
    $state = (string)($status['state'] ?? 'pending');
    $sync = (string)($status['sync_status'] ?? 'unknown');
    $provider = (string)($status['provider'] ?? '');
    $critical = (int)($status['critical_alert_count'] ?? 0);
    $unresolved = (int)($status['unresolved_failed_events'] ?? 0);
    $unresolvedEntities = (int)($status['unresolved_failed_entities'] ?? 0);
    $resolved = (int)($status['resolved_failed_events'] ?? 0);
    $pendingReconcile = (int)($status['pending_reconciliations'] ?? 0);
    // Only warning-or-above alerts are integration-health problems.
    // Info rows are diagnostics/review-queue workflow (field conflicts,
    // fresh reconciliation candidates) and never degrade the label.
    $openAlerts = array_key_exists('actionable_alert_count', $status)
        ? (int)$status['actionable_alert_count']
        : (int)($status['open_alert_count'] ?? 0);

    if ($critical > 0) return ['severity' => 'issue', 'reason' => $critical . ' critical integration alert(s) are open.', 'action' => 'Review the open alerts and resolve the underlying connection problem.'];
    if ($state === 'error') return ['severity' => 'issue', 'reason' => 'Connection verification is in an error state.', 'action' => 'Review the recorded error, correct configuration if needed, and run Test Connection.'];
    if ($state === 'disabled' && !$openAlerts && !$unresolved && !$pendingReconcile) return ['severity' => 'disabled', 'reason' => 'The integration is disabled.', 'action' => 'Re-enable and verify it only if the practice intends to use the integration.'];
    if (in_array($sync, ['stopped', 'disconnected'], true)) return ['severity' => 'issue', 'reason' => 'Remote synchronization is ' . $sync . '.', 'action' => 'Run Test Connection and re-establish the remote subscription; do not merely clear historical counters.'];

    if ($unresolved > 0) {
        $reason = $unresolved . ' failed event(s) in the last 30 days have not been superseded by a successful sync';
        if ($unresolvedEntities > 0) $reason .= ' across ' . $unresolvedEntities . ' entit' . ($unresolvedEntities === 1 ? 'y' : 'ies');
        $reason .= '.' . ($resolved > 0 ? ' ' . $resolved . ' other failed event(s) were later superseded and are historical evidence only.' : '');
        return ['severity' => 'warning', 'reason' => $reason, 'action' => 'Review or retry the unresolved failed events; if HTTP 400 failures recur, investigate the affected upstream records with the vendor.'];
    }
    if ($pendingReconcile > 0) return ['severity' => 'warning', 'reason' => $pendingReconcile . ' reconciliation item(s) are awaiting review.', 'action' => 'Review the pending reconciliations in the integration details.'];
    if ($openAlerts > 0) return ['severity' => 'warning', 'reason' => $openAlerts . ' integration alert(s) are open.', 'action' => 'Review the open alerts in the integration details.'];
    if ($state === 'pending') {
        if (($status['connection_status'] ?? 'pending') === 'pending'
            && in_array($sync, ['unknown', 'disabled'], true)
            && empty($status['last_success_at']) && empty($status['last_case_write_at'])
            && empty($status['cases_imported']) && empty($status['subscription_enabled'])
            && empty($status['resolved_failed_events']) && empty($status['consecutive_failures'])) {
            return ['severity' => 'setup_incomplete', 'reason' => 'Connection verification has not been completed.', 'action' => 'Finish setup and run Test Connection.'];
        }
        return ['severity' => 'warning', 'reason' => 'The connection requires verification.', 'action' => 'Review the connection and verify it again.'];
    }
    $syncIsConcerning = in_array($sync, ['degraded', 'unavailable'], true) || ($sync === 'unknown' && ($provider === 'open_dental' || !empty($status['subscription_enabled'])));
    if ($syncIsConcerning) return ['severity' => 'warning', 'reason' => 'Remote synchronization health is ' . $sync . '.', 'action' => 'Run the existing non-destructive health check/Test Connection and confirm recent event flow.'];
    return ['severity' => 'healthy', 'reason' => 'Connected and currently healthy.', 'action' => 'No administrative action required.'];
}

/** Roll up lightweight provider health into one directory-friendly status. */
function apmIntegrationRollup(?array $providerStatuses, bool $entitled): array {
    if (!$entitled) {
        return ['state' => 'not_available_on_plan', 'label' => 'Not on plan', 'configured' => is_array($providerStatuses) ? count($providerStatuses) : 0, 'connected' => 0, 'issues' => 0, 'warnings' => 0, 'provider_reasons' => []];
    }
    if (!$providerStatuses) {
        return ['state' => 'not_configured', 'label' => 'Not configured', 'configured' => 0, 'connected' => 0, 'issues' => 0, 'warnings' => 0, 'provider_reasons' => []];
    }
    $issues = 0; $warnings = 0; $connected = 0; $incomplete = false; $providerReasons = [];
    foreach ($providerStatuses as $provider => $status) {
        if (($status['state'] ?? '') === 'connected') $connected++;
        $assessment = apmIntegrationAssessment($status);
        $providerReasons[$provider] = $assessment;
        if ($assessment['severity'] === 'issue') $issues++;
        elseif ($assessment['severity'] === 'warning') $warnings++;
        elseif ($assessment['severity'] === 'setup_incomplete') $incomplete = true;
    }
    $state = 'healthy'; $label = 'Healthy';
    if ($issues) { $state = 'issue'; $label = $issues . ($issues === 1 ? ' issue' : ' issues'); }
    elseif ($warnings) { $state = 'degraded'; $label = 'Needs attention'; }
    elseif ($incomplete) { $state = 'setup_incomplete'; $label = 'Setup incomplete'; }
    elseif (!$connected) { $state = 'disabled'; $label = 'Disabled'; }
    return ['state' => $state, 'label' => $label, 'configured' => count($providerStatuses), 'connected' => $connected, 'issues' => $issues, 'warnings' => $warnings, 'provider_reasons' => $providerReasons];
}
