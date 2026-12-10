<?php
/**
 * Survey delivery worker — drains due invitations and reminders.
 *
 * Production: Cloud Scheduler POSTs every minute with X-Queue-Worker-Token
 * (same mechanism as marketing-send-worker.php / integration-event-worker.php).
 * Local dev: `php api/survey-delivery-worker.php [--dry-run]` or POST with the dev token.
 *
 * Idempotent: invitations are unique per (campaign,user); sends transition
 * status atomically; GET_LOCK prevents concurrent passes.
 */

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/appConfig.php';
require_once __DIR__ . '/survey-delivery.php';

$isCli = PHP_SAPI === 'cli';
if (!$isCli) {
    require_once __DIR__ . '/queue-worker-auth.php';
    requireQueueWorkerToken();
    header('Content-Type: application/json');
}
$cliDryRun = $isCli && in_array('--dry-run', $argv ?? [], true);

if (!dtSurveySchemaReady($pdo)) {
    $out = ['success' => false, 'error' => 'survey schema not installed'];
} else {
    $lock = $pdo->query("SELECT GET_LOCK('dt_survey_delivery', 0)")->fetchColumn();
    if (!$lock) {
        $out = ['success' => true, 'skipped' => 'another pass in progress'];
    } else {
        try {
            $out = ['success' => true] + dtSurveyDeliveryPass($pdo, $appConfig, $cliDryRun);
        } finally {
            $pdo->query("SELECT RELEASE_LOCK('dt_survey_delivery')");
        }
    }
}

echo json_encode($out, $isCli ? JSON_PRETTY_PRINT : 0) . ($isCli ? PHP_EOL : '');
