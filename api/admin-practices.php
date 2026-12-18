<?php
/**
 * Admin Practices API
 * 
 * Provides admin functionality for managing practices:
 * - List all practices with HIPAA compliance status
 * - Activate/deactivate practices
 * - View PHI access logs
 * - Data retention management
 * 
 * SECURITY: Only accessible by system admins (users with is_system_admin = true)
 */

require_once __DIR__ . '/session.php';
require_once __DIR__ . '/appConfig.php';
require_once __DIR__ . '/csrf.php';
require_once __DIR__ . '/hipaa-compliance.php';
require_once __DIR__ . '/practice-security.php';
require_once __DIR__ . '/practice-display-settings.php';
require_once __DIR__ . '/schema-helpers.php';
require_once __DIR__ . '/countries.php';
require_once __DIR__ . '/workflow-stages.php';
require_once __DIR__ . '/lab-assignment-history.php';
require_once __DIR__ . '/subscription-owner.php';
require_once __DIR__ . '/plan-entitlements.php';
require_once __DIR__ . '/plan-overrides.php';
require_once __DIR__ . '/feature-flags.php';
require_once __DIR__ . '/billing-bypass.php';
require_once __DIR__ . '/subscription-access.php';
require_once __DIR__ . '/admin-subscription-helpers.php';
require_once __DIR__ . '/practice-storage-usage.php';
require_once __DIR__ . '/admin-practice-scope.php';
require_once __DIR__ . '/integrations/IntegrationManager.php';
require_once __DIR__ . '/integrations/IntegrationEvents.php';
require_once __DIR__ . '/integrations/register-adapters.php';
require_once __DIR__ . '/email-sender.php';
require_once __DIR__ . '/admin-emails.php';
require_once __DIR__ . '/admin-practice-metrics.php';
require_once __DIR__ . '/session-policy.php';

header('Content-Type: application/json');
ob_start();

// Suppress raw PHP error output for this API boundary. Errors are still logged;
// unexpected ones are converted below to a safe JSON 500 response.
ini_set('display_errors', '0');

// Catch any uncaught Throwable (Error or Exception) anywhere in this script and
// return a safe JSON 500 without exposing SQL, paths, or stack traces.
set_exception_handler(function (Throwable $e) {
    error_log('[admin-practices] Unexpected error: ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());

    while (ob_get_level() > 0) {
        ob_end_clean();
    }

    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: application/json');
    }

    echo json_encode(['success' => false, 'error' => t('api.admin.load_failed')]);
    exit;
});

// Last-resort guard for fatal PHP errors (E_ERROR, E_PARSE, E_COMPILE_ERROR, etc.).
register_shutdown_function(function () {
    $error = error_get_last();
    if (!$error) {
        return;
    }

    $fatalTypes = [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR];
    if (!in_array($error['type'], $fatalTypes, true)) {
        return;
    }

    error_log('[admin-practices] Fatal error: ' . $error['message'] . ' in ' . $error['file'] . ':' . $error['line']);

    while (ob_get_level() > 0) {
        ob_end_clean();
    }

    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: application/json');
    }

    echo json_encode(['success' => false, 'error' => t('api.admin.load_failed')]);
});

