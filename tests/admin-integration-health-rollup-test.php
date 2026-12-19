<?php
/**
 * Integration health rollup regression test.
 *
 * The platform-directory health rollup must be resolution-aware: failed
 * events that were later superseded by successful processing of the same
 * entity are recovered history, not outstanding problems. A raw-count
 * reading degraded every recovered practice for a month after recovery.
 */

require __DIR__ . '/../api/admin-practice-metrics.php';

$passed = 0;
$failed = 0;
function ok(string $name, bool $cond, string $ctx = ''): void {
    global $passed, $failed;
    if ($cond) { $passed++; echo "PASS: {$name}\n"; }
    else { $failed++; echo "FAIL: {$name}" . ($ctx ? " ({$ctx})" : '') . "\n"; }
}

function statusWith(array $overrides): array {
    return array_merge([
        'state' => 'connected',
        'sync_status' => 'healthy',
        'failed_events' => 0,
        'unresolved_failed_events' => 0,
        'pending_reconciliations' => 0,
        'open_alerts' => [],
    ], $overrides);
}

// Superseded failures (raw count high, unresolved zero) do not degrade.
$out = adminIntegrationHealthSummary([
    'open_dental' => statusWith(['failed_events' => 9, 'unresolved_failed_events' => 0]),
], true);
ok('superseded failures do not degrade health', $out['state'] === 'healthy', $out['state'] . '/' . $out['label']);

// Genuinely unresolved failures still degrade.
$out = adminIntegrationHealthSummary([
    'open_dental' => statusWith(['failed_events' => 9, 'unresolved_failed_events' => 3]),
], true);
ok('unresolved failures degrade health', $out['state'] === 'degraded', $out['state']);

// A single unresolved failure is enough.
$out = adminIntegrationHealthSummary([
    'open_dental' => statusWith(['failed_events' => 1, 'unresolved_failed_events' => 1]),
], true);
ok('one unresolved failure degrades', $out['state'] === 'degraded', $out['state']);

// Legacy shape without the resolution key falls back to the raw count.
$legacy = statusWith(['failed_events' => 4]);
unset($legacy['unresolved_failed_events']);
$out = adminIntegrationHealthSummary(['open_dental' => $legacy], true);
ok('missing resolution key falls back to raw count', $out['state'] === 'degraded', $out['state']);

// Pending reconciliations still degrade regardless of failures.
$out = adminIntegrationHealthSummary([
    'open_dental' => statusWith(['pending_reconciliations' => 2]),
], true);
ok('pending reconciliations degrade health', $out['state'] === 'degraded', $out['state']);

// Critical alerts still escalate to issue.
$out = adminIntegrationHealthSummary([
    'open_dental' => statusWith(['open_alerts' => [['severity' => 'critical']]]),
], true);
ok('critical alerts are an issue', $out['state'] === 'issue', $out['state']);

// Healthy baseline unaffected.
$out = adminIntegrationHealthSummary(['open_dental' => statusWith([])], true);
ok('clean connection is healthy', $out['state'] === 'healthy', $out['state']);
ok('healthy provider rollup', ($out['providers']['open_dental'] ?? '') === 'healthy');

echo "\n{$passed} passed, {$failed} failed\n";
exit($failed > 0 ? 1 : 0);
