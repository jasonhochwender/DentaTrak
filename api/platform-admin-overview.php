<?php
/**
 * Platform Administration - consolidated overview metrics.
 *
 * Read-only aggregate business, adoption, storage, and integration-health
 * metrics. Owner-level subscriptions are deduplicated, cached storage rows
 * are never recomputed, and demo/test practices are excluded from business
 * adoption/conversion metrics unless include_demo=1 is explicit.
 */

require_once __DIR__ . '/session.php';
require_once __DIR__ . '/appConfig.php';
require_once __DIR__ . '/security-headers.php';
require_once __DIR__ . '/dev-tools-access.php';
require_once __DIR__ . '/admin-practice-scope.php';
require_once __DIR__ . '/admin-practice-metrics.php';

header('Content-Type: application/json');

if (empty($_SESSION['db_user_id'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'unauthenticated']);
    exit;
}

$userEmail = $_SESSION['user_email'] ?? '';
$isDev = ($appConfig['current_environment'] ?? '') === 'development';
if (!isSuperUser($appConfig, $userEmail) && !$isDev) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'forbidden']);
    exit;
}

$adminUserId = (int)$_SESSION['db_user_id'];
$includeHidden = paIncludeHiddenParam($_GET['include_hidden'] ?? '');
$includeDemo = !empty($_GET['include_demo']) && $_GET['include_demo'] !== '0';

function ovIds(array $rows): array {
    return array_values(array_map(fn($r) => (int)$r['id'], $rows));
}
function ovIn(array $ids): string {
    return $ids ? implode(',', array_map('intval', $ids)) : '-1';
}
function ovDateActive(?string $date): bool {
    if (!$date) return false;
    $ts = strtotime($date);
    return $ts !== false && $ts >= strtotime('-30 days');
}