// Check if user is logged in
if (empty($_SESSION['db_user_id'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Not authenticated']);
    exit;
}

// Load dev tools access control
require_once __DIR__ . '/dev-tools-access.php';

// Authorization: admin tools require either super-user privileges or an
// explicit development environment. The 'development' environment is the
// MAMP local DB configuration (127.0.0.1:3308); it must be strictly local and
// isolated, never exposed to the network or used with production data. In
// production, UAT, and Cloud Run, only configured super users can access these
// endpoints. All state-changing actions below enforce CSRF.
$userEmail = $_SESSION['user_email'] ?? '';
$isDev = ($appConfig['current_environment'] ?? '') === 'development';
$canAccess = isSuperUser($appConfig, $userEmail) || $isDev;

if (!$canAccess) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Access denied. Super user privileges required.']);
    exit;
}

$method = $_SERVER['REQUEST_METHOD'];
$action = $_GET['action'] ?? '';

try {
    switch ($method) {
        case 'GET':
            handleGetRequest($action);
            break;
        case 'POST':
            handlePostRequest($action);
            break;
        default:
            http_response_code(405);
            echo json_encode(['success' => false, 'message' => 'Method not allowed']);
    }
} catch (Throwable $e) {
    // Unexpected server error: log full context, then return a safe JSON 500
    // without exposing SQL, paths, or stack traces to the client.
    error_log('[admin-practices] Unexpected error: ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());

    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: application/json');
    }

    // Discard any partial output (warnings, stack traces) that may have leaked.
    while (ob_get_level() > 0) {
        ob_end_clean();
    }

    echo json_encode(['success' => false, 'error' => t('api.admin.load_failed')]);
    exit;
}

// Normal flow: flush the buffered JSON output.
while (ob_get_level() > 0) {
    ob_end_flush();
}

/**
 * Build adoption/usage metrics for a single practice.
 */
function getAdoptionForPractice(PDO $pdo, int $practiceId, ?array $users = null): array {
    if ($users === null) {
        $users = getPracticeUsers($practiceId);
    }

    $totalUsers = count($users);
    $withLogin = 0;
    $withoutLogin = 0;
    $unknownLegacy = 0;
    $mostRecentLogin = null;

    foreach ($users as $user) {
        if (!empty($user['last_login'])) {
            $withLogin++;
            if ($mostRecentLogin === null || $user['last_login'] > $mostRecentLogin) {
                $mostRecentLogin = $user['last_login'];
            }
        } else {
            $withoutLogin++;
        }
    }

    // Active cases: archived=0 and not the practice's terminal (last) column
    $terminalStatus = getLastActiveWorkflowColumnId($practiceId);
    $activeStmt = $pdo->prepare("
        SELECT COUNT(*)
        FROM cases_cache
        WHERE practice_id = :practice_id AND archived = 0 AND status != :terminal
    ");
    $activeStmt->execute(['practice_id' => $practiceId, 'terminal' => $terminalStatus]);
    $activeCases = (int)$activeStmt->fetchColumn();

    // Cases created in last 30 rolling days
    $createdStmt = $pdo->prepare("
        SELECT COUNT(*)
        FROM cases_cache
        WHERE practice_id = :practice_id
          AND DATE(STR_TO_DATE(LEFT(creation_date, 10), '%Y-%m-%d')) >= DATE_SUB(CURDATE(), INTERVAL 30 DAY)
    ");
    $createdStmt->execute(['practice_id' => $practiceId]);
    $createdLast30 = (int)$createdStmt->fetchColumn();

    // Terminal-column cases in last 30 rolling days
    $terminalStmt = $pdo->prepare("
        SELECT COUNT(DISTINCT c.case_id)
        FROM cases_cache c
        LEFT JOIN (
            SELECT case_id, MAX(created_at) as delivered_at
            FROM case_activity_log
            WHERE event_type = 'status_changed' AND new_status = :terminal_inner
            GROUP BY case_id
        ) l ON l.case_id = c.case_id
        WHERE c.practice_id = :practice_id
          AND c.status = :terminal_outer
          AND COALESCE(c.status_changed_at, l.delivered_at) >= DATE_SUB(NOW(), INTERVAL 30 DAY)
    ");
    $terminalStmt->execute(['practice_id' => $practiceId, 'terminal_inner' => $terminalStatus, 'terminal_outer' => $terminalStatus]);
    $deliveredLast30 = (int)$terminalStmt->fetchColumn();

    // Demo data count
    $demoStmt = $pdo->prepare("
        SELECT COUNT(*) FROM cases_cache
        WHERE practice_id = :practice_id
          AND (demo_generation_run_id IS NOT NULL OR LEFT(case_id, 5) = 'demo_')
    ");
    $demoStmt->execute(['practice_id' => $practiceId]);
    $demoCaseCount = (int)$demoStmt->fetchColumn();

    // Last case activity: authoritative case-use signals only (case creation + case_activity_log)
    $lastCaseActivity = null;

    $caseActivityStmt = $pdo->prepare("
        SELECT MAX(created_at) as last_activity
        FROM case_activity_log
        WHERE case_id IN (SELECT case_id FROM cases_cache WHERE practice_id = :practice_id)
    ");
    $caseActivityStmt->execute(['practice_id' => $practiceId]);
    $caseActivityRow = $caseActivityStmt->fetch(PDO::FETCH_ASSOC);
    if (!empty($caseActivityRow['last_activity'])) {
        $lastCaseActivity = $caseActivityRow['last_activity'];
    }

    $caseCreateStmt = $pdo->prepare("
        SELECT MAX(STR_TO_DATE(LEFT(creation_date, 10), '%Y-%m-%d')) as last_created
        FROM cases_cache
        WHERE practice_id = :practice_id
    ");
    $caseCreateStmt->execute(['practice_id' => $practiceId]);
    $createRow = $caseCreateStmt->fetch(PDO::FETCH_ASSOC);
    if (!empty($createRow['last_created'])) {
        $createDate = $createRow['last_created'];
        if ($lastCaseActivity === null || $createDate > $lastCaseActivity) {
            $lastCaseActivity = $createDate;
        }
    }

    // Descriptive case-activity summary based only on actual case work
    $summary = 'No recorded case activity';
    if ($lastCaseActivity !== null) {
        try {
            $caseActivityDate = new DateTimeImmutable($lastCaseActivity, new DateTimeZone('UTC'));
            $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
            $days = (int)$now->diff($caseActivityDate)->format('%r%a');
            if ($days <= 30) {
                $summary = 'Recent case activity';
            } else {
                $summary = 'Historical case activity';
            }
        } catch (Throwable $e) {
            $summary = 'Historical case activity';
        }
    }

    // Last activity: most recent customer activity only
    // Sources: user login, case creation, case activity log (unchanged)
    $lastActivity = null;

    $loginStmt = $pdo->prepare("
        SELECT MAX(u.last_login_at) as last_login_at
        FROM users u
        JOIN practice_users pu ON u.id = pu.user_id
        WHERE pu.practice_id = :practice_id
    ");
    $loginStmt->execute(['practice_id' => $practiceId]);
    $loginRow = $loginStmt->fetch(PDO::FETCH_ASSOC);
    if (!empty($loginRow['last_login_at'])) {
        $lastActivity = $loginRow['last_login_at'];
    }

    if (!empty($caseActivityRow['last_activity'])) {
        if ($lastActivity === null || $caseActivityRow['last_activity'] > $lastActivity) {
            $lastActivity = $caseActivityRow['last_activity'];
        }
    }

    if (!empty($createRow['last_created'])) {
        $createDate = $createRow['last_created'];
        if ($lastActivity === null || $createDate > $lastActivity) {
            $lastActivity = $createDate;
        }
    }

    return [
        'total_users' => $totalUsers,
        'users_with_login' => $withLogin,
        'users_without_login' => $withoutLogin,
        'most_recent_login' => $mostRecentLogin,
        'active_cases' => $activeCases,
        'created_last_30_days' => $createdLast30,
        'delivered_last_30_days' => $deliveredLast30,
        'terminal_status' => $terminalStatus,
        'terminal_label' => resolveWorkflowStageLabelForPractice($terminalStatus, $practiceId),
        'demo_case_count' => $demoCaseCount,
        'last_case_activity' => $lastCaseActivity,
        'last_activity' => $lastActivity,
        'summary' => $summary,
    ];
}

/**
 * Build lightweight list-level adoption metrics for multiple practices.
 */
function getListAdoptionMetrics(PDO $pdo, array $practiceIds): array {
    if (empty($practiceIds)) {
        return [];
    }

    $placeholders = implode(',', array_fill(0, count($practiceIds), '?'));

    $metrics = [];
    foreach ($practiceIds as $id) {
        $metrics[(int)$id] = [
            'total_cases' => 0,
            'last_activity' => null,
            'last_login' => null,
        ];
    }

    // Total cases per practice (same definition as the right-detail compliance panel:
    // active, completed, delivered, and archived — all rows in cases_cache).
    $totalStmt = $pdo->prepare("
        SELECT practice_id, COUNT(*) as cnt
        FROM cases_cache
        WHERE practice_id IN ($placeholders)
        GROUP BY practice_id
    ");
    $totalStmt->execute($practiceIds);
    foreach ($totalStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $metrics[(int)$row['practice_id']]['total_cases'] = (int)$row['cnt'];
    }

    // Last activity per practice
    $lastLoginStmt = $pdo->prepare("
        SELECT pu.practice_id, MAX(u.last_login_at) as last_login
        FROM practice_users pu
        JOIN users u ON u.id = pu.user_id
        WHERE pu.practice_id IN ($placeholders)
        GROUP BY pu.practice_id
    ");
    $lastLoginStmt->execute($practiceIds);
    $loginMap = [];
    foreach ($lastLoginStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $loginMap[(int)$row['practice_id']] = $row['last_login'];
    }

    $lastActivityStmt = $pdo->prepare("
        SELECT c.practice_id, MAX(l.created_at) as last_activity
        FROM cases_cache c
        LEFT JOIN case_activity_log l ON l.case_id = c.case_id
        WHERE c.practice_id IN ($placeholders)
        GROUP BY c.practice_id
    ");
    $lastActivityStmt->execute($practiceIds);
    $activityMap = [];
    foreach ($lastActivityStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        if (!empty($row['last_activity'])) {
            $activityMap[(int)$row['practice_id']] = $row['last_activity'];
        }
    }

    foreach ($practiceIds as $id) {
        $lastLogin = $loginMap[$id] ?? null;
        $lastCaseActivity = $activityMap[$id] ?? null;
        $last = null;
        if (!empty($lastLogin)) {
            $last = $lastLogin;
        }
        if (!empty($lastCaseActivity) && ($last === null || $lastCaseActivity > $last)) {
            $last = $lastCaseActivity;
        }
        $metrics[$id]['last_activity'] = $last;
        // Most recent login among the practice's current members. This is
        // an account-level timestamp, not proof of access to this practice.
        $metrics[$id]['last_login'] = $lastLogin;
    }

    return $metrics;
}

/**
 * Compact per-practice PMS integration status for the DevTools list/detail
 * payload. Answers, without DB inspection: is Open Dental included on this
 * plan, has it been configured, is it healthy, are automatic updates active,
 * when was the last event/last case write, and how many cases were imported.
 *
 * Entitlement uses the single authoritative hasControlAccess() check; the
 * connection projection reuses IntegrationManager::toPublicConnection() -
 * the exact object the customer Integrations UI consumes - so no status
 * logic is duplicated and no credentials/tokens/config internals are ever
 * exposed.
 *
 * @param PDO|null $pdo
 * @param int      $practiceId
 * @param array    $connectionRows  Raw integration_connections rows for this
 *                                  practice (batch-loaded by the caller).
 */
function adminControlEntitlementFromSubscription(array $subscription): bool {
    $billingEnabledRaw = getenv('BILLING_ENABLED');
    if ($billingEnabledRaw === false) {
        $billingEnabledRaw = $_ENV['BILLING_ENABLED'] ?? '';
    }
    if (!filter_var($billingEnabledRaw, FILTER_VALIDATE_BOOLEAN)) {
        return true;
    }

    $ownerEmail = (string)($subscription['owner_email'] ?? '');
    if ($ownerEmail !== '' && function_exists('isBillingBypassEmail') && isBillingBypassEmail($ownerEmail)) {
        return true;
    }

    $status = (string)($subscription['status'] ?? 'none');
    if (!in_array($status, ['trialing', 'active', 'past_due'], true)) {
        return false;
    }
    if ($status === 'trialing' && empty($subscription['plan_override'])) {
        return true;
    }
    return planMeetsTier($subscription['effective_plan'] ?? $subscription['plan'] ?? null, 'control');
}

function buildAdminIntegrationStatus($pdo, int $practiceId, array $connectionRows, ?bool $entitledOverride = null, ?array $forcedConnectionRow = null): array {
    $entitled = $entitledOverride === true;
    if ($entitledOverride === null && $pdo instanceof PDO) {
        try {
            // Practice-level entitlement: the billing-bypass check applies to
            // the subscription OWNER's email (an owner's bypass arrangement
            // entitles the practice; there is no acting user here).
            $ownerEmail = '';
            $ownerUserId = getSubscriptionOwnerUserId($pdo, $practiceId);
            if ($ownerUserId !== null) {
                $emailStmt = $pdo->prepare("SELECT email FROM users WHERE id = :id");
                $emailStmt->execute([':id' => $ownerUserId]);
                $ownerEmail = (string)($emailStmt->fetchColumn() ?: '');
            }
            $entitled = hasControlAccess($pdo, $practiceId, $ownerEmail);
        } catch (Throwable $e) {
            $entitled = false;
        }
    }

    // Prefer the Open Dental row; fall back to the first provider row so a
    // future provider still surfaces something in DevTools. Detail payloads
    // may force a specific provider row while reusing the same safe projection.
    $connectionRow = $forcedConnectionRow;
    if ($connectionRow === null) {
        foreach ($connectionRows as $row) {
            if (($row['provider'] ?? '') === 'open_dental') {
                $connectionRow = $row;
                break;
            }
        }
    }
    if ($connectionRow === null && !empty($connectionRows)) {
        $connectionRow = $connectionRows[0];
    }

    $public = null;
    if ($connectionRow !== null && $pdo instanceof PDO) {
        try {
            $public = IntegrationManager::toPublicConnection($pdo, $connectionRow);
        } catch (Throwable $e) {
            $public = null;
        }
    }

    $subscription = is_array($public['subscription'] ?? null) ? $public['subscription'] : [];
    $failureResolution = [];
    if ($connectionRow !== null && $pdo instanceof PDO) {
        $fr = apmBatchIntegrationFailureResolution($pdo, [(int)$connectionRow['id']]);
        $failureResolution = $fr[(int)$connectionRow['id']] ?? [];
    }
    $autoUpdates = $entitled
        && $public !== null
        && ($public['status'] ?? '') === 'active'
        && !empty($public['sync_enabled'])
        && ($subscription['status'] ?? '') === 'active';

    // Admin-facing state enum:
    //   not_available_on_plan - practice's plan does not include the feature
    //   not_configured        - entitled, but no connection exists yet
    //   pending               - connection saved, verification pending
    //   connected             - connection active
    //   error                 - connection in error state
    //   disabled              - connection disabled (manual or suspension)
    if (!$entitled) {
        $state = 'not_available_on_plan';
    } elseif ($public === null) {
        $state = 'not_configured';
    } else {
        $stateMap = [
            'active'   => 'connected',
            'pending'  => 'pending',
            'error'    => 'error',
            'disabled' => 'disabled',
        ];
        $state = $stateMap[$public['status'] ?? ''] ?? 'pending';
    }

    $assessment = apmIntegrationAssessment([
        'provider' => $public['provider'] ?? ($connectionRow['provider'] ?? ''),
        'state' => $state,
        'sync_status' => $subscription['health_status'] ?? 'unknown',
        'subscription_enabled' => !empty($subscription['enabled']) || (($subscription['status'] ?? '') === 'active'),
        'critical_alert_count' => 0,
        'open_alert_count' => is_array($public['subscription']['health']['open_alerts'] ?? null) ? count($public['subscription']['health']['open_alerts']) : 0,
        'pending_reconciliations' => is_array($public['subscription']['health']['pending_reconciliations'] ?? null) ? count($public['subscription']['health']['pending_reconciliations']) : 0,
        'unresolved_failed_events' => (int)($failureResolution['unresolved_failed_events'] ?? 0),
        'unresolved_failed_entities' => (int)($failureResolution['unresolved_failed_entities'] ?? 0),
        'resolved_failed_events' => (int)($failureResolution['resolved_failed_events'] ?? 0),
    ]);

    return [
        'entitled'                => $entitled,
        'state'                   => $state,
        'provider'                => $public['provider'] ?? ($connectionRow['provider'] ?? null),
        'auto_updates_active'     => $autoUpdates,
        // Remote-verified sync health (healthy|degraded|stopped|
        // unavailable|disconnected|disabled|unknown) - distinct from
        // auto_updates_active, which only reflects local flags.
        'sync_status'             => $subscription['health_status'] ?? 'unknown',
        'open_alerts'             => is_array($public['subscription']['health']['open_alerts'] ?? null)
            ? $public['subscription']['health']['open_alerts'] : [],
        'pending_reconciliations' => is_array($public['subscription']['health']['pending_reconciliations'] ?? null)
            ? count($public['subscription']['health']['pending_reconciliations']) : 0,
        'failed_events'           => (int)($subscription['failed_events'] ?? 0),
        'resolved_failed_events'  => (int)($failureResolution['resolved_failed_events'] ?? 0),
        'unresolved_failed_events'=> (int)($failureResolution['unresolved_failed_events'] ?? 0),
        'unresolved_failed_entities'=> (int)($failureResolution['unresolved_failed_entities'] ?? 0),
        'health_reason'           => $assessment['reason'],
        'recommended_action'      => $assessment['action'],
        'assessment_severity'     => $assessment['severity'],
        'last_event_received_at'  => $subscription['last_event_received_at'] ?? null,
        'last_case_write_at'      => $public['last_case_write_at'] ?? null,
        'cases_imported'          => (int)($subscription['cases_imported'] ?? 0),
        // Ops-notification channel + deletion-reconcile sweep state for
        // the designated connection (counts/timestamps only).
        'notification_channel'    => $subscription['notification_channel'] ?? 'external',
        'delete_reconciliation'   => $subscription['delete_reconciliation'] ?? null,
        'recovery'                => !empty($public['id'])
            ? buildAdminIntegrationRecoveryDetail($pdo, (int)$public['id'], $practiceId)
            : null,
        'connection'              => $public,
    ];
}

/**
 * Build safe status projections for every configured provider. The legacy
 * singular `integration` payload remains the preferred Open Dental/first
 * connection; this keyed map exposes scanner providers without credentials.
 */
function buildAdminIntegrationStatuses($pdo, int $practiceId, array $connectionRows, bool $entitled): array {
    $out = [];
    foreach ($connectionRows as $row) {
        $provider = (string)($row['provider'] ?? '');
        if ($provider === '') continue;
        $out[$provider] = buildAdminIntegrationStatus($pdo, $practiceId, $connectionRows, $entitled, $row);
    }
    if (!$out) {
        $out['_default'] = buildAdminIntegrationStatus($pdo, $practiceId, [], $entitled);
    }
    return $out;
}

/**
 * PHI-free recovery/control projection for the super-admin integration tab.
 * Everything is tenant-scoped by connection id and deliberately carries
 * counts, opaque case/event ids, timestamps and action metadata only.
 */
function buildAdminIntegrationRecoveryDetail($pdo, int $connectionId, int $practiceId): array {
    $out = [
        'failed_events' => ['total' => 0, 'transient' => 0, 'permanent' => 0, 'auto_recovery_exhausted' => 0, 'oldest_at' => null],
        'queue' => ['pending' => 0, 'processing' => 0, 'oldest_pending_at' => null],
        'automatic_recovery' => ['attempts_7d' => 0, 'requeued_7d' => 0],
        'field_conflicts' => ['open' => 0, 'resolved' => 0, 'recent' => []],
        'recovery_history' => [],
        'initial_discovery_review' => null,
        'recommended_actions' => [],
    ];
    try {
        if (apmTableExists($pdo, 'integration_external_events')) {
            $stmt = $pdo->prepare("
                SELECT COUNT(*) AS total,
                       SUM(CASE WHEN failure_category IN ('network','timeout','server_error','rate_limited','econnector_offline') THEN 1 ELSE 0 END) transient_failures,
                       SUM(CASE WHEN failure_category IS NULL OR failure_category NOT IN ('network','timeout','server_error','rate_limited','econnector_offline') THEN 1 ELSE 0 END) permanent_failures,
                       SUM(CASE WHEN auto_recovery_count >= 2 THEN 1 ELSE 0 END) exhausted,
                       MIN(processed_at) AS oldest_at
                FROM integration_external_events
                WHERE connection_id = :c AND status = 'failed'
                  AND processed_at >= (NOW() - INTERVAL 30 DAY)
            ");
            $stmt->execute([':c' => $connectionId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
            $out['failed_events'] = [
                'total' => (int)($row['total'] ?? 0),
                'transient' => (int)($row['transient_failures'] ?? 0),
                'permanent' => (int)($row['permanent_failures'] ?? 0),
                'auto_recovery_exhausted' => (int)($row['exhausted'] ?? 0),
                'oldest_at' => $row['oldest_at'] ?? null,
            ];
            $stmt = $pdo->prepare("
                SELECT SUM(CASE WHEN status = 'received' THEN 1 ELSE 0 END) pending,
                       SUM(CASE WHEN status = 'processing' THEN 1 ELSE 0 END) processing,
                       MIN(received_at) AS oldest_pending_at
                FROM integration_external_events
                WHERE connection_id = :c AND status IN ('received','processing')
            ");
            $stmt->execute([':c' => $connectionId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
            $out['queue'] = [
                'pending' => (int)($row['pending'] ?? 0),
                'processing' => (int)($row['processing'] ?? 0),
                'oldest_pending_at' => $row['oldest_pending_at'] ?? null,
            ];
        }
        if (apmTableExists($pdo, 'integration_recovery_actions')) {
            $stmt = $pdo->prepare("
                SELECT COUNT(*) FROM integration_recovery_actions
                WHERE connection_id = :c AND action_type = 'automatic_event_recovery'
                  AND created_at >= (NOW() - INTERVAL 7 DAY)
            ");
            $stmt->execute([':c' => $connectionId]);
            $attempts = (int)$stmt->fetchColumn();
            $out['automatic_recovery'] = ['attempts_7d' => $attempts, 'requeued_7d' => $attempts];
            $stmt = $pdo->prepare("
                SELECT id, action_type, target_type, target_id, status, actor_type,
                       actor_user_id, detail_json, created_at
                FROM integration_recovery_actions
                WHERE connection_id = :c
                ORDER BY id DESC LIMIT 20
            ");
            $stmt->execute([':c' => $connectionId]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
                $detail = json_decode((string)($row['detail_json'] ?? ''), true);
                $out['recovery_history'][] = [
                    'id' => (int)$row['id'],
                    'action_type' => $row['action_type'],
                    'target_type' => $row['target_type'],
                    'target_id' => $row['target_id'],
                    'status' => $row['status'],
                    'actor_type' => $row['actor_type'],
                    'actor_user_id' => $row['actor_user_id'] !== null ? (int)$row['actor_user_id'] : null,
                    'count' => is_array($detail) && isset($detail['count']) ? (int)$detail['count'] : null,
                    'created_at' => $row['created_at'],
                ];
            }
        }
        if (apmTableExists($pdo, 'integration_field_conflicts')) {
            $stmt = $pdo->prepare("
                SELECT status, COUNT(*) AS n FROM integration_field_conflicts
                WHERE connection_id = :c GROUP BY status
            ");
            $stmt->execute([':c' => $connectionId]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
                if (($row['status'] ?? '') === 'open') $out['field_conflicts']['open'] = (int)$row['n'];
                if (($row['status'] ?? '') === 'resolved') $out['field_conflicts']['resolved'] = (int)$row['n'];
            }
            $stmt = $pdo->prepare("
                SELECT id, case_id, external_id, field_name, status, occurrence_count,
                       first_seen_at, last_seen_at, resolved_at, resolution
                FROM integration_field_conflicts
                WHERE connection_id = :c
                ORDER BY status = 'open' DESC, last_seen_at DESC LIMIT 20
            ");
            $stmt->execute([':c' => $connectionId]);
            $out['field_conflicts']['recent'] = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        }

        // A deliberately suspended initial discovery scan is an actionable
        // pending review, not a silent indefinite pause. Review metadata is
        // count/id-only and the automatic checkpoint itself is not altered.
        try {
            $connRow = IntegrationManager::findConnection($pdo, $connectionId) ?: [];
            $cfg = json_decode((string)($connRow['config_json'] ?? ''), true);
            $disc = is_array($cfg['case_discovery'] ?? null) ? $cfg['case_discovery'] : [];
            $review = is_array($cfg['initial_discovery_review'] ?? null) ? $cfg['initial_discovery_review'] : [];
            $retryAt = strtotime((string)($disc['next_retry_at'] ?? '')) ?: 0;
            $suspended = !empty($disc['scan_in_progress']) && empty($disc['initial_complete']) && $retryAt >= strtotime('2099-01-01 00:00:00');
            if ($suspended || $review) {
                $out['initial_discovery_review'] = [
                    'suspended' => $suspended,
                    'status' => $review['status'] ?? ($suspended ? 'review_required' : null),
                    'scan_offset' => (int)($disc['scan_offset'] ?? 0),
                    'scan_rows' => (int)($disc['scan_rows'] ?? 0),
                    'scan_pages' => (int)($disc['scan_pages'] ?? 0),
                    'preview_rows' => (int)($review['scanned_rows'] ?? 0),
                    'preview_pages' => (int)($review['scanned_pages'] ?? 0),
                    'candidate_count' => (int)($review['candidate_count'] ?? 0),
                    'candidate_external_ids' => is_array($review['candidate_external_ids'] ?? null) ? array_values($review['candidate_external_ids']) : [],
                    'complete' => !empty($review['complete']),
                    'updated_at' => $review['updated_at'] ?? null,
                ];
            }
            if ($suspended || in_array((string)($review['status'] ?? ''), ['in_progress', 'pending_review'], true)) {
                $out['recommended_actions'][] = 'review_initial_discovery';
            }
        } catch (Throwable $e) {
            // Discovery review metadata must never break the admin projection.
        }

        if ($out['failed_events']['total'] > 0) {
            $out['recommended_actions'][] = 'retry_failed_events';
        }
        if ($out['queue']['pending'] > 0 || $out['queue']['processing'] > 0) {
            $out['recommended_actions'][] = 'verify_event_worker';
        }
        if ($out['field_conflicts']['open'] > 0) {
            $out['recommended_actions'][] = 'review_field_conflicts';
        }
        $out['recommended_actions'][] = 'schedule_reconciliation';
    } catch (Throwable $e) {
        error_log('[admin-practices] integration recovery detail failed: ' . substr($e->getMessage(), 0, 160));
    }
    return $out;
}

/** Platform-directory integration health rollup; aggregate metadata only. */
function adminIntegrationHealthSummary(array $statuses, bool $entitled): array {
    $configured = 0;
    $connected = 0;
    $issues = 0;
    $warnings = 0;
    $providers = [];

    foreach ($statuses as $provider => $status) {
        if ($provider === '_default') continue;
        $configured++;
        $state = (string)($status['state'] ?? 'pending');
        $sync = (string)($status['sync_status'] ?? 'unknown');
        $failed = (int)($status['failed_events'] ?? 0);
        $pendingReconcile = (int)($status['pending_reconciliations'] ?? 0);
        $criticalAlerts = 0;
        foreach (($status['open_alerts'] ?? []) as $alert) {
            $severity = strtolower((string)($alert['severity'] ?? $alert['level'] ?? ''));
            if ($severity === 'critical' || $severity === 'error') $criticalAlerts++;
        }

        $providerHealth = 'healthy';
        if ($state === 'connected') $connected++;
        if ($state === 'error' || $state === 'disabled' || in_array($sync, ['stopped', 'disconnected'], true) || $criticalAlerts > 0) {
            $providerHealth = 'issue';
            $issues++;
        } elseif ($state === 'pending' || in_array($sync, ['degraded', 'unavailable', 'unknown'], true) || $failed > 0 || $pendingReconcile > 0) {
            $providerHealth = 'degraded';
            $warnings++;
        }
        $providers[$provider] = $providerHealth;
    }

    if (!$configured) {
        return [
            'state' => $entitled ? 'not_configured' : 'not_available_on_plan',
            'label' => $entitled ? 'Not configured' : 'Not on plan',
            'configured' => 0,
            'connected' => 0,
            'issues' => 0,
            'warnings' => 0,
            'providers' => [],
        ];
    }

    $state = 'healthy';
    $label = 'Healthy';
    if ($issues > 0) {
        $state = 'issue';
        $label = $issues === 1 ? '1 issue' : $issues . ' issues';
    } elseif ($warnings > 0) {
        $state = 'degraded';
        $label = 'Degraded';
    } elseif ($connected === 0) {
        $state = 'attention';
        $label = 'Attention';
    }

    return [
        'state' => $state,
        'label' => $label,
        'configured' => $configured,
        'connected' => $connected,
        'issues' => $issues,
        'warnings' => $warnings,
        'providers' => $providers,
    ];
}

function handleGetRequest($action) {
    global $pdo;
    switch ($action) {
        case 'list':
            // List all practices with compliance status and subscription context
            ensureAdminHiddenPracticesSchema();
            $practices = getAllPracticesWithComplianceStatus();
            $hiddenIds = getAdminHiddenPracticeIds($_SESSION['db_user_id'] ?? 0);

            // Batch-load owner + subscription for all practices in one query
            $practiceIds = array_filter(array_column($practices, 'id'), 'is_numeric');
            $ownerMap = [];
            $ownerUserIds = [];
            if (!empty($practiceIds) && $pdo) {
                $placeholders = implode(',', array_fill(0, count($practiceIds), '?'));
                $stmt = $pdo->prepare("
                    SELECT
                        pu.practice_id,
                        u.id AS owner_user_id,
                        u.email AS owner_email,
                        u.first_name AS owner_first_name,
                        u.last_name AS owner_last_name,
                        s.id,
                        s.stripe_customer_id,
                        s.stripe_subscription_id,
                        s.stripe_price_id,
                        s.plan,
                        s.billing_interval,
                        s.status,
                        s.trial_ends_at,
                        s.current_period_ends_at,
                        s.cancel_at_period_end,
                        s.subscription_updated_at,
                        s.stripe_event_created,
                        s.created_at,
                        p.trial_ends_at AS practice_trial_ends_at,
                        p.subscription_status AS practice_subscription_status,
                        p.subscription_plan AS practice_plan,
                        p.billing_interval AS practice_billing_interval,
                        p.current_period_ends_at AS practice_current_period_ends_at,
                        p.stripe_customer_id AS practice_stripe_customer_id,
                        p.stripe_subscription_id AS practice_stripe_subscription_id,
                        p.cancel_at_period_end AS practice_cancel_at_period_end,
                        p.subscription_updated_at AS practice_subscription_updated_at
                    FROM practice_users pu
                    JOIN users u ON u.id = pu.user_id
                    JOIN practices p ON p.id = pu.practice_id
                    LEFT JOIN subscriptions s ON s.owner_user_id = u.id
                    WHERE pu.practice_id IN ($placeholders)
                      AND pu.is_owner = 1
                ");
                $stmt->execute(array_values($practiceIds));
                $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
                foreach ($rows as $row) {
                    $ownerMap[(int)$row['practice_id']] = $row;
                    $ownerUserIds[] = (int)$row['owner_user_id'];
                }
                $ownerUserIds = array_unique($ownerUserIds);

                // Batch-load administrative plan overrides for all owners in
                // one query. Overrides (admin_plan_overrides) change the
                // EFFECTIVE plan the organization is entitled to; they never
                // touch subscriptions/Stripe - see api/plan-overrides.php.
                $planOverrideMap = [];
                if (!empty($ownerUserIds)) {
                    ensurePlanOverridesSchema($pdo);
                    try {
                        $poPlaceholders = implode(',', array_fill(0, count($ownerUserIds), '?'));
                        $poStmt = $pdo->prepare("
                            SELECT owner_user_id, plan
                            FROM admin_plan_overrides
                            WHERE owner_user_id IN ($poPlaceholders)
                        ");
                        $poStmt->execute(array_values($ownerUserIds));
                        foreach ($poStmt->fetchAll(PDO::FETCH_ASSOC) as $poRow) {
                            $plan = (string)$poRow['plan'];
                            $planOverrideMap[(int)$poRow['owner_user_id']] = isKnownPlan($plan) ? $plan : null;
                        }
                    } catch (PDOException $e) {
                        error_log('[admin-practices] Error loading plan overrides: ' . $e->getMessage());
                        $planOverrideMap = [];
                    }
                }

                // Batch-load owned-practice counts for all owners in one query
                $ownedCounts = [];
                if (!empty($ownerUserIds)) {
                    $opPlaceholders = implode(',', array_fill(0, count($ownerUserIds), '?'));
                    $countStmt = $pdo->prepare("
                        SELECT user_id, COUNT(*) as cnt
                        FROM practice_users
                        WHERE user_id IN ($opPlaceholders) AND is_owner = 1
                        GROUP BY user_id
                    ");
                    $countStmt->execute(array_values($ownerUserIds));
                    $ownedCounts = $countStmt->fetchAll(PDO::FETCH_KEY_PAIR);
                }
            }

            // Batch-load lightweight adoption metrics for all practices
            $adoptionMetrics = getListAdoptionMetrics($pdo, array_map('intval', $practiceIds));

            // FABG pilot flags (guarded - practices.fabg_pilot may not exist
            // on a pre-migration schema; absence degrades to all-false).
            $fabgPracticeIds = [];
            if (!empty($practiceIds) && $pdo) {
                try {
                    $fabgCheck = $pdo->query("SHOW COLUMNS FROM practices LIKE 'fabg_pilot'");
                    if ($fabgCheck && $fabgCheck->rowCount() > 0) {
                        $fabgPlaceholders = implode(',', array_fill(0, count($practiceIds), '?'));
                        $fabgStmt = $pdo->prepare("SELECT id FROM practices WHERE fabg_pilot = 1 AND id IN ($fabgPlaceholders)");
                        $fabgStmt->execute(array_values($practiceIds));
                        $fabgPracticeIds = array_map('intval', $fabgStmt->fetchAll(PDO::FETCH_COLUMN));
                    }
                } catch (PDOException $e) {
                    error_log('[admin-practices] Error loading FABG flags: ' . $e->getMessage());
                    $fabgPracticeIds = [];
                }
            }

            // Batch-load PMS integration connections (one row per provider per
            // practice). The public projection below is the same source of
            // truth the customer-facing Integrations UI renders - DevTools
            // never duplicates that status logic and never receives
            // credentials, callback tokens, or config internals.
            $connectionsByPractice = [];
            if (!empty($practiceIds) && $pdo && isFeatureEnabled('SHOW_PMS_INTEGRATIONS')) {
                $connPlaceholders = implode(',', array_fill(0, count($practiceIds), '?'));
                try {
                    $connStmt = $pdo->prepare("
                        SELECT * FROM integration_connections
                        WHERE practice_id IN ($connPlaceholders)
                    ");
                    $connStmt->execute(array_values($practiceIds));
                    foreach ($connStmt->fetchAll(PDO::FETCH_ASSOC) as $connRow) {
                        $connectionsByPractice[(int)$connRow['practice_id']][] = $connRow;
                    }
                } catch (PDOException $e) {
                    // Integration tables may not exist in an old snapshot -
                    // the block below degrades to a plain not-configured view.
                    $connectionsByPractice = [];
                }
            }

            // Batch the operational directory projections. These are grouped
            // queries over canonical cases_cache rows, cached storage rows, and
            // integration metadata - no per-practice storage scans or detail
            // hydration.
            $caseInventory = apmBatchCaseInventory($pdo, array_map('intval', $practiceIds));
            $storageUsage = apmBatchStorageUsage($pdo, array_map('intval', $practiceIds));
            $demoMap = apmDemoPracticeMap($pdo, array_map('intval', $practiceIds), $caseInventory);
            $lightIntegrations = apmBatchIntegrationHealth($pdo, array_map('intval', $practiceIds));

            foreach ($practices as &$practice) {
                $practiceId = (int)$practice['id'];
                $practice['is_hidden'] = in_array($practiceId, $hiddenIds, true);
                $practice['fabg_pilot'] = in_array($practiceId, $fabgPracticeIds, true);
                $practice['is_demo'] = !empty($demoMap[$practiceId]);
                $owner = $ownerMap[$practiceId] ?? null;
                $ownerId = $owner ? (int)$owner['owner_user_id'] : null;
                $ownedCount = $ownerId ? (int)($ownedCounts[$ownerId] ?? 1) : 0;
                $practice['subscription'] = buildSubscriptionInfo($owner, $owner, $ownedCount, $ownerId ? ($planOverrideMap[$ownerId] ?? null) : null);
                $practice['adoption'] = $adoptionMetrics[$practiceId] ?? [
                    'total_cases' => 0,
                    'last_activity' => null,
                    'last_login' => null,
                ];
                $inventory = $caseInventory[$practiceId] ?? [
                    'total_cases' => 0,
                    'active_cases' => 0,
                    'delivered_cases' => 0,
                    'archived_cases' => 0,
                    'created_last_30_days' => 0,
                    'last_activity_at' => null,
                ];
                $practice['case_metrics'] = $inventory;
                $practice['active_cases'] = (int)($inventory['active_cases'] ?? 0);
                $practice['delivered_cases'] = (int)($inventory['delivered_cases'] ?? 0);
                $practice['archived_cases'] = (int)($inventory['archived_cases'] ?? 0);
                $practice['created_last_30_days'] = (int)($inventory['created_last_30_days'] ?? 0);
                $practice['last_practice_activity_at'] = $inventory['last_activity_at'] ?? null;
                $practice['storage'] = $storageUsage[$practiceId] ?? apmStorageStatus(null);
                $integrationEntitled = adminControlEntitlementFromSubscription($practice['subscription']);
                $practice['integration_entitled'] = $integrationEntitled;
                $practice['integration_providers'] = $lightIntegrations[$practiceId] ?? [];
                $practice['integration_health'] = apmIntegrationRollup($practice['integration_providers'], $integrationEntitled);
                // Preserve the legacy singular integration key as a compact
                // non-sensitive summary. The detailed provider projection is
                // lazy-loaded by the Integrations tab for the selected practice.
                $providerItems = $practice['integration_providers'];
                $primaryIntegration = $providerItems['open_dental'] ?? null;
                if ($primaryIntegration === null && $providerItems) {
                    $primaryIntegration = reset($providerItems);
                }
                $legacyIntegrationState = 'not_configured';
                if (!$integrationEntitled) {
                    $legacyIntegrationState = 'not_available_on_plan';
                } elseif (is_array($primaryIntegration)) {
                    $legacyIntegrationState = (string)($primaryIntegration['state'] ?? 'pending');
                }
                $practice['integration'] = [
                    'entitled' => $integrationEntitled,
                    'state' => $legacyIntegrationState,
                    'provider' => is_array($primaryIntegration) ? ($primaryIntegration['provider'] ?? null) : null,
                    'auto_updates_active' => $integrationEntitled && is_array($primaryIntegration)
                        && ($primaryIntegration['state'] ?? '') === 'connected'
                        && !empty($primaryIntegration['sync_enabled'])
                        && !empty($primaryIntegration['subscription_enabled']),
                    'sync_status' => is_array($primaryIntegration) ? ($primaryIntegration['sync_status'] ?? 'unknown') : 'unknown',
                    'open_alert_count' => is_array($primaryIntegration) ? (int)($primaryIntegration['open_alert_count'] ?? 0) : 0,
                    'pending_reconciliations' => is_array($primaryIntegration) ? (int)($primaryIntegration['pending_reconciliations'] ?? 0) : 0,
                    'failed_events' => is_array($primaryIntegration) ? (int)($primaryIntegration['failed_events'] ?? 0) : 0,
                    'last_event_received_at' => is_array($primaryIntegration) ? ($primaryIntegration['last_event_received_at'] ?? null) : null,
                    'last_case_write_at' => is_array($primaryIntegration) ? ($primaryIntegration['last_case_write_at'] ?? null) : null,
                    'cases_imported' => is_array($primaryIntegration) ? (int)($primaryIntegration['cases_imported'] ?? 0) : 0,
                    'notification_channel' => is_array($primaryIntegration) ? ($primaryIntegration['notification_channel'] ?? 'external') : 'external',
                    'connection' => is_array($primaryIntegration) ? [
                        'id' => (int)($primaryIntegration['connection_id'] ?? 0),
                        'practice_id' => $practiceId,
                        'provider' => $primaryIntegration['provider'] ?? null,
                        'status' => $primaryIntegration['connection_status'] ?? null,
                        'sync_enabled' => !empty($primaryIntegration['sync_enabled']),
                        'last_sync_at' => $primaryIntegration['last_sync_at'] ?? null,
                        'last_success_at' => $primaryIntegration['last_success_at'] ?? null,
                        'last_error' => $primaryIntegration['last_error'] ?? null,
                    ] : null,
                    'health' => $practice['integration_health'],
                ];
            }
            unset($practice);
            echo json_encode([
                'success' => true,
                'practices' => $practices,
                'data_retention_years' => DATA_RETENTION_YEARS
            ]);
            break;
            
        case 'compliance':
            // Get compliance summary for a specific practice
            $practiceId = $_GET['practice_id'] ?? null;
            if (!$practiceId) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'Practice ID required']);
                return;
            }
            
            $summary = getComplianceSummary($practiceId);
            echo json_encode([
                'success' => true,
                'compliance' => $summary
            ]);
            break;
            
        case 'phi_log':
            // Get PHI access log for a practice
            $practiceId = $_GET['practice_id'] ?? null;
            $limit = min((int)($_GET['limit'] ?? 100), 500);
            $offset = (int)($_GET['offset'] ?? 0);
            
            if (!$practiceId) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'Practice ID required']);
                return;
            }
            
            $log = getPHIAccessLog($practiceId, $limit, $offset);
            echo json_encode([
                'success' => true,
                'log' => $log,
                'limit' => $limit,
                'offset' => $offset
            ]);
            break;

        case 'agreement_acceptances':
            // Acceptance evidence for a practice's legal documents: one row
            // per presented document (agreement, DPA, privacy notice,
            // addenda), with version, language, signer, consent flags and
            // the rendered-document hash recorded at acceptance time.
            $practiceId = $_GET['practice_id'] ?? null;
            if (!$practiceId || !is_numeric($practiceId)) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'Valid practice ID required']);
                return;
            }

            $hasTable = false;
            try {
                $t = $pdo->query("SHOW TABLES LIKE 'agreement_acceptances'");
                $hasTable = $t && $t->fetch();
            } catch (Exception $e) {
                $hasTable = false;
            }

            $acceptances = [];
            if ($hasTable) {
                $stmt = $pdo->prepare("
                    SELECT aa.*, u.email AS user_email, TRIM(CONCAT(COALESCE(u.first_name, ''), ' ', COALESCE(u.last_name, ''))) AS user_name
                    FROM agreement_acceptances aa
                    LEFT JOIN users u ON u.id = aa.user_id
                    WHERE aa.practice_id = :practice_id
                    ORDER BY aa.accepted_at DESC, aa.id DESC
                ");
                $stmt->execute(['practice_id' => (int)$practiceId]);
                $acceptances = $stmt->fetchAll(PDO::FETCH_ASSOC);
                foreach ($acceptances as &$row) {
                    $row['document_url'] = 'api/agreement-document.php?acceptance_id=' . (int)$row['id'];
                }
                unset($row);
            }

            echo json_encode([
                'success' => true,
                'acceptances' => $acceptances,
                'evidence_table_present' => $hasTable
            ]);
            break;
            
        case 'users':
            // Get users for a practice
            $practiceId = $_GET['practice_id'] ?? null;
            if (!$practiceId) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'Practice ID required']);
                return;
            }
            
            $users = getPracticeUsers($practiceId);

            // Practice-scoped activity per user, batched once. This is separate
            // from users.last_login_at, which is account-wide and must not be
            // presented as evidence that the member used this practice.
            $practiceActivity = [];
            try {
                $actStmt = $pdo->prepare("
                    SELECT l.user_id, MAX(l.created_at) AS last_practice_activity_at
                    FROM case_activity_log l
                    JOIN cases_cache c ON c.case_id = l.case_id
                    WHERE c.practice_id = ? AND l.user_id IS NOT NULL
                    GROUP BY l.user_id
                ");
                $actStmt->execute([(int)$practiceId]);
                $practiceActivity = $actStmt->fetchAll(PDO::FETCH_KEY_PAIR);
            } catch (Throwable $e) {
                $practiceActivity = [];
            }
            foreach ($users as &$adminUser) {
                $uid = (int)($adminUser['id'] ?? 0);
                $adminUser['last_practice_activity_at'] = $practiceActivity[$uid] ?? null;
                $pref = (int)($adminUser['session_timeout_pref'] ?? 0);
                $adminUser['session_timeout_pref'] = SessionTimeoutPolicy::isValidOption($pref) ? $pref : null;
                $adminUser['effective_session_timeout'] = SessionTimeoutPolicy::resolve($pdo, $uid, (int)$practiceId);
            }
            unset($adminUser);
            [$practiceTimeoutDefault, $practiceTimeoutCustomize, $practiceTimeoutMax] = SessionTimeoutPolicy::practicePolicy($pdo, (int)$practiceId);
            // Lab Insights is available to a practice's members only when the
            // SHOW_LAB_INSIGHTS flag is on AND the practice has Control-level
            // access - the same gates api/get-lab-insights.php enforces.
            // There is no acting user here, so the billing-bypass check uses
            // the subscription owner's email (owner bypass = practice access).
            $ownerEmailForPractice = '';
            $ownerUserIdForPractice = getSubscriptionOwnerUserId($pdo, (int)$practiceId);
            if ($ownerUserIdForPractice !== null) {
                $emailStmt = $pdo->prepare("SELECT email FROM users WHERE id = :id");
                $emailStmt->execute([':id' => $ownerUserIdForPractice]);
                $ownerEmailForPractice = (string)($emailStmt->fetchColumn() ?: '');
            }
            $labInsightsAvailable = isFeatureEnabled('SHOW_LAB_INSIGHTS')
                && hasControlAccess($pdo, (int)$practiceId, $ownerEmailForPractice);
            echo json_encode([
                'success' => true,
                'users' => $users,
                'lab_insights_available' => $labInsightsAvailable,
                'session_policy' => [
                    'default' => $practiceTimeoutDefault,
                    'customize' => $practiceTimeoutCustomize,
                    'max' => $practiceTimeoutMax,
                    'options' => SessionTimeoutPolicy::OPTIONS,
                ],
            ]);
            break;
            
        case 'settings':
            $practiceId = $_GET['practice_id'] ?? null;
            if (!$practiceId || !is_numeric($practiceId)) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'Valid practice ID required']);
                return;
            }
            
            $settings = getPracticeSettings($practiceId);
            echo json_encode([
                'success' => true,
                'settings' => $settings
            ]);
            break;

        case 'storage':
            $practiceId = $_GET['practice_id'] ?? null;
            if (!$practiceId || !is_numeric($practiceId)) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'Valid practice ID required']);
                return;
            }

            // Read-only: returns the last successful cached calculation.
            // Aggregate bytes/counts only - no file names, paths, or URLs.
            echo json_encode([
                'success' => true,
                'storage' => practiceStorageUsagePayload(getPracticeStorageUsage($pdo, (int)$practiceId))
            ]);
            break;

        case 'usage_report':
            // Practice Usage Report: per-practice case + cached storage totals.
            //
            // Definitions:
            // - Canonical case record = one row in cases_cache (deduplicated
            //   by case_id so integration/cache duplicates cannot double-
            //   count). Deleted cases are physically absent from cases_cache,
            //   so "total" is inherently active + archived.
            // - active   = archived = 0
            // - archived = archived = 1
            // - total    = active + archived (all current cases_cache rows)
            // - Storage totals come ONLY from the cached
            //   practice_storage_usage rows written by the shared
            //   practice-storage-usage.php calculation - never computed here
            //   (no bucket scans on page load). Unmeasured practices are
            //   reported as 'uncalculated', never as zero.
            // - Demo/test flag = metadata only: the practice has a non-deleted
            //   demo_generation_runs row, OR every stored case carries the
            //   demo marker (demo_generation_run_id / 'demo_' case_id
            //   prefix - the same predicates manage-demo-data.php uses).
            //   Practice names are never inspected.
            ensurePracticeStorageUsageTable($pdo);

            // Reporting scope: non-hidden practices by default; hidden rows
            // only when the caller explicitly asks (include_hidden=1).
            $includeHidden = paIncludeHiddenParam($_GET['include_hidden'] ?? '');
            $adminUserId = (int)($_SESSION['db_user_id'] ?? 0);
            [$scopeFrag, $scopeParams] = paPracticeScopeSql('p.id', $includeHidden, $adminUserId);
            $scopeCounts = paPracticeScopeCounts($pdo, $adminUserId);

            $demoRunsTable = false;
            try {
                $tblStmt = $pdo->query("SHOW TABLES LIKE 'demo_generation_runs'");
                $demoRunsTable = $tblStmt && $tblStmt->fetchColumn() !== false;
            } catch (Throwable $e) {
                $demoRunsTable = false;
            }

            $sql = "
                SELECT
                    p.id,
                    p.practice_name,
                    p.legal_name,
                    p.display_name,
                    p.is_active,
                    COUNT(DISTINCT c.case_id) AS total_cases,
                    COUNT(DISTINCT CASE WHEN c.archived = 0 THEN c.case_id END) AS active_cases,
                    COUNT(DISTINCT CASE WHEN c.archived = 1 THEN c.case_id END) AS archived_cases,
                    COUNT(DISTINCT CASE WHEN (c.demo_generation_run_id IS NOT NULL OR LEFT(c.case_id, 5) = 'demo_') THEN c.case_id END) AS demo_cases,
                    " . ($demoRunsTable ? "COALESCE(dr.has_demo_runs, 0)" : "0") . " AS has_demo_runs,
                    su.status AS storage_status,
                    su.calculated_at AS storage_calculated_at,
                    su.total_bytes AS storage_total_bytes,
                    su.unmeasured_files AS storage_unmeasured_files,
                    su.measurement_notes AS storage_measurement_notes,
                    su.last_error AS storage_last_error
                FROM practices p
                LEFT JOIN cases_cache c ON c.practice_id = p.id
                " . ($demoRunsTable ? "LEFT JOIN (
                    SELECT practice_id, 1 AS has_demo_runs
                    FROM demo_generation_runs
                    WHERE status <> 'deleted'
                    GROUP BY practice_id
                ) dr ON dr.practice_id = p.id" : "") . "
                LEFT JOIN practice_storage_usage su ON su.practice_id = p.id
                WHERE 1 = 1" . $scopeFrag . "
                GROUP BY p.id, p.practice_name, p.legal_name, p.display_name, p.is_active,
                         " . ($demoRunsTable ? "dr.has_demo_runs, " : "") . "su.status, su.calculated_at,
                         su.total_bytes, su.unmeasured_files, su.measurement_notes, su.last_error
                ORDER BY p.practice_name, p.id
            ";
            $usageStmt = $pdo->prepare($sql);
            $usageStmt->execute($scopeParams);
            $usageRows = $usageStmt->fetchAll(PDO::FETCH_ASSOC);

            $usagePractices = [];
            foreach ($usageRows as $row) {
                $totalCases = (int)$row['total_cases'];
                $demoCases = (int)$row['demo_cases'];
                $hasDemoRuns = ((int)$row['has_demo_runs']) === 1;

                $storageStatus = 'uncalculated';
                if ($row['storage_status'] === 'running') {
                    $storageStatus = 'refreshing';
                } elseif (!empty($row['storage_last_error'])) {
                    $storageStatus = 'error';
                } elseif ($row['storage_calculated_at'] !== null) {
                    $storageNotes = json_decode($row['storage_measurement_notes'] ?? '', true);
                    $storageStatus = ((int)($row['storage_unmeasured_files'] ?? 0) > 0 || !empty($storageNotes))
                        ? 'partial' : 'measured';
                }

                $unmeasured = (int)($row['storage_unmeasured_files'] ?? 0);
                $usagePractices[] = [
                    'id' => (int)$row['id'],
                    'name' => $row['display_name'] ?: ($row['practice_name'] ?: ($row['legal_name'] ?: 'Unnamed')),
                    'is_active' => (bool)$row['is_active'],
                    'active_cases' => (int)$row['active_cases'],
                    'archived_cases' => (int)$row['archived_cases'],
                    'total_cases' => $totalCases,
                    'demo_cases' => $demoCases,
                    'is_demo' => $hasDemoRuns || ($totalCases > 0 && $demoCases === $totalCases),
                    'storage' => [
                        'status' => $storageStatus,
                        'total_bytes' => $row['storage_total_bytes'] !== null ? (int)$row['storage_total_bytes'] : null,
                        'calculated_at' => $row['storage_calculated_at'],
                        'unmeasured_files' => $unmeasured,
                        'complete' => in_array($storageStatus, ['measured'], true),
                        'last_error' => $row['storage_last_error'] ? (string)$row['storage_last_error'] : null,
                    ],
                ];
            }

            echo json_encode([
                'success' => true,
                'generated_at' => gmdate('Y-m-d\TH:i:s\Z'),
                'practices' => $usagePractices,
                'scope' => [
                    'include_hidden' => $includeHidden,
                    'visible' => $includeHidden ? $scopeCounts['total'] : $scopeCounts['visible'],
                    'hidden' => $scopeCounts['hidden'],
                    'returned' => count($usagePractices),
                ],
            ]);
            break;

        case 'integration_detail':
            // Detailed provider projection for one selected practice. Unlike
            // the batched directory health, this may use the full customer-facing
            // projection because it is lazy-loaded for a single practice only.
            $practiceId = $_GET['practice_id'] ?? null;
            if (!$practiceId || !is_numeric($practiceId)) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'Valid practice ID required']);
                return;
            }
            $practiceId = (int)$practiceId;
            $rows = [];
            try {
                $stmt = $pdo->prepare("SELECT * FROM integration_connections WHERE practice_id = ? ORDER BY provider");
                $stmt->execute([$practiceId]);
                $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            } catch (Throwable $e) {
                $rows = [];
            }
            $ownerUserId = getSubscriptionOwnerUserId($pdo, $practiceId);
            $owner = null;
            $ownedCount = 1;
            if ($ownerUserId) {
                $ownerStmt = $pdo->prepare("SELECT u.id AS owner_user_id, u.email AS owner_email, u.first_name AS owner_first_name, u.last_name AS owner_last_name, s.* FROM users u LEFT JOIN subscriptions s ON s.owner_user_id = u.id WHERE u.id = ?");
                $ownerStmt->execute([$ownerUserId]);
                $owner = $ownerStmt->fetch(PDO::FETCH_ASSOC) ?: null;
                $countStmt = $pdo->prepare("SELECT COUNT(*) FROM practice_users WHERE user_id = ? AND is_owner = 1");
                $countStmt->execute([$ownerUserId]);
                $ownedCount = max(1, (int)$countStmt->fetchColumn());
            }
            $subscription = buildSubscriptionInfo($owner, $owner, $ownedCount, $ownerUserId ? getPlanOverrideForOwner($pdo, $ownerUserId) : null);
            $entitled = adminControlEntitlementFromSubscription($subscription);
            echo json_encode([
                'success' => true,
                'entitled' => $entitled,
                'providers' => buildAdminIntegrationStatuses($pdo, $practiceId, $rows, $entitled),
            ]);
            break;

        case 'adoption':
            $practiceId = $_GET['practice_id'] ?? null;
            if (!$practiceId || !is_numeric($practiceId)) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'Valid practice ID required']);
                return;
            }

            $adoptionUsers = getPracticeUsers((int)$practiceId);
            $adoption = getAdoptionForPractice($pdo, (int)$practiceId, $adoptionUsers);
            echo json_encode([
                'success' => true,
                'adoption' => $adoption
            ]);
            break;

        case 'affected_practices':
            $practiceId = $_GET['practice_id'] ?? null;
            if (!$practiceId || !is_numeric($practiceId)) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'Valid practice ID required']);
                return;
            }

            $ownerUserId = getSubscriptionOwnerUserId($pdo, (int)$practiceId);
            if (!$ownerUserId) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'Could not resolve subscription owner for this practice']);
                return;
            }

            $affectedStmt = $pdo->prepare("
                SELECT p.id, p.practice_name, p.legal_name, p.display_name
                FROM practice_users pu
                JOIN practices p ON p.id = pu.practice_id
                WHERE pu.user_id = ? AND pu.is_owner = 1
                ORDER BY p.practice_name, p.id
            ");
            $affectedStmt->execute([$ownerUserId]);
            $affected = $affectedStmt->fetchAll(PDO::FETCH_ASSOC);
            foreach ($affected as &$ap) {
                $ap['name'] = $ap['practice_name'] ?: ($ap['legal_name'] ?: ($ap['display_name'] ?: 'Unnamed'));
                unset($ap['practice_name'], $ap['legal_name'], $ap['display_name']);
            }
            unset($ap);

            echo json_encode(['success' => true, 'affected_practices' => $affected]);
            break;

        case 'plan_override':
            // Plan-override context for a selected practice: resolves the
            // subscription owner (the billing entity for organizations - one
            // Scale subscription covers all practices the owner owns), the
            // purchased vs effective plan, the active override record, and
            // every practice the override would govern.
            $practiceId = $_GET['practice_id'] ?? null;
            if (!$practiceId || !is_numeric($practiceId)) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'Valid practice ID required']);
                return;
            }

            $ownerUserId = getSubscriptionOwnerUserId($pdo, (int)$practiceId);
            if (!$ownerUserId) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'Could not resolve subscription owner for this practice']);
                return;
            }

            $ownerStmt = $pdo->prepare("SELECT id, email, first_name, last_name FROM users WHERE id = ? LIMIT 1");
            $ownerStmt->execute([$ownerUserId]);
            $ownerUser = $ownerStmt->fetch(PDO::FETCH_ASSOC) ?: null;

            $subscription = getSubscriptionForOwner($pdo, $ownerUserId);
            $purchasedPlan = ($subscription && !empty($subscription['plan']) && isKnownPlan((string)$subscription['plan']))
                ? (string)$subscription['plan'] : null;
            $override = getPlanOverrideInfoForOwner($pdo, $ownerUserId);
            $affected = loadAffectedPracticesForOwner($pdo, $ownerUserId);
            // Same resolver every entitlement gate uses - override when set,
            // otherwise purchased/bypass/trial-default resolution.
            $effectivePlan = getEffectivePlanForOwner($pdo, $ownerUserId, $purchasedPlan);

            echo json_encode([
                'success' => true,
                'owner_user_id' => $ownerUserId,
                'owner_email' => $ownerUser['email'] ?? null,
                'owner_name' => $ownerUser ? trim(($ownerUser['first_name'] ?? '') . ' ' . ($ownerUser['last_name'] ?? '')) : null,
                'purchased_plan' => $purchasedPlan,
                'purchased_plan_display' => $purchasedPlan ? getPlanDisplayName($purchasedPlan) : '—',
                'effective_plan' => $effectivePlan,
                'effective_plan_display' => getPlanDisplayName($effectivePlan),
                'plan_override' => $override ? $override['plan'] : null,
                'plan_override_display' => $override ? getPlanDisplayName((string)$override['plan']) : null,
                'plan_override_reason' => $override['reason'] ?? null,
                'plan_override_set_by' => $override['set_by_email'] ?? null,
                'plan_override_updated_at' => $override['updated_at'] ?? null,
                'affected_practices' => $affected,
                'is_shared_organization' => count($affected) > 1,
            ]);
            break;

        default:
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Invalid action']);
    }
}

