<?php
/**
 * Customer-facing survey API for authenticated users (non-admin).
 * Actions: dismiss (dashboard banner), pending (list own outstanding invites).
 */

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/appConfig.php';
require_once __DIR__ . '/session.php';
require_once __DIR__ . '/csrf.php';
require_once __DIR__ . '/feature-flags.php';
require_once __DIR__ . '/survey-store.php';

header('Content-Type: application/json');

if (empty($_SESSION['db_user_id'])) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => 'auth_required']);
    exit;
}
if (!isFeatureEnabled('CUSTOMER_FEEDBACK') || !dtSurveySchemaReady($pdo)) {
    echo json_encode(['ok' => true, 'items' => []]);
    exit;
}

$userId = (int)$_SESSION['db_user_id'];
$action = $_GET['action'] ?? '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrfToken();
}

switch ($action) {
    case 'dismiss': {
        $iid = (int)($_POST['invitation_id'] ?? 0);
        $pdo->prepare("UPDATE survey_invitations SET dismissed_at = NOW()
            WHERE id = ? AND user_id = ? AND status IN ('pending','sent','opened')")
            ->execute([$iid, $userId]);
        echo json_encode(['ok' => true]);
        exit;
    }
    case 'pending': {
        $practiceId = (int)($_SESSION['current_practice_id'] ?? 0);
        $banner = dtSurveyBannerFor($pdo, $userId, $practiceId ?: null, $appConfig);
        echo json_encode(['ok' => true, 'banner' => $banner]);
        exit;
    }
    default:
        echo json_encode(['ok' => false, 'error' => 'unknown_action']);
}