try {
    [$scopeFrag, $scopeParams] = paPracticeScopeSql('p.id', $includeHidden, $adminUserId);
    $scopeCounts = paPracticeScopeCounts($pdo, $adminUserId);

    // One scoped practice/owner inventory. This is the base for all batched
    // aggregations and prevents per-practice queries.
    $stmt = $pdo->prepare("
        SELECT p.id, p.practice_name, p.legal_name, p.display_name, p.is_active, p.created_at,
               pu.user_id AS owner_user_id, u.email AS owner_email
        FROM practices p
        LEFT JOIN practice_users pu ON pu.practice_id = p.id AND pu.is_owner = 1
        LEFT JOIN users u ON u.id = pu.user_id
        WHERE 1 = 1" . $scopeFrag . "
        ORDER BY p.created_at DESC, p.id DESC
    ");
    $stmt->execute($scopeParams);
    $allPractices = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $allIds = ovIds($allPractices);

    $caseInventory = apmBatchCaseInventory($pdo, $allIds);
    $demoMap = apmDemoPracticeMap($pdo, $allIds, $caseInventory);
    $businessPractices = [];
    foreach ($allPractices as $idx => $row) {
        $pid = (int)$row['id'];
        $allPractices[$idx]['is_demo'] = !empty($demoMap[$pid]);
        if ($includeDemo || !$allPractices[$idx]['is_demo']) $businessPractices[] = $allPractices[$idx];
    }
    $bizIds = ovIds($businessPractices);
    $bizIdSet = array_fill_keys($bizIds, true);

    // Practice inventory metrics retain administrative status explicitly;
    // they are not conflated with observed customer activity.
    $metrics = [
        'practices_total' => count($allIds),
        'practices_active' => 0,
        'practices_inactive' => 0,
        'practices_demo' => 0,
        'practices_hidden_for_admin' => (int)$scopeCounts['hidden'],
    ];
    foreach ($allPractices as $row) {
        if (!empty($row['is_active'])) $metrics['practices_active']++;
        else $metrics['practices_inactive']++;
        if (!empty($row['is_demo'])) $metrics['practices_demo']++;
    }

    // Case inventory: active/delivered/archived share the same definitions
    // as directory and detail screens.
    $caseTotals = ['active' => 0, 'delivered' => 0, 'archived' => 0, 'total' => 0, 'created_30d' => 0];
    $activePracticeCount = 0;
    foreach ($caseInventory as $pid => $inv) {
        if (!isset($bizIdSet[$pid])) continue;
        $caseTotals['active'] += (int)($inv['active_cases'] ?? 0);
        $caseTotals['delivered'] += (int)($inv['delivered_cases'] ?? 0);
        $caseTotals['archived'] += (int)($inv['archived_cases'] ?? 0);
        $caseTotals['total'] += (int)($inv['total_cases'] ?? 0);
        $caseTotals['created_30d'] += (int)($inv['created_last_30_days'] ?? 0);
        if (ovDateActive($inv['last_activity_at'] ?? null)) $activePracticeCount++;
    }
    $metrics['cases'] = $caseTotals;
    $metrics['active_practices_30d'] = $activePracticeCount;

    // Account-wide user activity, deliberately labeled and never mixed with
    // practice-specific case activity.
    $metrics['active_users_30d'] = 0;
    if ($bizIds) {
        $uStmt = $pdo->prepare("
            SELECT COUNT(DISTINCT u.id)
            FROM users u
            JOIN practice_users pu ON pu.user_id = u.id
            WHERE pu.practice_id IN (" . ovIn($bizIds) . ")
              AND u.last_login_at IS NOT NULL
              AND u.last_login_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)
        ");
        $uStmt->execute();
        $metrics['active_users_30d'] = (int)$uStmt->fetchColumn();
    }

    // Owner-level subscription metrics. owners are deduplicated before any
    // counting so organization-shared subscriptions are never double counted.
    $ownerMap = [];
    foreach ($businessPractices as $row) {
        $oid = (int)($row['owner_user_id'] ?? 0);
        if ($oid) $ownerMap[$oid] = true;
    }
    $ownerIds = array_map('intval', array_keys($ownerMap));
    $subMetrics = [
        'paying_customers' => 0,
        'active_paid' => 0,
        'past_due' => 0,
        'trialing' => 0,
        'trial_expired' => 0,
        'trial_ending_14d' => 0,
        'total' => 0,
    ];
    if ($ownerIds && apmTableExists($pdo, 'subscriptions')) {
        $sStmt = $pdo->prepare("SELECT owner_user_id, status, trial_ends_at, stripe_subscription_id FROM subscriptions WHERE owner_user_id IN (" . ovIn($ownerIds) . ")");
        $sStmt->execute();
        $today = strtotime('today UTC');
        $in14 = strtotime('+14 days', $today);
        foreach ($sStmt->fetchAll(PDO::FETCH_ASSOC) as $sub) {
            $subMetrics['total']++;
            $status = (string)($sub['status'] ?? '');
            $hasStripeSub = !empty($sub['stripe_subscription_id']);
            $trialEnd = !empty($sub['trial_ends_at']) ? strtotime((string)$sub['trial_ends_at'] . ' UTC') : null;
            if ($status === 'active' && $hasStripeSub) $subMetrics['active_paid']++;
            if ($status === 'past_due') $subMetrics['past_due']++;
            if ($trialEnd && $trialEnd >= $today && ($status === 'trialing' || !$hasStripeSub)) {
                $subMetrics['trialing']++;
                if ($trialEnd <= $in14) $subMetrics['trial_ending_14d']++;
            } elseif ($trialEnd && $trialEnd < $today && !$hasStripeSub) {
                $subMetrics['trial_expired']++;
            }
        }
    }
    $subMetrics['paying_customers'] = $subMetrics['active_paid'] + $subMetrics['past_due'];
    $metrics['subscriptions'] = $subMetrics;

    // Recent registrations: newly created practices, excluding demo/test by default.
    $recent = [];
    foreach ($businessPractices as $row) {
        $created = strtotime((string)($row['created_at'] ?? ''));
        if ($created && $created >= strtotime('-30 days')) {
            $recent[] = [
                'id' => (int)$row['id'],
                'name' => $row['display_name'] ?: ($row['practice_name'] ?: ($row['legal_name'] ?: 'Unnamed')),
                'created_at' => $row['created_at'],
                'owner_email' => $row['owner_email'] ?? null,
                'owner_user_id' => (int)($row['owner_user_id'] ?? 0),
            ];
        }
    }
    usort($recent, fn($a, $b) => strcmp((string)$b['created_at'], (string)$a['created_at']));
    $metrics['recent_registrations_30d'] = count($recent);
    $metrics['recent_registrations'] = array_slice($recent, 0, 8);

    // Integration health rollup, using the lightweight batched projection.
    $integrationRows = apmBatchIntegrationHealth($pdo, $bizIds);
    $integrationIssues = 0;
    $integrationDegraded = 0;
    foreach ($bizIds as $pid) {
        $roll = apmIntegrationRollup($integrationRows[$pid] ?? null, true);
        if (($roll['state'] ?? '') === 'issue') $integrationIssues++;
        elseif (($roll['state'] ?? '') === 'degraded') $integrationDegraded++;
    }
    $metrics['integration_issues'] = $integrationIssues;
    $metrics['integration_degraded'] = $integrationDegraded;

    // Cached platform storage reporting includes all scoped practices because
    // demo/test files still consume real storage. Coverage is explicit.
    $storageRows = apmBatchStorageUsage($pdo, $allIds);
    $storage = ['total_bytes' => 0, 'practices' => count($allIds), 'measured' => 0, 'partial' => 0, 'calculated' => 0, 'error' => 0, 'uncalculated' => 0, 'refreshing' => 0];
    $topStorage = [];
    foreach ($allPractices as $row) {
        $pid = (int)$row['id'];
        $s = $storageRows[$pid] ?? apmStorageStatus(null);
        $st = $s['status'];
        if (isset($storage[$st])) $storage[$st]++;
        else $storage['uncalculated']++;
        // Coverage means a cached measurement exists, including a prior
        // successful result retained after a later refresh error.
        if (($s['calculated_at'] ?? null) !== null && $s['total_bytes'] !== null) {
            $storage['calculated']++;
        }
        if ($s['total_bytes'] !== null) {
            $storage['total_bytes'] += (int)$s['total_bytes'];
            // Rank non-zero cached rows even when a later refresh errored;
            // the UI marks those rows as stale rather than treating the error
            // as a current measurement. Uncalculated rows are never zero here.
            if ((int)$s['total_bytes'] > 0) {
                $topStorage[] = ['id' => $pid, 'name' => $row['display_name'] ?: ($row['practice_name'] ?: ($row['legal_name'] ?: 'Unnamed')), 'bytes' => (int)$s['total_bytes'], 'status' => $st];
            }
        }
    }
    usort($topStorage, fn($a, $b) => $b['bytes'] <=> $a['bytes']);
    $storage['top_practices'] = array_slice($topStorage, 0, 5);
    $metrics['storage'] = $storage;

    // Attention rows carry exact directory filter URLs.
    $attention = [];
    if ($subMetrics['trial_ending_14d']) $attention[] = ['kind' => 'trials_ending', 'count' => $subMetrics['trial_ending_14d'], 'label' => 'trials expire within 14 days', 'link' => 'admin-practices.php?subscription=trialing&trial_window=14'];
    if ($subMetrics['trial_expired']) $attention[] = ['kind' => 'trial_expired', 'count' => $subMetrics['trial_expired'], 'label' => 'expired trials without conversion', 'link' => 'admin-practices.php?subscription=trial_expired'];
    if ($integrationIssues) $attention[] = ['kind' => 'integration_issues', 'count' => $integrationIssues, 'label' => $integrationIssues === 1 ? 'practice has integration errors or stopped sync' : 'practices have integration errors or stopped sync', 'link' => 'admin-practices.php?integration=issue'];
    if ($integrationDegraded) $attention[] = ['kind' => 'integration_degraded', 'count' => $integrationDegraded, 'label' => $integrationDegraded === 1 ? 'practice needs integration attention' : 'practices need integration attention', 'link' => 'admin-practices.php?integration=degraded'];
    // Attention links use the same demo/test scope as business metrics; the
    // platform storage totals above intentionally remain all-scope because
    // demo files still consume real storage.
    $storageAttentionCount = 0;
    foreach ($businessPractices as $row) {
        $s = $storageRows[(int)$row['id']] ?? apmStorageStatus(null);
        if (($s['status'] ?? '') === 'error' || ($s['status'] ?? '') === 'partial') $storageAttentionCount++;
    }
    if ($storageAttentionCount > 0) $attention[] = ['kind' => 'storage_attention', 'count' => $storageAttentionCount, 'label' => $storageAttentionCount === 1 ? 'storage measurement is partial or failing' : 'storage measurements are partial or failing', 'link' => 'admin-practices.php?storage=attention'];
    $inactiveOperational = 0;
    foreach ($businessPractices as $row) {
        $pid = (int)$row['id'];
        if (empty($row['is_active'])) continue;
        $inv = $caseInventory[$pid] ?? [];
        if (!ovDateActive($inv['last_activity_at'] ?? null)) $inactiveOperational++;
    }
    if ($inactiveOperational > 0) $attention[] = ['kind' => 'inactive_activity', 'count' => $inactiveOperational, 'label' => $inactiveOperational === 1 ? 'practice has no practice-specific activity in 30 days' : 'practices have no practice-specific activity in 30 days', 'link' => 'admin-practices.php?activity=inactive30&active=1'];
    $metrics['attention'] = $attention;
    $metrics['alerts'] = $attention; // backward-compatible shape

    echo json_encode([
        'success' => true,
        'metrics' => $metrics,
        'scope' => [
            'include_hidden' => $includeHidden,
            'include_demo' => $includeDemo,
            'visible' => $includeHidden ? $scopeCounts['total'] : $scopeCounts['visible'],
            'hidden' => $scopeCounts['hidden'],
            'business_practices' => count($bizIds),
            'demo_excluded' => $includeDemo ? 0 : max(0, count($allIds) - count($bizIds)),
        ],
        'generated_at' => gmdate('Y-m-d\TH:i:s\Z'),
    ]);
} catch (Throwable $e) {
    error_log('[platform-admin-overview] ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'overview_failed']);
}