function handlePostRequest($action) {
    global $pdo;
    $input = json_decode(file_get_contents('php://input'), true);

    // Enforce CSRF token for all state-changing POST actions. This is checked
    // before any case handler so no DB or email side effects occur without it.
    if (!validateCsrfToken($input['csrf_token'] ?? null)) {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'Invalid or missing CSRF token']);
        return;
    }

    // Owners and administrators must accept the current Terms before performing
    // DentaTrak administrative mutations.
    if (isset($_SESSION['db_user_id'])) {
        requireCurrentTermsAcceptedForApi((int)$_SESSION['db_user_id']);
    }

    switch ($action) {
        case 'deactivate':
            // Deactivate a practice
            $practiceId = $input['practice_id'] ?? null;
            $reason = $input['reason'] ?? 'Deactivated by administrator';
            
            if (!$practiceId) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'Practice ID required']);
                return;
            }
            
            $result = deactivatePractice($practiceId, $reason, $_SESSION['db_user_id']);
            
            if ($result) {
                // Log this admin action
                logAdminAction('practice_deactivated', [
                    'practice_id' => $practiceId,
                    'reason' => $reason
                ]);
                
                echo json_encode([
                    'success' => true,
                    'message' => 'Practice deactivated successfully',
                    'deletion_eligible_at' => (new DateTime())->modify('+' . DATA_RETENTION_YEARS . ' years')->format('Y-m-d')
                ]);
            } else {
                http_response_code(500);
                echo json_encode(['success' => false, 'message' => 'Failed to deactivate practice']);
            }
            break;

        case 'retry_integration_failed_events':
            // Tenant-scoped, audited operational recovery control. It only
            // resurrects terminal failed rows through the existing bounded
            // queue pipeline; no upstream writes, merges, deletions or case
            // mutations happen here.
            $connectionId = (int)($input['connection_id'] ?? 0);
            $max = max(1, min(200, (int)($input['max'] ?? 50)));
            if ($connectionId <= 0) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'connection_id is required']);
                return;
            }
            $conn = IntegrationManager::findConnection($pdo, $connectionId);
            if (!$conn) {
                http_response_code(404);
                echo json_encode(['success' => false, 'message' => 'Connection not found']);
                return;
            }
            $result = IntegrationHealth::retryFailedEvents($pdo, $connectionId, $max);
            IntegrationEvents::recordRecoveryAction($pdo, $connectionId, (int)$conn['practice_id'],
                'admin_failed_events_retried', 'connection', (string)$connectionId, 'requeued',
                'admin', (int)($_SESSION['db_user_id'] ?? 0), ['count' => (int)$result['requeued']]);
            logAdminAction('integration_failed_events_retried', [
                'connection_id' => $connectionId,
                'practice_id' => (int)$conn['practice_id'],
                'provider' => (string)($conn['provider'] ?? ''),
                'requeued' => (int)$result['requeued'],
                'max' => $max,
            ]);
            echo json_encode(['success' => true, 'message' => 'Eligible failed events requeued', 'requeued' => (int)$result['requeued']]);
            break;

        case 'preview_integration_discovery':
            // Read-only initial-discovery inventory review. It scans upstream
            // pages and records only non-PHI review metadata; it never queues
            // events, writes cases, advances the suspended checkpoint, or
            // writes upstream. The separate case_discovery checkpoint remains
            // exactly as the automatic worker left it.
            $connectionId = (int)($input['connection_id'] ?? 0);
            $maxPages = max(1, min(5, (int)($input['max_pages'] ?? 3)));
            if ($connectionId <= 0) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'connection_id is required']);
                return;
            }
            $conn = IntegrationManager::findConnection($pdo, $connectionId);
            if (!$conn || ($conn['provider'] ?? '') !== 'open_dental') {
                http_response_code(404);
                echo json_encode(['success' => false, 'message' => 'Open Dental connection not found']);
                return;
            }
            $cfg = json_decode((string)($conn['config_json'] ?? ''), true);
            $disc = is_array($cfg['case_discovery'] ?? null) ? $cfg['case_discovery'] : [];
            $review = is_array($cfg['initial_discovery_review'] ?? null) ? $cfg['initial_discovery_review'] : [];
            $offset = array_key_exists('offset', $input)
                ? max(0, (int)$input['offset'])
                : (int)($review['next_offset'] ?? ($disc['scan_offset'] ?? 0));
            $lockName = 'integration_case_discovery_preview_' . $connectionId;
            $lock = $pdo->prepare('SELECT GET_LOCK(:n, 0)');
            $lock->execute([':n' => $lockName]);
            if ((int)$lock->fetchColumn() !== 1) {
                http_response_code(409);
                echo json_encode(['success' => false, 'message' => 'A discovery preview is already running']);
                return;
            }
            try {
                $adapter = IntegrationManager::getAdapter($conn);
                $credentials = IntegrationManager::getConnectionCredentials($pdo, $connectionId);
                $scan = IntegrationCaseDiscovery::previewInitialInventory($pdo, $conn, $adapter, $credentials, $offset, $maxPages);
                $priorIds = is_array($review['candidate_external_ids'] ?? null) ? $review['candidate_external_ids'] : [];
                $ids = array_values(array_unique(array_merge($priorIds, $scan['candidate_external_ids'])));
                if (count($ids) > 200) $ids = array_slice($ids, 0, 200);
                $reviewOut = [
                    'status' => $scan['complete'] ? 'pending_review' : 'in_progress',
                    'started_at' => $review['started_at'] ?? gmdate('Y-m-d H:i:s'),
                    'updated_at' => gmdate('Y-m-d H:i:s'),
                    'next_offset' => (int)$scan['next_offset'],
                    'scanned_rows' => (int)($review['scanned_rows'] ?? 0) + (int)$scan['rows'],
                    'scanned_pages' => (int)($review['scanned_pages'] ?? 0) + (int)$scan['pages'],
                    'candidate_count' => (int)($review['candidate_count'] ?? 0) + (int)$scan['candidate_count'],
                    'candidate_external_ids' => $ids,
                    'complete' => (bool)$scan['complete'],
                ];
                IntegrationManager::patchConfigFields($pdo, $connectionId, 'initial_discovery_review', $reviewOut);
                IntegrationEvents::recordRecoveryAction($pdo, $connectionId, (int)$conn['practice_id'],
                    'initial_discovery_review_scanned', 'connection', (string)$connectionId,
                    $scan['complete'] ? 'pending_review' : 'in_progress', 'admin',
                    (int)($_SESSION['db_user_id'] ?? 0), ['count' => (int)$scan['rows']]);
                logAdminAction('integration_initial_discovery_previewed', [
                    'connection_id' => $connectionId,
                    'practice_id' => (int)$conn['practice_id'],
                    'rows' => (int)$scan['rows'],
                    'candidate_count' => (int)$scan['candidate_count'],
                    'complete' => (bool)$scan['complete'],
                ]);
                echo json_encode(['success' => true, 'preview' => $scan, 'review' => $reviewOut,
                    'message' => $scan['complete'] ? 'Initial discovery inventory complete; review candidates before authorizing import' : 'Preview checkpoint saved; continue scanning to complete the inventory']);
            } catch (Throwable $e) {
                error_log('[admin-practices] initial discovery preview failed for connection ' . $connectionId . ': ' . substr($e->getMessage(), 0, 240));
                $detail = $e instanceof OpenDentalApiException ? $e->category : 'unexpected_error';
                http_response_code(500);
                echo json_encode(['success' => false, 'message' => 'Discovery preview failed without changing cases or discovery checkpoints', 'detail' => $detail]);
            } finally {
                try { $pdo->prepare('SELECT RELEASE_LOCK(:n)')->execute([':n' => $lockName]); } catch (Throwable $ignored) {}
            }
            break;

        case 'schedule_integration_reconciliation':
            // Safe reconciliation control: it only makes the next worker tick
            // eligible to continue/start the durable sweeps. It never resets a
            // scan in progress, imports historical cases, deletes local data,
            // or performs upstream writes.
            $connectionId = (int)($input['connection_id'] ?? 0);
            $kind = (string)($input['kind'] ?? 'both');
            if ($connectionId <= 0 || !in_array($kind, ['case', 'discovery', 'both'], true)) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'connection_id and kind (case|discovery|both) are required']);
                return;
            }
            $conn = IntegrationManager::findConnection($pdo, $connectionId);
            if (!$conn) {
                http_response_code(404);
                echo json_encode(['success' => false, 'message' => 'Connection not found']);
                return;
            }
            $scheduled = [];
            if ($kind === 'case' || $kind === 'both') {
                IntegrationManager::patchConfigFields($pdo, $connectionId, 'case_reconcile', [
                    'last_sweep_at' => null,
                ]);
                $scheduled[] = 'case';
                IntegrationEvents::recordRecoveryAction($pdo, $connectionId, (int)$conn['practice_id'],
                    'admin_case_reconciliation_scheduled', 'connection', (string)$connectionId, 'scheduled',
                    'admin', (int)($_SESSION['db_user_id'] ?? 0));
            }
            if ($kind === 'discovery' || $kind === 'both') {
                $cfg = json_decode((string)($conn['config_json'] ?? ''), true);
                $disc = is_array($cfg['case_discovery'] ?? null) ? $cfg['case_discovery'] : [];
                IntegrationManager::patchConfigFields($pdo, $connectionId, 'case_discovery', [
                    'next_retry_at' => null,
                    'last_tail_completed_at' => !empty($disc['scan_in_progress'])
                        ? ($disc['last_tail_completed_at'] ?? null)
                        : gmdate('Y-m-d H:i:s', time() - 86400),
                ]);
                $scheduled[] = 'discovery';
                IntegrationEvents::recordRecoveryAction($pdo, $connectionId, (int)$conn['practice_id'],
                    'admin_case_discovery_scheduled', 'connection', (string)$connectionId, 'scheduled',
                    'admin', (int)($_SESSION['db_user_id'] ?? 0));
            }
            logAdminAction('integration_reconciliation_scheduled', [
                'connection_id' => $connectionId,
                'practice_id' => (int)$conn['practice_id'],
                'provider' => (string)($conn['provider'] ?? ''),
                'kind' => $kind,
                'scheduled' => $scheduled,
            ]);
            echo json_encode(['success' => true, 'message' => 'Reconciliation scheduled for the next worker pass', 'scheduled' => $scheduled]);
            break;

        case 'set_integration_notification_channel':
            // Designate an integration connection's ops-notification
            // channel: 'internal' suppresses the external e-mail pipeline
            // (the [IntegrationAlert] log marker) for internal/test
            // connections while retaining the alert row, dedup, and
            // history; 'external' restores full coverage. Super-user only
            // (the whole endpoint is), practice_id-keyed via the
            // connection row - no hardcoded practice ids.
            $connectionId = (int)($input['connection_id'] ?? 0);
            $channel = (string)($input['channel'] ?? '');
            if ($connectionId <= 0 || !in_array($channel, ['external', 'internal'], true)) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'connection_id and channel (external|internal) are required']);
                return;
            }
            $conn = IntegrationManager::findConnection($pdo, $connectionId);
            if (!$conn) {
                http_response_code(404);
                echo json_encode(['success' => false, 'message' => 'Connection not found']);
                return;
            }
            IntegrationManager::updateConfigBlock($pdo, $connectionId, 'notifications', [
                'channel' => $channel,
                'set_by'  => (int)($_SESSION['db_user_id'] ?? 0),
                'set_at'  => gmdate('Y-m-d H:i:s'),
            ]);
            logAdminAction('integration_notification_channel_set', [
                'connection_id' => $connectionId,
                'practice_id'   => (int)$conn['practice_id'],
                'provider'      => (string)($conn['provider'] ?? ''),
                'channel'       => $channel,
            ]);
            echo json_encode([
                'success' => true,
                'message' => 'Notification channel updated',
                'channel' => $channel,
            ]);
            break;

        case 'resolve_integration_field_conflict':
            // Internal support workflow for genuinely ambiguous field
            // discrepancies: after investigating with upstream evidence,
            // support marks the row reviewed. The resolution is durable -
            // the current divergence fingerprint is stamped, so the row
            // never reopens for this unchanged discrepancy, while a future
            // genuinely new divergence correctly reopens it. The action
            // never modifies case data; correction happens deliberately
            // through the normal product or upstream.
            $conflictId = (int)($input['conflict_id'] ?? 0);
            $note = trim((string)($input['note'] ?? ''));
            if ($conflictId <= 0) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'conflict_id is required']);
                return;
            }
            if ($note === '') {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'A review note is required - record what the investigation determined']);
                return;
            }
            $fcStmt = $pdo->prepare("SELECT id, connection_id, practice_id, case_id, field_name, status, divergence_fingerprint FROM integration_field_conflicts WHERE id = :id LIMIT 1");
            $fcStmt->execute([':id' => $conflictId]);
            $fcRow = $fcStmt->fetch(PDO::FETCH_ASSOC);
            if (!$fcRow) {
                http_response_code(404);
                echo json_encode(['success' => false, 'message' => 'Conflict row not found']);
                return;
            }
            if (($fcRow['status'] ?? '') === 'resolved') {
                echo json_encode(['success' => true, 'message' => 'Already resolved', 'already' => true]);
                return;
            }
            $detail = 'support review by user ' . (int)($_SESSION['db_user_id'] ?? 0) . ': ' . substr($note, 0, 200);
            $pdo->prepare("
                UPDATE integration_field_conflicts
                SET status = 'resolved', resolved_at = NOW(), resolution = 'support_reviewed',
                    resolved_fingerprint = divergence_fingerprint, resolution_detail = :detail
                WHERE id = :id AND status <> 'resolved'
            ")->execute([':detail' => substr($detail, 0, 250), ':id' => $conflictId]);
            logAdminAction('integration_field_conflict_resolved', [
                'conflict_id'   => $conflictId,
                'connection_id' => (int)$fcRow['connection_id'],
                'practice_id'   => (int)$fcRow['practice_id'],
                'field_name'    => (string)$fcRow['field_name'],
            ]);
            echo json_encode(['success' => true, 'message' => 'Conflict marked reviewed - durable for the current discrepancy']);
            break;

        case 'reactivate':
            // Reactivate a practice
            $practiceId = $input['practice_id'] ?? null;
            
            if (!$practiceId) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'Practice ID required']);
                return;
            }
            
            $result = reactivatePractice($practiceId);
            
            if ($result) {
                // Log this admin action
                logAdminAction('practice_reactivated', ['practice_id' => $practiceId]);
                
                echo json_encode([
                    'success' => true,
                    'message' => 'Practice reactivated successfully'
                ]);
            } else {
                http_response_code(500);
                echo json_encode(['success' => false, 'message' => 'Failed to reactivate practice']);
            }
            break;
            
        case 'delete':
            // Permanently delete a practice (only if retention period has passed)
            $practiceId = $input['practice_id'] ?? null;
            $confirmDelete = $input['confirm'] ?? false;
            
            if (!$practiceId) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'Practice ID required']);
                return;
            }
            
            // Check if practice is eligible for deletion
            $status = checkPracticeStatus($practiceId);
            
            if (!$status['can_delete']) {
                $yearsRemaining = DATA_RETENTION_YEARS - ($status['years_inactive'] ?? 0);
                http_response_code(400);
                echo json_encode([
                    'success' => false,
                    'message' => "Cannot delete practice. Data must be retained for " . DATA_RETENTION_YEARS . " years. " .
                                 "This practice has been inactive for " . ($status['years_inactive'] ?? 0) . " years. " .
                                 "Deletion will be available in approximately " . $yearsRemaining . " more years.",
                    'years_remaining' => $yearsRemaining
                ]);
                return;
            }
            
            if (!$confirmDelete) {
                echo json_encode([
                    'success' => false,
                    'message' => 'Deletion requires confirmation. Set confirm=true to proceed.',
                    'warning' => 'This action is PERMANENT and cannot be undone. All practice data will be deleted.'
                ]);
                return;
            }
            
            // Perform deletion (implement this carefully)
            $result = permanentlyDeletePractice($practiceId);
            
            if ($result) {
                logAdminAction('practice_deleted', ['practice_id' => $practiceId]);
                echo json_encode(['success' => true, 'message' => 'Practice permanently deleted']);
            } else {
                http_response_code(500);
                echo json_encode(['success' => false, 'message' => 'Failed to delete practice']);
            }
            break;
            
        case 'hide':
            $practiceId = $input['practice_id'] ?? null;
            if (!$practiceId || !is_numeric($practiceId)) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'Valid practice ID required']);
                return;
            }
            
            ensureAdminHiddenPracticesSchema();
            $result = hidePracticeForAdmin($practiceId, $_SESSION['db_user_id'] ?? 0);
            
            if ($result) {
                logAdminAction('practice_hidden', ['practice_id' => $practiceId]);
                echo json_encode(['success' => true, 'message' => 'Practice hidden from admin view']);
            } else {
                http_response_code(500);
                echo json_encode(['success' => false, 'message' => 'Failed to hide practice']);
            }
            break;
            
        case 'unhide':
            $practiceId = $input['practice_id'] ?? null;
            if (!$practiceId || !is_numeric($practiceId)) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'Valid practice ID required']);
                return;
            }
            
            ensureAdminHiddenPracticesSchema();
            $result = unhidePracticeForAdmin($practiceId, $_SESSION['db_user_id'] ?? 0);
            
            if ($result) {
                logAdminAction('practice_unhidden', ['practice_id' => $practiceId]);
                echo json_encode(['success' => true, 'message' => 'Practice unhidden']);
            } else {
                http_response_code(500);
                echo json_encode(['success' => false, 'message' => 'Failed to unhide practice']);
            }
            break;

        case 'send_email':
            $practiceId = $input['practice_id'] ?? null;
            $recipientUserId = $input['user_id'] ?? null;
            $emailType = $input['email_type'] ?? '';

            if (!$practiceId || !is_numeric($practiceId) || !$recipientUserId || !is_numeric($recipientUserId)) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'Practice ID and user ID are required']);
                return;
            }

            if (!in_array($emailType, adminPracticeEmailTypes(), true)) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'Invalid email type']);
                return;
            }

            // Edited subject/body win over the template defaults for every
            // type; custom_* keys remain for backward compatibility.
            $subjectOverride = trim((string)($input['subject'] ?? $input['custom_subject'] ?? ''));
            $bodyOverride = trim((string)($input['body'] ?? $input['custom_message'] ?? ''));

            $result = sendAdminPracticeEmail(
                $pdo,
                (int)($_SESSION['db_user_id'] ?? 0),
                $_SESSION['user_email'] ?? '',
                (int)$practiceId,
                (int)$recipientUserId,
                $emailType,
                $subjectOverride,
                $bodyOverride
            );

            if ($result['success']) {
                http_response_code(200);
                echo json_encode(['success' => true, 'message' => $result['message']]);
            } else {
                http_response_code(422);
                echo json_encode(['success' => false, 'message' => $result['message']]);
            }
            break;

        case 'email_preview':
            // Read-only compose preview: returns exactly what send_email
            // would deliver (subject + plain-text body) plus appropriateness
            // warnings and the recipient's most recent admin email. Sends
            // nothing and writes no log rows.
            $practiceId = $input['practice_id'] ?? null;
            $recipientUserId = $input['user_id'] ?? null;
            $emailType = $input['email_type'] ?? '';
            if (!$practiceId || !is_numeric($practiceId) || !$recipientUserId || !is_numeric($recipientUserId)) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'Practice ID and user ID are required']);
                return;
            }
            if (!in_array($emailType, adminPracticeEmailTypes(), true)) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'Invalid email type']);
                return;
            }
            $subjectOverride = trim((string)($input['subject'] ?? ''));
            $bodyOverride = trim((string)($input['body'] ?? ''));
            $c = composeAdminPracticeEmail($pdo, (int)$practiceId, (int)$recipientUserId, $emailType, $subjectOverride, $bodyOverride);
            $ctxInfo = adminEmailContext($pdo, (int)$practiceId, (int)$recipientUserId, $emailType);
            if (empty($c['success'])) {
                http_response_code(422);
                echo json_encode(['success' => false, 'message' => $c['message'] ?? 'Could not compose email.',
                    'warnings' => $ctxInfo['warnings'], 'last_email' => $ctxInfo['last_email']]);
                return;
            }
            echo json_encode([
                'success' => true,
                'subject' => $c['subject'],
                'text' => $c['text'],
                'template_subject' => $c['template_subject'],
                'template_body' => $c['template_body'],
                'warnings' => $ctxInfo['warnings'],
                'case_count' => $ctxInfo['case_count'],
                'last_email' => $ctxInfo['last_email'],
            ]);
            break;

        case 'extend_trial':
            handleExtendTrial($input);
            break;

        case 'set_user_classification':
            handleSetUserClassification($input);
            break;

        case 'save_settings':
            handleSavePracticeSettings($input);
            break;

        case 'refresh_storage':
            $practiceId = $input['practice_id'] ?? null;
            if (!$practiceId || !is_numeric($practiceId)) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'Valid practice ID required']);
                return;
            }

            try {
                $practiceExists = $pdo->prepare("SELECT 1 FROM practices WHERE id = ?");
                $practiceExists->execute([(int)$practiceId]);
                if (!$practiceExists->fetchColumn()) {
                    http_response_code(404);
                    echo json_encode(['success' => false, 'message' => 'Practice not found']);
                    return;
                }
            } catch (PDOException $e) {
                error_log('[admin-practices] Error checking practice: ' . $e->getMessage());
                http_response_code(500);
                echo json_encode(['success' => false, 'message' => 'Database error']);
                return;
            }

            $result = refreshPracticeStorageUsage($pdo, (int)$practiceId);
            echo json_encode(array_merge(['success' => true], $result));
            break;

        case 'refresh_incomplete_storage':
            // Bounded maintenance action for partial, failed, and uncalculated
            // measurements. The browser drives this one practice at a time so
            // object-storage stats are never fanned out across the platform.
            $limit = max(1, min(3, (int)($input['limit'] ?? 1)));
            $adminUserId = (int)($_SESSION['db_user_id'] ?? 0);
            [$scopeFrag, $scopeParams] = paPracticeScopeSql('p.id', false, $adminUserId);
            $loadCandidates = function() use ($pdo, $scopeFrag, $scopeParams) {
                $stmt = $pdo->prepare("SELECT p.id, su.* FROM practices p LEFT JOIN practice_storage_usage su ON su.practice_id = p.id WHERE 1=1" . $scopeFrag . " ORDER BY p.id");
                $stmt->execute($scopeParams);
                $candidates = [];
                foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                    $pid = (int)$row['id'];
                    $hasRow = !empty($row['practice_id']);
                    $storageRow = $hasRow ? $row : null;
                    $s = apmStorageStatus($storageRow);
                    $staleRunning = ($row['status'] ?? '') === 'running'
                        && (!empty($row['claimed_at']) && strtotime((string)$row['claimed_at']) <= time() - PRACTICE_STORAGE_REFRESH_STALE_SECONDS);
                    if (!in_array($s['status'], ['partial', 'error', 'uncalculated'], true) && !$staleRunning) continue;
                    $priority = $s['status'] === 'error' ? 0 : ($s['status'] === 'partial' ? 1 : 2);
                    $candidates[] = ['practice_id' => $pid, 'status' => $s['status'], 'priority' => $priority];
                }
                usort($candidates, fn($a, $b) => $a['priority'] <=> $b['priority'] ?: $a['practice_id'] <=> $b['practice_id']);
                return $candidates;
            };

            $candidates = $loadCandidates();
            $batch = array_slice($candidates, 0, $limit);
            $results = [];
            foreach ($batch as $candidate) {
                $r = refreshPracticeStorageUsage($pdo, (int)$candidate['practice_id']);
                $usage = $r['usage'] ?? [];
                $results[] = [
                    'practice_id' => (int)$candidate['practice_id'],
                    'prior_status' => $candidate['status'],
                    'refreshed' => !empty($r['refreshed']),
                    'in_progress' => !empty($r['in_progress']),
                    'status' => $usage['refresh_in_progress'] ?? false ? 'refreshing' : (($usage['partial'] ?? false) ? 'partial' : (($usage['last_error'] ?? null) ? 'error' : (($usage['calculated'] ?? false) ? 'measured' : 'uncalculated'))),
                    'unmeasured_files' => (int)($usage['unmeasured_files'] ?? 0),
                ];
            }
            $remaining = count($loadCandidates());
            logAdminAction('refresh_incomplete_storage', ['requested_limit' => $limit, 'processed' => count($results), 'remaining' => $remaining]);
            echo json_encode(['success' => true, 'processed' => count($results), 'remaining' => $remaining, 'results' => $results]);
            break;

        case 'set_plan_override':
            handleSetPlanOverride($input);
            break;

        case 'set_country':
            handleSetCountry($input);
            break;

        default:
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Invalid action']);
    }
}

