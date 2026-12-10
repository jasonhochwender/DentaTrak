<?php
/**
 * Marketing reply sync worker.
 *
 * Drains Gmail history for inbound replies to tracked outreach. Invoked by
 * Cloud Scheduler (~every 15 min) with the shared X-Queue-Worker-Token.
 * Read-only against Gmail; never sends mail. Output is PHI-light counts only.
 */
require_once __DIR__ . '/appConfig.php';
require_once __DIR__ . '/feature-flags.php';
require_once __DIR__ . '/queue-worker-auth.php';
require_once __DIR__ . '/marketing/MarketingMailer.php';
require_once __DIR__ . '/marketing/ReplyTracker.php';
require_once __DIR__ . '/marketing/MarketingUnsubscribe.php';

header('Content-Type: application/json');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method not allowed']);
    exit;
}
requireQueueWorkerToken();
if (!isset($pdo) || !($pdo instanceof PDO)) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Database not available']);
    exit;
}
require_once __DIR__ . '/session.php';
if (!isFeatureEnabled('MARKETING_OUTREACH')) {
    echo json_encode(['success' => true, 'skipped' => 'marketing_outreach_disabled']);
    exit;
}
try {
    $baseUrl = MarketingUnsubscribe::baseUrlFromConfig($appConfig);
} catch (Throwable $e) {
    error_log('[reply-sync] invalid marketing base URL: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'marketing base url invalid']);
    exit;
}
$mailer = new MarketingMailer($pdo, $baseUrl);
$tracker = new ReplyTracker($pdo, function (string $path, array $q = []) use ($mailer) {
    return $mailer->gmailGet($path, $q);
}, 'reply-sync');

// Optional bounded backfill: {"backfill_days":N,"apply":bool}. Dry-run by
// default; apply=1 requires the explicit flag and never runs on schedule.
$body = json_decode((string)file_get_contents('php://input'), true);
if (is_array($body) && isset($body['backfill_days'])) {
    $days = max(1, min(30, (int)$body['backfill_days']));
    $apply = !empty($body['apply']);
    try {
        $r = $tracker->backfill($days, !$apply);
        http_response_code(!empty($r['ok']) ? 200 : 502);
        echo json_encode(['success' => !empty($r['ok']), 'report' => $r]);
    } catch (Throwable $e) {
        error_log('[reply-backfill] fatal: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'backfill failed']);
    }
    exit;
}

try {
    $r = $tracker->sync();
    // Bounce upkeep: retry handling that failed earlier and close out
    // lapsed holds. Bookkeeping only - never sends, never blocks the sync.
    try {
        $retry = $tracker->reconcileBounces(true, true);
        $r['bounce_retries'] = $retry['reviewed'];
        $r['holds_expired'] = (new SuppressionService($pdo))->releaseExpiredHolds();
    } catch (Throwable $e) {
        error_log('[reply-sync] bounce upkeep: ' . $e->getMessage());
    }
    http_response_code(!empty($r['ok']) ? 200 : 502);
    echo json_encode(['success' => !empty($r['ok']), 'result' => $r]);
} catch (Throwable $e) {
    error_log('[reply-sync] fatal: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'sync failed']);
}
