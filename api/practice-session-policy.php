<?php
/**
 * Practice Session Inactivity Timeout Policy API
 *
 * Lets Practice Owners/Admins view and change practice-level session
 * timeout policy:
 *  - default: the inactivity window applied to every member session
 *  - customize: whether members may choose their own window
 *  - max: the ceiling for member-selected windows (required when
 *    customization is enabled; must be >= the practice default)
 *
 * Security:
 * - Authenticated session + valid practice context + admin role required
 * - Lab collaborators are denied
 * - POST mutations require CSRF
 * - Policy changes are audit-logged and take effect on members' next
 *   authenticated request (no sign-out/sign-in cycle needed); disabling
 *   customization never deletes stored member preferences.
 */

require_once __DIR__ . '/session.php';
require_once __DIR__ . '/csrf.php';
require_once __DIR__ . '/security-headers.php';
require_once __DIR__ . '/practice-security.php';
require_once __DIR__ . '/user-manager.php';
require_once __DIR__ . '/unified-identity.php';

header('Content-Type: application/json');
setApiSecurityHeaders();

if (empty($_SESSION['db_user_id'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => t('api.attachment_content.authentication_required')]);
    exit;
}

$currentPracticeId = requireValidPracticeContext();
$userId = (int)$_SESSION['db_user_id'];

requirePracticeAdmin($currentPracticeId);
requireNotLabCollaborator($currentPracticeId, t('settings.external_collaborator_denied'));

$pdo = $GLOBALS['pdo'];
$action = $_GET['action'] ?? $_POST['action'] ?? '';

if ($action === 'status') {
    [$default, $customize, $max] = SessionTimeoutPolicy::practicePolicy($pdo, (int)$currentPracticeId);
    echo json_encode([
        'success' => true,
        'default' => $default,
        'customize' => $customize,
        'max' => $max,
        'options' => SessionTimeoutPolicy::OPTIONS,
    ]);
    exit;
}

if ($action !== 'update' || $_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code($action === 'update' ? 405 : 400);
    echo json_encode(['success' => false, 'message' => $action === 'update' ? t('api.method_not_allowed') : t('auth.errors.invalid_action')]);
    exit;
}

requireCsrfToken();

$data = json_decode(file_get_contents('php://input'), true) ?: [];
$newDefault = (int)($data['default'] ?? 0);
$newCustomize = !empty($data['customize']);
$newMax = (int)($data['max'] ?? 0);
$confirmedExtended = !empty($data['confirmed_extended']);

// Schema guard: refuse cleanly when the migration has not run yet.
try {
    $colStmt = $pdo->query("SHOW COLUMNS FROM practices LIKE 'session_timeout_default'");
    if (!$colStmt || !$colStmt->fetch()) {
        http_response_code(503);
        echo json_encode([
            'success' => false,
            'error_code' => 'SCHEMA_NOT_MIGRATED',
            'message' => t('settings.security.practice_session_policy.schema_unavailable')
        ]);
        exit;
    }
} catch (PDOException $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => t('settings.security.practice_session_policy.schema_error')]);
    exit;
}

if (!SessionTimeoutPolicy::isValidOption($newDefault)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => t('settings.security.practice_session_policy.unsupported_default')]);
    exit;
}
if ($newCustomize) {
    if (!SessionTimeoutPolicy::isValidOption($newMax)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'A maximum timeout is required when member customization is enabled']);
        exit;
    }
    // Invariant: the practice default may not exceed the permitted maximum.
    if ($newDefault > $newMax) {
        http_response_code(400);
        echo json_encode([
            'success' => false,
            'error_code' => 'DEFAULT_EXCEEDS_MAX',
            'message' => t('settings.security.practice_session_policy.default_exceeds_max')
        ]);
        exit;
    }
} else {
    // Customization disabled: PRESERVE the configured maximum rather than
    // nulling it - when the admin re-enables customization, their earlier
    // ceiling is restored (still clamped to >= the current default at
    // resolution). A client-supplied max with customize off is ignored:
    // disabling customization must never silently rewrite the ceiling.
    try {
        $curStmt = $pdo->prepare("SELECT session_timeout_max FROM practices WHERE id = :id");
        $curStmt->execute(['id' => (int)$currentPracticeId]);
        $storedMax = (int)$curStmt->fetchColumn();
        $newMax = SessionTimeoutPolicy::isValidOption($storedMax) ? $storedMax : null;
    } catch (Throwable $e) {
        $newMax = null;
    }
}

// Extended inactivity windows (>= 8h) raise unattended-workstation risk.
// Saving one requires the admin's explicit confirmation, recorded in the
// audit event below.
$extended = $newDefault >= 28800 || ($newCustomize && $newMax >= 28800);
if ($extended && !$confirmedExtended) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'error_code' => 'EXTENDED_CONFIRMATION_REQUIRED',
        'message' => t('settings.security.practice_session_policy.extended_confirm_required')
    ]);
    exit;
}

try {
    $stmt = $pdo->prepare("
        UPDATE practices
        SET session_timeout_default = :default,
            session_timeout_customize = :customize,
            session_timeout_max = :max
        WHERE id = :id
    ");
    $stmt->execute([
        'default' => $newDefault,
        'customize' => $newCustomize ? 1 : 0,
        'max' => $newMax,
        'id' => (int)$currentPracticeId,
    ]);
} catch (PDOException $e) {
    error_log('[practice-session-policy] update failed: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => t('settings.security.practice_session_policy.error')]);
    exit;
}

$auditDetails = [
    'actor_user_id' => $userId,
    'practice_id' => (int)$currentPracticeId,
    'default' => $newDefault,
    'customize' => $newCustomize ? 1 : 0,
    'max' => $newMax,
];
if ($extended) {
    $auditDetails['extended_confirmed'] = true;
}
logSecurityEvent('practice_session_timeout_policy_updated', $auditDetails);
if (function_exists('logUserActivity')) {
    logUserActivity($userId, 'practice_session_timeout_policy_updated',
        "Updated session timeout policy for practice {$currentPracticeId}: default {$newDefault}s, customize " . ($newCustomize ? 'on' : 'off') . ", max " . ($newMax ?? 'n/a'));
}

echo json_encode([
    'success' => true,
    'default' => $newDefault,
    'customize' => $newCustomize,
    'max' => $newMax,
    'message' => t('settings.security.practice_session_policy.saved')
]);