/**
 * Set a user's authoritative account classification and lab-creation approval.
 * Super-user only; any change is written to users.organization_type,
 * users.organization_type_other, and users.lab_practice_creation_approved.
 */
function handleSetUserClassification(array $input): void {
    global $pdo;

    $userId = (int)($input['user_id'] ?? 0);
    $organizationType = $input['organization_type'] ?? null;
    $organizationTypeOther = $input['organization_type_other'] ?? null;
    $approved = $input['lab_practice_creation_approved'] ?? null;

    if (!$userId) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'user_id is required']);
        return;
    }

    $validTypes = ['dental_practice', 'dso', 'lab', 'other', null];
    if ($organizationType !== null && !in_array($organizationType, $validTypes, true)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Invalid organization_type']);
        return;
    }

    requireAccountClassificationSchema($pdo);

    try {
        $stmt = $pdo->prepare("
            UPDATE users
            SET organization_type = :organization_type,
                organization_type_other = :organization_type_other,
                lab_practice_creation_approved = :lab_practice_creation_approved
            WHERE id = :user_id
        ");
        $stmt->execute([
            'organization_type' => $organizationType,
            'organization_type_other' => $organizationTypeOther,
            'lab_practice_creation_approved' => ($approved === true || $approved === 1 || $approved === '1') ? 1 : 0,
            'user_id' => $userId,
        ]);

        logAdminAction('set_user_classification', [
            'user_id' => $userId,
            'organization_type' => $organizationType,
            'lab_practice_creation_approved' => $approved,
        ]);

        echo json_encode(['success' => true, 'message' => 'User classification updated']);
    } catch (PDOException $e) {
        error_log('[admin-practices] Error setting user classification: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'Unable to update user classification']);
    }
}

/**
 * Set or clear an administrative plan override for a practice's subscription
 * owner (see api/plan-overrides.php).
 *
 * An override changes the organization's EFFECTIVE plan for entitlement
 * purposes only. It is not a Stripe operation: it never creates charges,
 * changes invoices, modifies the subscriptions row, or alters the billing
 * cycle. plan='' removes the override and returns the organization to its
 * purchased plan.
 *
 * Downgrade safety: an override never deletes data. Lowering the effective
 * plan only narrows feature entitlement; existing practices, users, cases,
 * and files are preserved, and the existing over-limit rule already blocks
 * creating additional owned practices beyond the new plan's allowance.
 *
 * CSRF and super-user authorization are enforced by handlePostRequest before
 * this runs; every change is written to admin_audit_log with the acting
 * admin, the billing owner, the previous and new override, the reason, and
 * the affected practices.
 */
function handleSetPlanOverride(array $input): void {
    global $pdo;

    $practiceId = $input['practice_id'] ?? null;
    $plan = $input['plan'] ?? null; // ''|null clears the override
    $reason = trim((string)($input['reason'] ?? ''));

    if (!$practiceId || !is_numeric($practiceId)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Practice ID is required']);
        return;
    }

    $clearing = ($plan === null || $plan === '');
    if (!$clearing && (!is_string($plan) || !isKnownPlan($plan))) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Plan must be operate, control, or scale']);
        return;
    }

    if (mb_strlen($reason) > 1000) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Reason is too long (1000 characters max)']);
        return;
    }

    if (!$pdo) {
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'Database connection unavailable']);
        return;
    }

    $ownerUserId = getSubscriptionOwnerUserId($pdo, (int)$practiceId);
    if (!$ownerUserId) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Could not resolve a valid subscription owner for this practice']);
        return;
    }

    $ownerStmt = $pdo->prepare("SELECT id, email, first_name, last_name FROM users WHERE id = ? LIMIT 1");
    $ownerStmt->execute([$ownerUserId]);
    $ownerUser = $ownerStmt->fetch(PDO::FETCH_ASSOC);
    if (!$ownerUser) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Could not resolve a valid subscription owner for this practice']);
        return;
    }

    $previousOverride = getPlanOverrideForOwner($pdo, $ownerUserId);

    // No-op guard: clearing when nothing is set, or setting the value already
    // in effect. Still succeeds (idempotent) but reports no change.
    if ((!$clearing && $previousOverride === $plan) || ($clearing && $previousOverride === null)) {
        $subscription = getSubscriptionForOwner($pdo, $ownerUserId);
        $purchasedPlan = ($subscription && !empty($subscription['plan']) && isKnownPlan((string)$subscription['plan']))
            ? (string)$subscription['plan'] : null;
        echo json_encode([
            'success' => true,
            'changed' => false,
            'message' => $clearing ? 'No plan override is active for this organization' : 'The override already matches this plan',
            'purchased_plan' => $purchasedPlan,
            'plan_override' => $previousOverride,
            'effective_plan' => getEffectivePlanForOwner($pdo, $ownerUserId, $purchasedPlan),
        ]);
        return;
    }

    try {
        setPlanOverrideForOwner(
            $pdo,
            $ownerUserId,
            $clearing ? null : $plan,
            (int)($_SESSION['db_user_id'] ?? 0),
            $_SESSION['user_email'] ?? '',
            $reason
        );
    } catch (Throwable $e) {
        error_log('[admin-practices] Error setting plan override: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'Failed to save the plan override']);
        return;
    }

    $affectedPractices = loadAffectedPracticesForOwner($pdo, $ownerUserId);
    $subscription = getSubscriptionForOwner($pdo, $ownerUserId);
    $purchasedPlan = ($subscription && !empty($subscription['plan']) && isKnownPlan((string)$subscription['plan']))
        ? (string)$subscription['plan'] : null;
    $effectivePlan = getEffectivePlanForOwner($pdo, $ownerUserId, $purchasedPlan);
    $displaySub = buildSubscriptionInfo($subscription ?: [], $ownerUser, count($affectedPractices), $clearing ? null : $plan);

    logAdminAction($clearing ? 'plan_override_removed' : 'plan_override_changed', [
        'practice_id' => (int)$practiceId,
        'billing_owner_user_id' => $ownerUserId,
        'billing_owner_email' => $ownerUser['email'] ?? null,
        'previous_override' => $previousOverride,
        'new_override' => $clearing ? null : $plan,
        'purchased_plan' => $purchasedPlan,
        'effective_plan' => $effectivePlan,
        'reason' => $reason !== '' ? $reason : null,
        'affected_practices' => $affectedPractices,
        'affected_practice_ids' => array_column($affectedPractices, 'id'),
        'note' => 'Administrative entitlement override only - no Stripe subscription, invoice, or charge was created or modified.',
    ]);

    echo json_encode([
        'success' => true,
        'changed' => true,
        'message' => $clearing
            ? 'Plan override removed - the organization now uses its purchased plan'
            : 'Effective plan set to ' . getPlanDisplayName($plan) . ' for ' . count($affectedPractices) . ' practice(s). No billing change was made.',
        'purchased_plan' => $purchasedPlan,
        'purchased_plan_display' => $purchasedPlan ? getPlanDisplayName($purchasedPlan) : '—',
        'plan_override' => $clearing ? null : $plan,
        'effective_plan' => $effectivePlan,
        'effective_plan_display' => getPlanDisplayName($effectivePlan),
        'subscription' => $displaySub,
        'affected_practices' => $affectedPractices,
    ]);
}

