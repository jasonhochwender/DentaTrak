<?php
/**
 * Member Session Inactivity Timeout API
 *
 * Lets the signed-in user view and change their personal inactivity
 * preference. The practice policy always wins:
 *  - customization disabled -> preference saves are refused; the practice
 *    default applies to everyone;
 *  - customization enabled  -> the member may pick any supported option up
 *    to the practice maximum; selections above it are clamped server-side,
 *    never silently widened.
 * "practice default" clears the stored preference (NULL) so the member
 * automatically follows future practice changes.
 */

require_once __DIR__ . '/session.php';
require_once __DIR__ . '/csrf.php';
require_once __DIR__ . '/security-headers.php';
require_once __DIR__ . '/practice-security.php';

header('Content-Type: application/json');
setApiSecurityHeaders();

if (empty($_SESSION['db_user_id'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => t('api.attachment_content.authentication_required')]);
    exit;
}

$userId = (int)$_SESSION['db_user_id'];
$practiceId = !empty($_SESSION['current_practice_id']) ? (int)$_SESSION['current_practice_id'] : null;
$pdo = $GLOBALS['pdo'];

[$default, $customize, $max] = SessionTimeoutPolicy::practicePolicy($pdo, $practiceId);
$pref = SessionTimeoutPolicy::userPreference($pdo, $userId);
$effective = SessionTimeoutPolicy::resolve($pdo, $userId, $practiceId);

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    echo json_encode([
        'success' => true,
        'preference' => $pref,
        'effective' => $effective,
        'practice_default' => $default,
        'customization_allowed' => $customize,
        'practice_max' => $customize ? $max : null,
        'options' => SessionTimeoutPolicy::allowedUserOptions($pdo, $practiceId),
    ]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => t('api.method_not_allowed')]);
    exit;
}

requireCsrfToken();

$data = json_decode(file_get_contents('php://input'), true) ?: [];
// The field is named 'preference', never 'timeout': the OWASP CRS RCE
// signature (932105) treats a bare 'timeout' argument name as a Unix
// command, so Cloud Armor edge-denies any request carrying it. 'timeout'
// remains accepted for compatibility.
$requested = $data['preference'] ?? $data['timeout'] ?? 'practice_default';

try {
    $colStmt = $pdo->query("SHOW COLUMNS FROM users LIKE 'session_timeout_pref'");
    if (!$colStmt || !$colStmt->fetch()) {
        http_response_code(503);
        echo json_encode([
            'success' => false,
            'error_code' => 'SCHEMA_NOT_MIGRATED',
            'message' => t('settings.security.session_timeout.schema_unavailable')
        ]);
        exit;
    }
} catch (PDOException $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => t('settings.security.session_timeout.schema_error')]);
    exit;
}

if ($requested === 'practice_default' || $requested === '' || $requested === null) {
    $newPref = null;
} else {
    if (!$customize) {
        http_response_code(403);
        echo json_encode([
            'success' => false,
            'error_code' => 'CUSTOMIZATION_DISABLED',
            'message' => t('settings.security.session_timeout.customization_disabled')
        ]);
        exit;
    }
    $requested = (int)$requested;
    if (!SessionTimeoutPolicy::isValidOption($requested)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => t('settings.security.session_timeout.unsupported_option')]);
        exit;
    }
    // Clamp to the practice maximum rather than refuse: a policy tightened
    // after the member chose must still accept the save, capped.
    $newPref = min($requested, $max);
}

try {
    $stmt = $pdo->prepare("UPDATE users SET session_timeout_pref = :pref WHERE id = :id");
    $stmt->execute(['pref' => $newPref, 'id' => $userId]);
} catch (PDOException $e) {
    error_log('[user-session-timeout] update failed: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => t('settings.security.session_timeout.error')]);
    exit;
}

// The user's own open sessions use the new preference on their next request;
// nothing here revokes or extends them. The request cache was populated
// before the write, so clear it before re-resolving.
SessionTimeoutPolicy::resetCache();
$newEffective = SessionTimeoutPolicy::resolve($pdo, $userId, $practiceId);

echo json_encode([
    'success' => true,
    'preference' => $newPref,
    'effective' => $newEffective,
    'message' => t('settings.security.session_timeout.saved')
]);
