<?php
/**
 * Discovery-failure alerting regression test (no database).
 *
 * Exercises IntegrationCaseDiscovery::sustainedFailureAlertDue() — the gate
 * that keeps transient, self-healing upstream scan interruptions silent
 * while genuine persistent discovery degradation stays visible.
 */

require_once __DIR__ . '/../api/integrations/IntegrationCaseDiscovery.php';

$pass = 0;
$fail = 0;
function check($label, $cond) {
    global $pass, $fail;
    if ($cond) { $pass++; echo "PASS $label\n"; }
    else { $fail++; echo "FAIL $label\n"; }
}

$now = strtotime('2026-12-18 12:00:00');
$window = 86400; // 24h - production default
$due = fn($last, $created, $fails) => IntegrationCaseDiscovery::sustainedFailureAlertDue($last, $created, $fails, $now, $window);

// --- Transient flapping stays silent ---
$recentCompletion = gmdate('Y-m-d H:i:s', $now - 3600); // scan completed 1h ago
check('fewer than 3 consecutive failures never alerts',
    $due(null, null, 2) === false);
check('recent completion + failing streak: silent (transient flapping)',
    $due($recentCompletion, '2026-12-01 00:00:00', 10) === false);
check('completion 12h ago + failing streak: still silent',
    $due(gmdate('Y-m-d H:i:s', $now - 43200), '2026-12-01 00:00:00', 20) === false);
check('completion just under 24h ago: silent',
    $due(gmdate('Y-m-d H:i:s', $now - $window + 600), '2026-12-01 00:00:00', 5) === false);

// --- Sustained failure alerts ---
check('completion exactly at 24h boundary + failures: alerts',
    $due(gmdate('Y-m-d H:i:s', $now - $window), '2026-12-01 00:00:00', 3) === true);
check('completion 48h ago + failures: alerts',
    $due(gmdate('Y-m-d H:i:s', $now - 172800), '2026-12-01 00:00:00', 4) === true);

// --- Never-completed connections fall back to activation time ---
check('never completed, activated 2d ago, failing: alerts (net never worked)',
    $due(null, gmdate('Y-m-d H:i:s', $now - 172800), 3) === true);
check('never completed, activated 1h ago, failing: silent (onboarding grace)',
    $due(null, gmdate('Y-m-d H:i:s', $now - 3600), 9) === false);
check('empty-string completion treated as never completed',
    $due('', gmdate('Y-m-d H:i:s', $now - 172800), 3) === true);

// --- Unreadable baseline fails toward visibility ---
check('unparseable timestamps + failures: alerts (fail-safe)',
    $due('not-a-date', 'also-not-a-date', 3) === true);
check('null timestamps + failures: alerts (fail-safe)',
    $due(null, null, 3) === true);

// --- Failure-count precondition still applies even when sustained ---
check('sustained window exceeded but only 2 consecutive failures: silent',
    $due(gmdate('Y-m-d H:i:s', $now - 172800), null, 2) === false);

// --- Production default is 24h ---
check('production default window is 24h',
    IntegrationCaseDiscovery::DEFAULT_ALERT_AFTER_SECONDS === 86400);

// --- Message stability: alerting copy must not embed volatile durations ---
$src = file_get_contents(__DIR__ . '/../api/integrations/IntegrationCaseDiscovery.php');
$raisePos = strpos($src, "'Case discovery persistently failing'");
$raiseBlock = $raisePos !== false ? substr($src, $raisePos, 500) : '';
check('raise message is static sustained-failure copy',
    strpos($raiseBlock, "'The durable post-activation discovery scan has not completed successfully for an extended period despite automatic retries.'") !== false);
check('no volatile hour-count concatenation in discovery raise copy',
    !preg_match('/hours?["\']?\s*\./', $raiseBlock) && strpos($raiseBlock, 'round(') === false);

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