/**
 * Set or clear a practice's ISO 3166-1 alpha-2 country code.
 * Super-user only (enforced by the file-level gate + CSRF + terms above);
 * used to record or correct an international practice. NULL when the
 * submitted value is empty or not a recognized code is rejected; empty
 * string clears the stored code.
 */
function handleSetCountry(array $input): void {
    global $pdo;

    $practiceId = $input['practice_id'] ?? null;
    $raw = $input['country_code'] ?? '';

    if (!$practiceId || !is_numeric($practiceId)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Practice ID is required']);
        return;
    }

    $clearing = ($raw === null || $raw === '');
    $code = $clearing ? null : countryNormalize($raw);
    if (!$clearing && $code === null) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Country must be a valid ISO 3166-1 alpha-2 code or country name']);
        return;
    }

    if (!$pdo) {
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'Database connection unavailable']);
        return;
    }

    try {
        $stmt = $pdo->prepare("SELECT id, practice_name, legal_name, country_code FROM practices WHERE id = ? LIMIT 1");
        $stmt->execute([(int)$practiceId]);
        $practice = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$practice) {
            http_response_code(404);
            echo json_encode(['success' => false, 'message' => 'Practice not found']);
            return;
        }

        $previous = $practice['country_code'] ?? null;
        if ((string)$previous === (string)($code ?? '')) {
            echo json_encode([
                'success' => true,
                'changed' => false,
                'message' => 'Country is already set to ' . (countryName($code) ?? 'unset'),
                'country_code' => $code,
                'country_name' => countryName($code),
            ]);
            return;
        }

        $pdo->prepare("UPDATE practices SET country_code = ? WHERE id = ?")
            ->execute([$code, (int)$practiceId]);

        logAdminAction($clearing ? 'country_cleared' : 'country_changed', [
            'practice_id' => (int)$practiceId,
            'practice_name' => $practice['practice_name'],
            'previous_country' => $previous,
            'new_country' => $code,
        ]);

        echo json_encode([
            'success' => true,
            'changed' => true,
            'message' => $clearing
                ? 'Country cleared'
                : 'Country set to ' . (countryName($code) ?? $code),
            'country_code' => $code,
            'country_name' => countryName($code),
        ]);
    } catch (PDOException $e) {
        error_log('[admin-practices] Error setting country: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'Failed to save the country']);
    }
}

/**
 * Load all practices owned by a subscription owner.
 *
 * @return array List of [id, name] practice records.
 */
function loadAffectedPracticesForOwner(PDO $pdo, int $ownerUserId): array {
    $stmt = $pdo->prepare("
        SELECT p.id, p.practice_name, p.legal_name, p.display_name
        FROM practice_users pu
        JOIN practices p ON p.id = pu.practice_id
        WHERE pu.user_id = ? AND pu.is_owner = 1
        ORDER BY p.practice_name, p.id
    ");
    $stmt->execute([$ownerUserId]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as &$row) {
        $row['name'] = $row['practice_name'] ?: ($row['legal_name'] ?: ($row['display_name'] ?: 'Unnamed'));
        unset($row['practice_name'], $row['legal_name'], $row['display_name']);
    }
    unset($row);
    return $rows;
}

/**
 * Resolve or create the authoritative owner-level subscriptions row.
 *
 * If a row already exists, it is returned unchanged unless it lacks a trial end
 * date and a legacy practice row contains a later one (backfill without
 * replacing later authoritative data). If no row exists, a new one is created
 * from the latest legacy trial data for this owner.
 *
 * This must be called inside a transaction so the SELECT ... FOR UPDATE lock
 * protects against duplicate inserts.
 */
function resolveOrBackfillSubscriptionForOwner(PDO $pdo, int $ownerUserId): ?array {
    // Latest legacy trial data among all practices owned by this owner.
    $legacyStmt = $pdo->prepare("
        SELECT p.trial_ends_at,
               p.subscription_status,
               p.billing_interval,
               p.current_period_ends_at,
               p.stripe_customer_id,
               p.stripe_subscription_id,
               p.cancel_at_period_end
        FROM practice_users pu
        JOIN practices p ON p.id = pu.practice_id
        WHERE pu.user_id = :owner_user_id
          AND pu.is_owner = 1
          AND p.trial_ends_at IS NOT NULL
        ORDER BY p.trial_ends_at DESC
        LIMIT 1
    ");
    $legacyStmt->execute(['owner_user_id' => $ownerUserId]);
    $legacy = $legacyStmt->fetch(PDO::FETCH_ASSOC);

    // Lock the owner row (or confirm it does not exist) for the transaction.
    $subStmt = $pdo->prepare("
        SELECT id, owner_user_id, plan, billing_interval, status, trial_ends_at,
               current_period_ends_at, cancel_at_period_end, stripe_customer_id,
               stripe_subscription_id, subscription_updated_at
        FROM subscriptions
        WHERE owner_user_id = :owner_user_id
        FOR UPDATE
    ");
    $subStmt->execute(['owner_user_id' => $ownerUserId]);
    $sub = $subStmt->fetch(PDO::FETCH_ASSOC);

    if (!empty($sub) && !empty($sub['trial_ends_at'])) {
        // Authoritative row with a trial end date already exists; never replace.
        return $sub;
    }

    if (empty($legacy) || empty($legacy['trial_ends_at'])) {
        return null;
    }

    $backfillEnd = $legacy['trial_ends_at'];
    $backfillStatus = $legacy['subscription_status'] ?: 'trialing';

    if (!empty($sub)) {
        // Row exists but has no usable trial end; backfill if the legacy end is
        // later than the existing one (or the existing one is null).
        $existingEnd = null;
        if (!empty($sub['trial_ends_at'])) {
            try {
                $existingEnd = new DateTimeImmutable($sub['trial_ends_at'], new DateTimeZone('UTC'));
            } catch (Throwable $e) {
                $existingEnd = null;
            }
        }
        try {
            $legacyEnd = new DateTimeImmutable($backfillEnd, new DateTimeZone('UTC'));
        } catch (Throwable $e) {
            return null;
        }
        $shouldUpdate = ($existingEnd === null) || ($existingEnd < $legacyEnd);

        if ($shouldUpdate) {
            $updateStmt = $pdo->prepare("
                UPDATE subscriptions
                SET trial_ends_at = :trial_ends_at,
                    status = COALESCE(status, :status),
                    billing_interval = COALESCE(billing_interval, :billing_interval),
                    current_period_ends_at = COALESCE(current_period_ends_at, :current_period_ends_at),
                    stripe_customer_id = COALESCE(stripe_customer_id, :stripe_customer_id),
                    stripe_subscription_id = COALESCE(stripe_subscription_id, :stripe_subscription_id),
                    cancel_at_period_end = COALESCE(cancel_at_period_end, :cancel_at_period_end),
                    subscription_updated_at = UTC_TIMESTAMP()
                WHERE owner_user_id = :owner_user_id
            ");
            $updateStmt->execute([
                'trial_ends_at' => $backfillEnd,
                'status' => $backfillStatus,
                'billing_interval' => $legacy['billing_interval'] ?? null,
                'current_period_ends_at' => $legacy['current_period_ends_at'] ?? null,
                'stripe_customer_id' => $legacy['stripe_customer_id'] ?? null,
                'stripe_subscription_id' => $legacy['stripe_subscription_id'] ?? null,
                'cancel_at_period_end' => $legacy['cancel_at_period_end'] ?? 0,
                'owner_user_id' => $ownerUserId,
            ]);
        }

        $subStmt->execute(['owner_user_id' => $ownerUserId]);
        return $subStmt->fetch(PDO::FETCH_ASSOC);
    }

    // No row and no duplicate is possible because of the FOR UPDATE read above.
    $insertStmt = $pdo->prepare("
        INSERT INTO subscriptions (
            owner_user_id, status, trial_ends_at, billing_interval, current_period_ends_at,
            stripe_customer_id, stripe_subscription_id, cancel_at_period_end, subscription_updated_at
        ) VALUES (
            :owner_user_id, :status, :trial_ends_at, :billing_interval, :current_period_ends_at,
            :stripe_customer_id, :stripe_subscription_id, :cancel_at_period_end, UTC_TIMESTAMP()
        )
        ON DUPLICATE KEY UPDATE id = id
    ");
    $insertStmt->execute([
        'owner_user_id' => $ownerUserId,
        'status' => $backfillStatus,
        'trial_ends_at' => $backfillEnd,
        'billing_interval' => $legacy['billing_interval'] ?? null,
        'current_period_ends_at' => $legacy['current_period_ends_at'] ?? null,
        'stripe_customer_id' => $legacy['stripe_customer_id'] ?? null,
        'stripe_subscription_id' => $legacy['stripe_subscription_id'] ?? null,
        'cancel_at_period_end' => $legacy['cancel_at_period_end'] ?? 0,
    ]);

    $subStmt->execute(['owner_user_id' => $ownerUserId]);
    return $subStmt->fetch(PDO::FETCH_ASSOC);
}

/**
 * Validate that the resolved subscription is in an active trial state.
 *
 * @return string|null Error message, or null if the trial can be extended.
 */
function getTrialExtensionError(array $sub): ?string {
    $trialEndsAt = $sub['trial_ends_at'] ?? null;
    if (empty($trialEndsAt)) {
        return 'This practice is not currently on a trial';
    }

    try {
        $today = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->setTime(0, 0, 0);
        $end = (new DateTimeImmutable($trialEndsAt, new DateTimeZone('UTC')))->setTime(0, 0, 0);
        if ($end < $today) {
            return 'This trial has already expired and cannot be extended';
        }
    } catch (Throwable $e) {
        return 'Could not parse existing trial end date';
    }

    $status = $sub['status'] ?? null;
    $stripeSubscriptionId = $sub['stripe_subscription_id'] ?? null;

    // A Stripe subscription that is not explicitly trialing means the account
    // has converted to a paid subscription or is in a terminal state.
    if (!empty($stripeSubscriptionId) && $status !== 'trialing') {
        return 'This practice is already on a paid subscription and cannot have its trial extended';
    }

    // Only 'trialing' or no status (legacy backfill) can represent an active
    // trial. Any other explicit status is not a trial.
    if (!empty($status) && $status !== 'trialing') {
        return 'This practice is not currently on an active trial';
    }

    return null;
}

/**
 * Extend the DentaTrak trial for a practice's subscription owner.
 *
 * Authorization is already enforced by the caller. This action requires a valid
 * CSRF token, validates the extension length server-side (1-24 calendar months),
 * resolves all practices affected by the owner's subscription, backfills an
 * authoritative subscriptions row from legacy practice data when needed, updates
 * the trial end in a transaction, optionally emails the owner, and writes an
 * admin audit log entry.
 */
function handleExtendTrial(array $input): void {
    global $pdo;

    // CSRF is validated by handlePostRequest before this function is called.

    $practiceId = $input['practice_id'] ?? null;
    $extensionMonths = $input['extension_months'] ?? null;
    $sendEmail = !empty($input['send_email']);

    if (!$practiceId || !is_numeric($practiceId)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Practice ID is required']);
        return;
    }

    $practiceId = (int)$practiceId;

    if (!is_int($extensionMonths) && !is_numeric($extensionMonths)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Extension length is required']);
        return;
    }

    $extensionMonths = (int)$extensionMonths;
    if ($extensionMonths < 1 || $extensionMonths > 24) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Extension length must be between 1 and 24 months']);
        return;
    }

    if (!$pdo) {
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'Database connection unavailable']);
        return;
    }

    $ownerUserId = getSubscriptionOwnerUserId($pdo, $practiceId);
    if (!$ownerUserId) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Could not resolve a valid subscription owner for this practice']);
        return;
    }

    $ownerStmt = $pdo->prepare("SELECT id, email, first_name, last_name, locale FROM users WHERE id = ? LIMIT 1");
    $ownerStmt->execute([$ownerUserId]);
    $ownerUser = $ownerStmt->fetch(PDO::FETCH_ASSOC);

    if (!$ownerUser) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Could not resolve a valid subscription owner for this practice']);
        return;
    }

    // Resolve all practices affected by this owner's subscription. This is used
    // in the confirmation, the audit log, and the client-side refresh.
    $affectedPractices = loadAffectedPracticesForOwner($pdo, $ownerUserId);

    try {
        $pdo->beginTransaction();

        $sub = resolveOrBackfillSubscriptionForOwner($pdo, $ownerUserId);

        if (empty($sub)) {
            $pdo->rollBack();
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'This practice has no active trial or legacy trial data to extend']);
            return;
        }

        $extensionError = getTrialExtensionError($sub);
        if ($extensionError) {
            $pdo->rollBack();
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => $extensionError]);
            return;
        }

        $oldEnd = new DateTimeImmutable($sub['trial_ends_at'], new DateTimeZone('UTC'));
        $newEnd = addCalendarMonths($oldEnd, $extensionMonths);
        $newEndFormatted = $newEnd->format('Y-m-d H:i:s');
        $previousEndFormatted = $sub['trial_ends_at'];

        $updateStmt = $pdo->prepare("
            UPDATE subscriptions
            SET trial_ends_at = :trial_ends_at,
                status = COALESCE(status, 'trialing'),
                subscription_updated_at = UTC_TIMESTAMP()
            WHERE owner_user_id = :owner_user_id
              AND (status IS NULL OR status = 'trialing')
        ");
        $updateStmt->execute([
            'trial_ends_at' => $newEndFormatted,
            'owner_user_id' => $ownerUserId,
        ]);

        if ($updateStmt->rowCount() === 0) {
            $pdo->rollBack();
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'This practice is not currently on an active trial']);
            return;
        }

        $pdo->commit();
    } catch (PDOException $e) {
        $pdo->rollBack();
        error_log('[admin-practices] Error extending trial: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'Failed to extend trial due to a database error']);
        return;
    }

    // Re-fetch the updated subscription row and all affected practice counts.
    $updatedSub = getSubscriptionForOwner($pdo, $ownerUserId);
    $displaySub = buildSubscriptionInfo($updatedSub ?: [], $ownerUser, count($affectedPractices));

    $emailResultState = 'not_requested';
    $emailResult = ['success' => false, 'provider' => null, 'error' => null];
    $emailMessage = null;

    if ($sendEmail) {
        $emailResult = sendTrialExtensionEmail(
            $pdo,
            (int)($_SESSION['db_user_id'] ?? 0),
            $_SESSION['user_email'] ?? '',
            $practiceId,
            (int)$ownerUser['id'],
            $ownerUser,
            $extensionMonths,
            $newEndFormatted
        );

        if ($emailResult['success']) {
            $emailResultState = 'sent';
        } else {
            $emailResultState = 'failed';
            $emailMessage = $emailResult['error'] ?? 'The notification email could not be sent.';
        }
    }

    $affectedPracticeNames = array_column($affectedPractices, 'name');

    $successMessage = buildTrialExtensionMessage(
        $extensionMonths,
        $affectedPracticeNames,
        $emailResultState,
        $emailMessage
    );

    logAdminAction('trial_extended', [
        'practice_id' => $practiceId,
        'affected_practices' => $affectedPractices,
        'affected_practice_names' => $affectedPracticeNames,
        'owner_user_id' => $ownerUserId,
        'previous_trial_ends_at' => $previousEndFormatted,
        'new_trial_ends_at' => $newEndFormatted,
        'extension_months' => $extensionMonths,
        'email_result' => $emailResultState,
        'email_provider' => $emailResult['provider'] ?? null,
        'email_error' => $emailMessage,
    ]);

    echo json_encode([
        'success' => true,
        'message' => $successMessage,
        'subscription' => $displaySub,
        'affected_practices' => $affectedPractices,
        'affected_practice_ids' => array_column($affectedPractices, 'id'),
        'email_result' => $emailResultState,
        'email_message' => $emailMessage,
    ]);
}

/**
 * Build a user-visible success message that makes clear whether one or many
 * practices were affected and whether the email succeeded.
 */
function buildTrialExtensionMessage(int $extensionMonths, array $names, string $emailResult, ?string $emailError): string {
    $monthLabel = $extensionMonths === 1 ? 'month' : 'months';
    $base = 'Trial extended by ' . $extensionMonths . ' ' . $monthLabel;

    if (count($names) === 1) {
        $base .= ' for ' . $names[0];
    } else {
        $base .= ' for ' . count($names) . ' practices using this subscription: ' . implode(', ', $names);
    }

    if ($emailResult === 'sent') {
        $base .= '. Notification email sent.';
    } elseif ($emailResult === 'failed') {
        $base .= '. The trial was extended, but the notification email could not be sent. The trial extension has still been applied.';
    }

    return $base;
}

/**
 * Send a trial extension notification to the subscription owner.
 *
 * This uses the existing sendAppEmail infrastructure. It does not roll back the
 * trial extension on email failure, but returns a safe failure message so the
 * caller can report it without exposing mail-system details to the browser.
 * Technical failures are written to the server error log.
 *
 * @return array { success: bool, provider: ?string, error: ?string }
 */
function sendTrialExtensionEmail(
    PDO $pdo,
    int $adminUserId,
    string $adminEmail,
    int $practiceId,
    int $recipientUserId,
    array $owner,
    int $extensionMonths,
    string $newTrialEndsAt
): array {
    global $appConfig;

    $toEmail = $owner['email'] ?? '';
    if (!$toEmail) {
        return ['success' => false, 'provider' => null, 'error' => 'No recipient email address for subscription owner'];
    }

    $firstName = trim($owner['first_name'] ?? '');
    $supportEmail = $appConfig['support_email'] ?? 'support@dentatrak.com';

    try {
        $newEnd = new DateTimeImmutable($newTrialEndsAt, new DateTimeZone('UTC'));
        $newEndDate = $newEnd->format('M j, Y');
    } catch (Throwable $e) {
        $newEndDate = $newTrialEndsAt;
    }

    $monthLabel = $extensionMonths === 1
        ? t('admin_practices.month_singular')
        : t('admin_practices.month_plural');

    $greeting = t('admin_practices.email_trial_extended_greeting', ['name' => $firstName ?: 'there']);

    $html = '<!DOCTYPE html><html><body>';
    $html .= '<p>' . escapeHtmlEmail($greeting) . '</p>';
    $html .= '<p>' . escapeHtmlEmail(t('admin_practices.email_trial_extended_body_1', ['months' => $extensionMonths . ' ' . $monthLabel])) . '</p>';
    $html .= '<p>' . escapeHtmlEmail(t('admin_practices.email_trial_extended_body_2', ['date' => $newEndDate])) . '</p>';
    $html .= '<p>' . escapeHtmlEmail(t('admin_practices.email_trial_extended_body_3')) . '</p>';
    $html .= '<p>' . escapeHtmlEmail(t('admin_practices.email_trial_extended_closing')) . '<br>' . escapeHtmlEmail(t('admin_practices.email_trial_extended_team')) . '</p>';
    $html .= '</body></html>';

    $text = $greeting . "\n\n" .
        t('admin_practices.email_trial_extended_body_1', ['months' => $extensionMonths . ' ' . $monthLabel]) . "\n\n" .
        t('admin_practices.email_trial_extended_body_2', ['date' => $newEndDate]) . "\n\n" .
        t('admin_practices.email_trial_extended_body_3') . "\n\n" .
        t('admin_practices.email_trial_extended_closing') . "\n" .
        t('admin_practices.email_trial_extended_team');

    $subject = t('admin_practices.email_trial_extended_subject');

    $result = sendAppEmail($toEmail, $subject, $html, $text, $supportEmail);

    $success = !empty($result['success']);
    $provider = $result['provider'] ?? null;
    $technicalError = $result['error'] ?? null;

    if (!$success && $technicalError) {
        error_log('[admin-practices] Trial extension email failed for ' . $toEmail . ': ' . $technicalError);
    }

    logAdminEmail(
        $adminUserId,
        $adminEmail,
        $recipientUserId,
        $toEmail,
        $practiceId,
        'trial_extended',
        $subject,
        $success,
        $provider,
        $technicalError
    );

    return [
        'success' => $success,
        'provider' => $provider,
        'error' => $success ? null : 'The notification email could not be sent. The trial extension has still been applied.',
    ];
}

function escapeHtmlEmail(string $text): string {
    return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
}

function getPracticeUsers($practiceId) {
    global $pdo;
    
    try {
        // Check which columns exist to build a compatible query
        $userColumns = $pdo->query("SHOW COLUMNS FROM users")->fetchAll(PDO::FETCH_COLUMN);
        $puColumns = $pdo->query("SHOW COLUMNS FROM practice_users")->fetchAll(PDO::FETCH_COLUMN);
        
        $hasLastLoginAt = in_array('last_login_at', $userColumns);
        $hasLastEnv = in_array('last_env_browser', $userColumns)
            && in_array('last_env_os', $userColumns)
            && in_array('last_env_seen_at', $userColumns);
        $hasIsOwner = in_array('is_owner', $puColumns);
        $hasIsActive = in_array('is_active', $userColumns);
        $hasEmailVerified = in_array('email_verified', $userColumns);
        $hasLimitedVisibility = in_array('limited_visibility', $puColumns);
        $hasCanViewAnalytics = in_array('can_view_analytics', $puColumns);
        $hasCanEditCases = in_array('can_edit_cases', $puColumns);
        $hasIsLab = in_array('is_lab', $puColumns);
        $hasInsightsVisits = in_array('practice_insights_viewed_at', $puColumns)
            && in_array('lab_insights_viewed_at', $puColumns);
        $hasIncomingScans = in_array('can_view_incoming_scans', $puColumns);
        $hasTotp = in_array('totp_enabled', $userColumns);
        $hasTimeoutPref = in_array('session_timeout_pref', $userColumns);
        $hasClassification = in_array('organization_type', $userColumns)
            && in_array('organization_type_other', $userColumns)
            && in_array('lab_practice_creation_approved', $userColumns);

        $lastLoginSelect = $hasLastLoginAt ? 'u.last_login_at as last_login' : 'NULL as last_login';
        $lastEnvSelect = $hasLastEnv
            ? 'u.last_env_browser, u.last_env_os, u.last_env_seen_at'
            : 'NULL as last_env_browser, NULL as last_env_os, NULL as last_env_seen_at';
        $isOwnerSelect = $hasIsOwner ? 'IFNULL(pu.is_owner, 0) as is_owner' : '0 as is_owner';
        $isActiveSelect = $hasIsActive ? 'IFNULL(u.is_active, 1) as is_active' : '1 as is_active';
        $emailVerifiedSelect = $hasEmailVerified ? 'IFNULL(u.email_verified, 0) as email_verified' : '1 as email_verified';
        $limitedVisibilitySelect = $hasLimitedVisibility ? 'IFNULL(pu.limited_visibility, 0) as limited_visibility' : '0 as limited_visibility';
        $canViewAnalyticsSelect = $hasCanViewAnalytics ? 'IFNULL(pu.can_view_analytics, 0) as can_view_analytics' : '0 as can_view_analytics';
        $canEditCasesSelect = $hasCanEditCases ? 'IFNULL(pu.can_edit_cases, 0) as can_edit_cases' : '0 as can_edit_cases';
        $isLabSelect = $hasIsLab ? 'IFNULL(pu.is_lab, 0) as is_lab' : '0 as is_lab';
        $insightsVisitsSelect = $hasInsightsVisits
            ? 'pu.practice_insights_viewed_at, pu.lab_insights_viewed_at'
            : 'NULL as practice_insights_viewed_at, NULL as lab_insights_viewed_at';
        $incomingScansSelect = $hasIncomingScans ? 'IFNULL(pu.can_view_incoming_scans, 0) as can_view_incoming_scans' : '0 as can_view_incoming_scans';
        $totpSelect = $hasTotp ? 'IFNULL(u.totp_enabled, 0) as totp_enabled' : '0 as totp_enabled';
        $timeoutPrefSelect = $hasTimeoutPref ? 'u.session_timeout_pref' : 'NULL as session_timeout_pref';
        $classificationSelect = $hasClassification
            ? 'u.organization_type, u.organization_type_other, IFNULL(u.lab_practice_creation_approved, 0) as lab_practice_creation_approved'
            : 'NULL as organization_type, NULL as organization_type_other, 0 as lab_practice_creation_approved';
        $orderBy = $hasIsOwner ? 'pu.is_owner DESC, pu.role, u.email' : 'pu.role, u.email';

        $sql = "
            SELECT
                u.id,
                u.email,
                IFNULL(u.first_name, '') as first_name,
                IFNULL(u.last_name, '') as last_name,
                u.created_at as user_created_at,
                $lastLoginSelect,
                $lastEnvSelect,
                IFNULL(pu.role, 'user') as role,
                $isOwnerSelect,
                $isActiveSelect,
                $emailVerifiedSelect,
                $limitedVisibilitySelect,
                $canViewAnalyticsSelect,
                $canEditCasesSelect,
                $isLabSelect,
                $insightsVisitsSelect,
                $incomingScansSelect,
                $totpSelect,
                $timeoutPrefSelect,
                $classificationSelect,
                pu.created_at as joined_at
            FROM practice_users pu
            JOIN users u ON pu.user_id = u.id
            WHERE pu.practice_id = ?
            ORDER BY $orderBy
        ";
        
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$practiceId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Insights visit columns are stored in UTC (written with
        // UTC_TIMESTAMP()); emit ISO 8601 values with an explicit +00:00
        // offset so the frontend never guesses a timezone.
        foreach ($rows as &$row) {
            foreach (['practice_insights_viewed_at', 'lab_insights_viewed_at'] as $col) {
                if (!empty($row[$col])) {
                    $row[$col] = gmdate('Y-m-d\TH:i:sP', strtotime($row[$col] . ' UTC'));
                } else {
                    $row[$col] = null;
                }
            }
        }
        unset($row);

        return $rows;
    } catch (PDOException $e) {
        error_log('[admin-practices] Error getting practice users: ' . $e->getMessage());
        return [];
    }
}

function permanentlyDeletePractice($practiceId) {
    global $pdo;
    
    if (!$pdo || !$practiceId) return false;
    
    try {
        $pdo->beginTransaction();
        
        // Delete in order of dependencies
        $pdo->prepare("DELETE FROM phi_access_log WHERE practice_id = ?")->execute([$practiceId]);
        $pdo->prepare("DELETE FROM case_activity_log WHERE case_id IN (SELECT id FROM cases_cache WHERE practice_id = ?)")->execute([$practiceId]);
        $pdo->prepare("DELETE FROM cases_cache WHERE practice_id = ?")->execute([$practiceId]);
        $pdo->prepare("DELETE FROM practice_users WHERE practice_id = ?")->execute([$practiceId]);
        $pdo->prepare("DELETE FROM practices WHERE id = ?")->execute([$practiceId]);
        
        $pdo->commit();
        return true;
    } catch (PDOException $e) {
        $pdo->rollBack();
        error_log('[admin-practices] Error deleting practice: ' . $e->getMessage());
        return false;
    }
}

function logAdminAction($action, $details = []) {
    global $pdo;
    static $schemaEnsured = false;
    
    try {
        // Ensure admin_audit_log table exists. Skip DDL inside an open
        // transaction - CREATE TABLE would implicitly commit it in MySQL.
        if (!$schemaEnsured && !$pdo->inTransaction()) {
            $pdo->exec("CREATE TABLE IF NOT EXISTS admin_audit_log (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            admin_user_id BIGINT UNSIGNED NOT NULL,
            admin_email VARCHAR(255),
            action VARCHAR(100) NOT NULL,
            details_json TEXT,
            ip_address VARCHAR(45),
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_admin_user_id (admin_user_id),
            INDEX idx_action (action),
            INDEX idx_created_at (created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            $schemaEnsured = true;
        }
        
        $stmt = $pdo->prepare("
            INSERT INTO admin_audit_log (admin_user_id, admin_email, action, details_json, ip_address)
            VALUES (?, ?, ?, ?, ?)
        ");
        $stmt->execute([
            $_SESSION['db_user_id'],
            $_SESSION['user_email'] ?? '',
            $action,
            json_encode($details),
            $_SERVER['REMOTE_ADDR'] ?? ''
        ]);
    } catch (PDOException $e) {
        error_log('[admin-practices] Error logging admin action: ' . $e->getMessage());
    }
}

/**
 * Hidden-practice helpers (ensureAdminHiddenPracticesSchema,
 * getAdminHiddenPracticeIds, hidePracticeForAdmin,
 * unhidePracticeForAdmin) live in api/admin-practice-scope.php, shared
 * with the Overview and Usage & Storage reporting endpoints.
 */

/**
 * Get assignment labels for the Settings tab.
 */
function getPracticeAssignmentLabelsForSettings($practiceId) {
    global $pdo;
    
    if (!$pdo || !$practiceId) {
        return [];
    }
    
    ensureLabDesignationColumns();
    
    try {
        $stmt = $pdo->prepare("SELECT label, is_lab FROM practice_assignment_labels WHERE practice_id = ? ORDER BY sort_order ASC, label ASC");
        $stmt->execute([$practiceId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log('[admin-practices] Error getting assignment labels: ' . $e->getMessage());
        return [];
    }
}

/**
 * Count practice members with two-factor authentication enabled.
 */
function getTwoFactorCountForPractice($practiceId) {
    global $pdo;

    if (!$pdo || !$practiceId) {
        return 0;
    }

    try {
        $columns = $pdo->query("SHOW COLUMNS FROM users LIKE 'totp_enabled'")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('totp_enabled', $columns)) {
            return 0;
        }

        $stmt = $pdo->prepare("SELECT COUNT(*) FROM users u JOIN practice_users pu ON u.id = pu.user_id WHERE pu.practice_id = ? AND pu.is_active = 1 AND u.totp_enabled = 1");
        $stmt->execute([$practiceId]);
        return (int)$stmt->fetchColumn();
    } catch (PDOException $e) {
        error_log('[admin-practices] Error checking 2FA status: ' . $e->getMessage());
        return 0;
    }
}

/**
 * Read the practice-wide 2FA requirement (practices.require_2fa). Mirrors
 * practiceRequires2FA() but stays defensive on pre-migration schemas.
 */
function getTwoFactorRequiredForPractice($practiceId) {
    global $pdo;

    if (!$pdo || !$practiceId) {
        return false;
    }

    try {
        if (function_exists('practiceRequires2FA')) {
            return (bool)practiceRequires2FA((int)$practiceId);
        }
        $check = $pdo->query("SHOW COLUMNS FROM practices LIKE 'require_2fa'");
        if ($check && $check->rowCount() > 0) {
            $stmt = $pdo->prepare("SELECT require_2fa FROM practices WHERE id = ?");
            $stmt->execute([$practiceId]);
            return (bool)$stmt->fetchColumn();
        }
    } catch (PDOException $e) {
        error_log('[admin-practices] Error reading 2FA policy: ' . $e->getMessage());
    }
    return false;
}

/**
 * Get read-only Settings payload for the practice.
 */
function getPracticeSettings($practiceId) {
    global $pdo;
    
    // Display & Behavior settings are practice-wide (practices row). The
    // same helper feeds the in-app Settings UI and all consumers, so
    // DevTools shows exactly what members experience.
    $preferences = getPracticeDisplaySettings($pdo, (int)$practiceId);
    // Use the practice's saved workflow-column configuration so custom and
    // renamed columns are included, in the configured board order.
    $workflowLabels = getResolvedWorkflowStageLabelsForPractice($practiceId);
    $users = getPracticeUsers($practiceId);
    $labels = getPracticeAssignmentLabelsForSettings($practiceId);
    $twoFactorCount = getTwoFactorCountForPractice($practiceId);
    $twoFactorRequired = getTwoFactorRequiredForPractice($practiceId);

    // Practice identity fields (same columns the customer-facing Practice
    // section edits: display_name and default_locale).
    $displayName = '';
    $defaultLocale = 'en-US';
    try {
        $identityStmt = $pdo->prepare("SELECT * FROM practices WHERE id = ?");
        $identityStmt->execute([$practiceId]);
        $identity = $identityStmt->fetch(PDO::FETCH_ASSOC) ?: [];
        if ($identity) {
            $displayName = (string)($identity['display_name'] ?? '');
            if (!empty($identity['default_locale'])) {
                $defaultLocale = $identity['default_locale'];
            }
        }
    } catch (PDOException $e) {
        error_log('[admin-practices] Error reading practice identity: ' . $e->getMessage());
    }

    // Enabled locales for the Default Language select - same source and
    // ordering as the customer Settings dropdown.
    $supportedLocales = [];
    foreach (getSupportedLocales() as $code => $meta) {
        if (!empty($meta['enabled'])) {
            $supportedLocales[] = [
                'value' => $code,
                'nativeName' => $meta['nativeName'] ?? $meta['name'] ?? $code,
            ];
        }
    }

    $deliveredHideDays = (int)$preferences['delivered_hide_days'];
    $autoArchive = $deliveredHideDays > 0;

    $allowArchiving = (bool)$preferences['allow_card_delete'];
    $archiveAfterDays = $autoArchive ? $deliveredHideDays : 0;

    // Practice-level Case Review Tracking flag (practices table, not
    // user_preferences) - same source the main Settings UI reads.
    $caseReviewTrackingEnabled = false;
    try {
        $crCheck = $pdo->query("SHOW COLUMNS FROM practices LIKE 'case_review_tracking_enabled'");
        if ($crCheck && $crCheck->rowCount() > 0) {
            $crStmt = $pdo->prepare("SELECT case_review_tracking_enabled FROM practices WHERE id = ?");
            $crStmt->execute([$practiceId]);
            $caseReviewTrackingEnabled = (bool)$crStmt->fetchColumn();
        }
    } catch (PDOException $e) {
        error_log('[admin-practices] Error reading case review tracking: ' . $e->getMessage());
    }

    // Practice-level Lab acknowledgment flag (practices table) - same
    // source the main Settings UI reads.
    $labAcknowledgmentEnabled = false;
    try {
        $laCheck = $pdo->query("SHOW COLUMNS FROM practices LIKE 'lab_acknowledgment_enabled'");
        if ($laCheck && $laCheck->rowCount() > 0) {
            $laStmt = $pdo->prepare("SELECT lab_acknowledgment_enabled FROM practices WHERE id = ?");
            $laStmt->execute([$practiceId]);
            $labAcknowledgmentEnabled = (bool)$laStmt->fetchColumn();
        }
    } catch (PDOException $e) {
        error_log('[admin-practices] Error reading lab acknowledgment flag: ' . $e->getMessage());
    }

    // Practice-level Google Drive backup flag (practices.google_drive_backup_enabled
    // is the authoritative column - the legacy per-user google_drive_backup
    // preference is no longer read).
    $googleDriveBackupEnabled = false;
    try {
        $gdCheck = $pdo->query("SHOW COLUMNS FROM practices LIKE 'google_drive_backup_enabled'");
        if ($gdCheck && $gdCheck->rowCount() > 0) {
            $gdStmt = $pdo->prepare("SELECT google_drive_backup_enabled FROM practices WHERE id = ?");
            $gdStmt->execute([$practiceId]);
            $googleDriveBackupEnabled = (bool)$gdStmt->fetchColumn();
        }
    } catch (PDOException $e) {
        error_log('[admin-practices] Error reading google_drive_backup_enabled: ' . $e->getMessage());
    }

    // Practice-level FABG pilot flag (practices table, guarded for
    // pre-migration schemas).
    $fabgPilot = false;
    try {
        $fabgCheck = $pdo->query("SHOW COLUMNS FROM practices LIKE 'fabg_pilot'");
        if ($fabgCheck && $fabgCheck->rowCount() > 0) {
            $fabgStmt = $pdo->prepare("SELECT fabg_pilot FROM practices WHERE id = ?");
            $fabgStmt->execute([$practiceId]);
            $fabgPilot = (bool)$fabgStmt->fetchColumn();
        }
    } catch (PDOException $e) {
        error_log('[admin-practices] Error reading FABG pilot flag: ' . $e->getMessage());
    }

    $userList = [];
    foreach ($users as $u) {
        $isOwner = !empty($u['is_owner']);
        $isAdmin = $isOwner || (($u['role'] ?? '') === 'admin');
        $userList[] = [
            'id' => (int)($u['id'] ?? 0),
            'name' => trim(($u['first_name'] ?? '') . ' ' . ($u['last_name'] ?? '')) ?: ($u['email'] ?? ''),
            'email' => $u['email'] ?? '',
            'role' => $isOwner ? 'Owner' : 'User',
            'admin' => $isAdmin,
            'assigned_only' => !$isOwner && !empty($u['limited_visibility']),
            'insights' => $isOwner || !empty($u['can_view_analytics']),
            'edit_cases' => $isOwner || !empty($u['can_edit_cases']),
            'incoming_scans' => $isAdmin || !empty($u['can_view_incoming_scans']),
            'lab' => !empty($u['is_lab']),
            'active' => !empty($u['is_active'])
        ];
    }
    
    $labelList = [];
    foreach ($labels as $l) {
        $labelList[] = [
            'label' => $l['label'],
            'is_lab' => (bool)$l['is_lab']
        ];
    }
    
    // Read-only visibility into meaningful persisted practice configuration
    // that is not currently editable in super-admin. Values mirror the
    // customer-facing Settings modal sources; omission from this map never
    // implies mutation support.
    [$timeoutDefault, $timeoutCustomize, $timeoutMax] = SessionTimeoutPolicy::practicePolicy($pdo, (int)$practiceId);
    $rawTimeout = [
        'default' => isset($identity['session_timeout_default']) ? (int)$identity['session_timeout_default'] : null,
        'customize' => array_key_exists('session_timeout_customize', $identity) ? !empty($identity['session_timeout_customize']) : null,
        'max' => isset($identity['session_timeout_max']) ? (int)$identity['session_timeout_max'] : null,
    ];
    $sessionPolicy = [
        'default' => $timeoutDefault,
        'customize' => $timeoutCustomize,
        'max' => $timeoutMax,
        'options' => SessionTimeoutPolicy::OPTIONS,
        'configured' => [
            'default' => SessionTimeoutPolicy::isValidOption((int)($rawTimeout['default'] ?? 0)),
            'customize' => $rawTimeout['customize'] !== null,
            'max' => SessionTimeoutPolicy::isValidOption((int)($rawTimeout['max'] ?? 0)),
        ],
    ];

    $assignmentDetailed = [];
    try {
        $labelStmt = $pdo->prepare("SELECT id, label, sort_order, is_lab FROM practice_assignment_labels WHERE practice_id = ? ORDER BY sort_order ASC, label ASC");
        $labelStmt->execute([(int)$practiceId]);
        $assignmentDetailed = $labelStmt->fetchAll(PDO::FETCH_ASSOC);
        $labelIds = array_map(fn($r) => (int)$r['id'], $assignmentDetailed);
        $recipientMap = [];
        if ($labelIds && apmTableExists($pdo, 'practice_assignment_label_recipients')) {
            $ph = implode(',', array_fill(0, count($labelIds), '?'));
            $rStmt = $pdo->prepare("SELECT label_id, user_id FROM practice_assignment_label_recipients WHERE practice_id = ? AND label_id IN ($ph)");
            $rStmt->execute(array_merge([(int)$practiceId], $labelIds));
            foreach ($rStmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $recipientMap[(int)$r['label_id']][] = (int)$r['user_id'];
            }
        }
        foreach ($assignmentDetailed as &$labelRow) {
            $labelRow['is_lab'] = !empty($labelRow['is_lab']);
            $labelRow['recipients'] = $recipientMap[(int)$labelRow['id']] ?? [];
        }
        unset($labelRow);
    } catch (Throwable $e) {
        $assignmentDetailed = [];
    }

    return [
        'case_management' => [
            'allow_archiving_individual_cases' => $allowArchiving,
            'auto_archive_delivered_cases' => $autoArchive,
            'archive_delivered_cases_after_days' => $archiveAfterDays,
            'delivered_hide_days' => $deliveredHideDays
        ],
        'due_date_highlighting' => [
            'highlight_past_due' => (bool)$preferences['highlight_past_due'],
            'past_due_days' => (int)$preferences['past_due_days'],
            'highlight_coming_due' => (bool)$preferences['highlight_coming_due'],
            'coming_due_days' => (int)$preferences['coming_due_days'],
            'highlight_appointment_risk' => (bool)$preferences['highlight_appointment_risk'],
            'appointment_risk_days' => (int)$preferences['appointment_risk_days']
        ],
        'show_case_history_tab' => (bool)$preferences['show_case_history_tab'],
        'case_review_tracking_enabled' => $caseReviewTrackingEnabled,
        'lab_acknowledgment_enabled' => $labAcknowledgmentEnabled,
        'fabg_pilot' => $fabgPilot,
        'google_drive_backup' => $googleDriveBackupEnabled,
        'workflow_stages' => $workflowLabels,
        'workflow_columns' => buildWorkflowColumnsSnapshot((int)$practiceId),
        'session_policy' => $sessionPolicy,
        'users' => $userList,
        'assignment_labels' => $labelList,
        'assignment_labels_detailed' => $assignmentDetailed,
        'practice' => [
            'practice_name' => $identity['practice_name'] ?? '',
            'display_name' => $displayName,
            'legal_name' => $identity['legal_name'] ?? '',
            'default_locale' => $defaultLocale,
            'supported_locales' => $supportedLocales,
            'organization_type' => $identity['organization_type'] ?? null,
            'country_code' => $identity['country_code'] ?? null,
            'state_province' => $identity['state_province'] ?? null,
            'postal_code' => $identity['postal_code'] ?? null,
            'timezone' => $identity['timezone'] ?? null,
            'agreement_type' => $identity['agreement_type'] ?? null,
            'is_demo' => !empty($identity['is_demo']),
            'logo_path' => $identity['logo_path'] ?? '',
        ],
        'security' => [
            'two_factor_authentication_enabled' => $twoFactorCount > 0,
            'members_with_2fa' => $twoFactorCount,
            'require_2fa' => $twoFactorRequired
        ]
    ];
}

/**
 * Save Display & Behavior settings for a practice via DevTools.
 *
 * These settings are practice-wide and live on the `practices` row - the
 * same store api/save-settings.php writes and getPracticeSettings() reads.
 * Only keys present in the payload are written - omitted settings keep
 * their current values so partial saves never reset hidden or unrelated
 * options.
 */
function handleSavePracticeSettings(array $input): void {
    global $pdo;

    $practiceId = $input['practice_id'] ?? null;
    if (!$practiceId || !is_numeric($practiceId)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Valid practice ID required']);
        return;
    }
    $practiceId = (int)$practiceId;

    $settings = $input['settings'] ?? null;
    if (!is_array($settings)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Settings payload required']);
        return;
    }

    try {
        $practiceExists = $pdo->prepare("SELECT 1 FROM practices WHERE id = ?");
        $practiceExists->execute([$practiceId]);
        if (!$practiceExists->fetchColumn()) {
            http_response_code(404);
            echo json_encode(['success' => false, 'message' => 'Practice not found']);
            return;
        }
    } catch (PDOException $e) {
        error_log('[admin-practices] Error checking practice: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'Database error']);
        return;
    }

    // Translate DevTools snake_case keys into the camelCase keys
    // updatePracticeDisplaySettings() expects (same validation/clamps as
    // api/save-settings.php). Only submitted keys are written.
    $snakeToCamel = [
        'show_case_history_tab' => 'showCaseHistoryTab',
        'allow_card_delete' => 'allowCardDelete',
        'delivered_hide_days' => 'deliveredHideDays',
        'highlight_past_due' => 'highlightPastDue',
        'past_due_days' => 'pastDueDays',
        'highlight_coming_due' => 'highlightComingDue',
        'coming_due_days' => 'comingDueDays',
        'highlight_appointment_risk' => 'highlightAppointmentRisk',
        'appointment_risk_days' => 'appointmentRiskDays',
    ];
    $displayWrite = [];
    foreach ($snakeToCamel as $snake => $camel) {
        if (array_key_exists($snake, $settings)) {
            $displayWrite[$camel] = $settings[$snake];
        }
    }

    try {
        if ($displayWrite) {
            updatePracticeDisplaySettings($pdo, $practiceId, $displayWrite);
        }

        // Practice Display Name - same practices.display_name column the
        // customer-facing Practice section edits.
        if (array_key_exists('display_name', $settings)) {
            $displayName = trim((string)$settings['display_name']);
            if (mb_strlen($displayName) > 255) {
                $displayName = mb_substr($displayName, 0, 255);
            }
            $stmt = $pdo->prepare("UPDATE practices SET display_name = ? WHERE id = ?");
            $stmt->execute([$displayName === '' ? null : $displayName, $practiceId]);
        }

        // Practice Default Language - same validation helper
        // (validateLocale) and column as api/save-settings.php.
        if (array_key_exists('default_locale', $settings)) {
            $defaultLocale = validateLocale($settings['default_locale'], 'en-US');
            $stmt = $pdo->prepare("UPDATE practices SET default_locale = ? WHERE id = ?");
            $stmt->execute([$defaultLocale, $practiceId]);
        }

        // Practice-wide 2FA requirement (practices.require_2fa) - the same
        // column api/practice-2fa-policy.php writes. DevTools super users
        // are not practice members, so the actor-has-2FA lockout check does
        // not apply; the member 2FA count is surfaced in the UI for context.
        if (array_key_exists('require_2fa', $settings)) {
            $r2Check = $pdo->query("SHOW COLUMNS FROM practices LIKE 'require_2fa'");
            if ($r2Check && $r2Check->rowCount() > 0) {
                $stmt = $pdo->prepare("UPDATE practices SET require_2fa = ? WHERE id = ?");
                $stmt->execute([!empty($settings['require_2fa']) ? 1 : 0, $practiceId]);
            }
        }

        // Google Drive backup: write the authoritative practices column.
        if (array_key_exists('google_drive_backup', $settings)) {
            $gdCheck = $pdo->query("SHOW COLUMNS FROM practices LIKE 'google_drive_backup_enabled'");
            if ($gdCheck && $gdCheck->rowCount() > 0) {
                $stmt = $pdo->prepare("UPDATE practices SET google_drive_backup_enabled = ? WHERE id = ?");
                $stmt->execute([!empty($settings['google_drive_backup']) ? 1 : 0, $practiceId]);
            }
        }

        // Practice-level flag stored on the practices table.
        if (array_key_exists('case_review_tracking_enabled', $settings)) {
            $crCheck = $pdo->query("SHOW COLUMNS FROM practices LIKE 'case_review_tracking_enabled'");
            if ($crCheck && $crCheck->rowCount() > 0) {
                $stmt = $pdo->prepare("UPDATE practices SET case_review_tracking_enabled = ? WHERE id = ?");
                $stmt->execute([!empty($settings['case_review_tracking_enabled']) ? 1 : 0, $practiceId]);
            }
        }

        // Practice-level Lab acknowledgment flag (practices table).
        if (array_key_exists('lab_acknowledgment_enabled', $settings)) {
            $laCheck = $pdo->query("SHOW COLUMNS FROM practices LIKE 'lab_acknowledgment_enabled'");
            if ($laCheck && $laCheck->rowCount() > 0) {
                $stmt = $pdo->prepare("UPDATE practices SET lab_acknowledgment_enabled = ? WHERE id = ?");
                $stmt->execute([!empty($settings['lab_acknowledgment_enabled']) ? 1 : 0, $practiceId]);
            }
        }

        // Practice-level FABG pilot flag. Enabling also resets the one-time
        // welcome flag so a manually enrolled practice still sees the pilot
        // welcome message once on next entry.
        if (array_key_exists('fabg_pilot', $settings)) {
            $fabgCheck = $pdo->query("SHOW COLUMNS FROM practices LIKE 'fabg_pilot'");
            if ($fabgCheck && $fabgCheck->rowCount() > 0) {
                $fabgValue = !empty($settings['fabg_pilot']) ? 1 : 0;
                if ($fabgValue === 1) {
                    $stmt = $pdo->prepare("UPDATE practices SET fabg_pilot = 1, fabg_welcome_shown = 0 WHERE id = ?");
                    $stmt->execute([$practiceId]);
                } else {
                    $stmt = $pdo->prepare("UPDATE practices SET fabg_pilot = 0 WHERE id = ?");
                    $stmt->execute([$practiceId]);
                }
            }
        }

        logAdminAction('practice_settings_updated', [
            'practice_id' => $practiceId,
            'keys' => array_merge(
                array_keys($displayWrite),
                array_key_exists('display_name', $settings) ? ['display_name'] : [],
                array_key_exists('default_locale', $settings) ? ['default_locale'] : [],
                array_key_exists('require_2fa', $settings) ? ['require_2fa'] : [],
                array_key_exists('google_drive_backup', $settings) ? ['google_drive_backup'] : [],
                array_key_exists('case_review_tracking_enabled', $settings) ? ['case_review_tracking_enabled'] : [],
                array_key_exists('lab_acknowledgment_enabled', $settings) ? ['lab_acknowledgment_enabled'] : [],
                array_key_exists('fabg_pilot', $settings) ? ['fabg_pilot'] : []
            )
        ]);

        echo json_encode([
            'success' => true,
            'message' => 'Settings saved',
            'settings' => getPracticeSettings($practiceId)
        ]);
    } catch (PDOException $e) {
        error_log('[admin-practices] Error saving practice settings: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'Database error']);
    }
}
