<?php
/**
 * Integration health rollup regression test.
 *
 * The live platform-directory display path (apmBatchIntegrationHealth ->
 * apmIntegrationAssessment -> apmIntegrationRollup) must be resolution-aware:
 * failed events later superseded by successful processing of the same entity
 * are recovered history, not outstanding problems. Covers the assessment and
 * rollup semantics that drive the "Needs attention" label.
 */

require __DIR__ . '/../api/admin-practice-metrics.php';

$passed = 0;
$failed = 0;
function ok(string $name, bool $cond, string $ctx = ''): void {
    global $passed, $failed;
    if ($cond) { $passed++; echo "PASS: {$name}\n"; }
    else { $failed++; echo "FAIL: {$name}" . ($ctx ? " ({$ctx})" : '') . "\n"; }
}

function liveStatus(array $overrides): array {
    return array_merge([
        'provider' => 'open_dental',
        'state' => 'connected',
        'sync_status' => 'healthy',
        'critical_alert_count' => 0,
        'unresolved_failed_events' => 0,
        'unresolved_failed_entities' => 0,
        'resolved_failed_events' => 0,
        'pending_reconciliations' => 0,
        'open_alert_count' => 0,
    ], $overrides);
}

$pending = liveStatus(['state' => 'pending', 'sync_status' => 'unknown']);
$out = apmIntegrationRollup([$pending], true);
ok('unverified setup is neutral', $out['label'] === 'Setup incomplete' && !$out['warnings'] && !$out['issues'], $out['label']);
foreach (['last_success_at' => '2026-12-01', 'cases_imported' => 1, 'open_alert_count' => 1, 'pending_reconciliations' => 1, 'unresolved_failed_events' => 1, 'connection_status' => 'reconnect_required'] as $key => $value) {
    $out = apmIntegrationRollup([array_merge($pending, [$key => $value])], true);
    ok($key . ' prevents incomplete classification', $out['label'] === 'Needs attention', $out['label']);
}
$out = apmIntegrationRollup([$pending, liveStatus(['critical_alert_count' => 1])], true);
ok('critical issues outrank setup', $out['state'] === 'issue', $out['state']);
$out = apmIntegrationRollup([liveStatus(['state' => 'disabled'])], true);
ok('disabled stays disabled', $out['label'] === 'Disabled', $out['label']);

// Superseded failures (resolved > 0, unresolved = 0) do not degrade.
$a = apmIntegrationAssessment(liveStatus(['resolved_failed_events' => 9]));
ok('superseded failures do not degrade', $a['severity'] === 'healthy', $a['severity']);

// Genuinely unresolved failures degrade with an actionable reason.
$a = apmIntegrationAssessment(liveStatus(['unresolved_failed_events' => 3, 'unresolved_failed_entities' => 2, 'resolved_failed_events' => 6]));
ok('unresolved failures degrade', $a['severity'] === 'warning', $a['severity']);
ok('reason mentions unresolved count', strpos($a['reason'], '3 failed event(s)') !== false, $a['reason']);
ok('reason discloses resolved history', strpos($a['reason'], '6 other failed event(s)') !== false, $a['reason']);

// Pending reconciliations degrade regardless of failure state.
$a = apmIntegrationAssessment(liveStatus(['pending_reconciliations' => 2]));
ok('pending reconciliations degrade', $a['severity'] === 'warning', $a['severity']);

// Critical alerts are an issue and outrank warnings.
$a = apmIntegrationAssessment(liveStatus(['critical_alert_count' => 1, 'pending_reconciliations' => 2]));
ok('critical alerts are an issue', $a['severity'] === 'issue', $a['severity']);

// Rollup: the Meng end-state shape - connected, nothing outstanding - is healthy.
$out = apmIntegrationRollup(['open_dental' => liveStatus(['resolved_failed_events' => 9])], true);
ok('recovered connection rolls up healthy', $out['state'] === 'healthy', $out['state'] . '/' . $out['label']);

// Rollup: warnings produce the "Needs attention" label.
$out = apmIntegrationRollup(['open_dental' => liveStatus(['pending_reconciliations' => 2])], true);
ok('warnings produce Needs attention', $out['state'] === 'degraded' && $out['label'] === 'Needs attention', $out['state'] . '/' . $out['label']);

// Rollup: issues outrank warnings across providers.
$out = apmIntegrationRollup([
    'open_dental' => liveStatus(['pending_reconciliations' => 1]),
    'medit' => liveStatus(['critical_alert_count' => 1]),
], true);
ok('issues outrank warnings', $out['state'] === 'issue', $out['state']);

// Untitled (non-Control) practices never display integration health.
$out = apmIntegrationRollup(['open_dental' => liveStatus([])], false);
ok('unentitled practices not on plan', $out['state'] === 'not_available_on_plan', $out['state']);

// Orphaned subscriptions never drive the sync status (conn-2 regression:
// stopped leftovers from a prior registration misreported a healthy
// connection as "stopped" for months).
$rows = [
    ['subscription_num' => 7, 'status' => 'stopped'],   // orphan from prior registration
    ['subscription_num' => 8, 'status' => 'stopped'],   // orphan from prior registration
    ['subscription_num' => 9, 'status' => 'healthy'],   // registered LabCase watch
    ['subscription_num' => 10, 'status' => 'healthy'],  // registered LabCaseDeleted watch
];
$sync = apmSyncStatusFromHealthRows($rows, [9, 10]);
ok('orphaned stopped rows do not stop sync', $sync === 'healthy', (string)$sync);

// A stopped REGISTERED watch genuinely degrades.
$sync = apmSyncStatusFromHealthRows($rows, [7, 8]);
ok('registered stopped rows degrade', $sync === 'stopped', (string)$sync);

// No rows at all: null so the caller applies fallbacks.
$sync = apmSyncStatusFromHealthRows(null, [9, 10]);
ok('no rows returns null fallback', $sync === null);

// Rows exist but none registered: unknown, never "healthy".
$sync = apmSyncStatusFromHealthRows([['subscription_num' => 7, 'status' => 'healthy']], [9, 10]);
ok('unregistered-only rows are unknown', $sync === 'unknown', (string)$sync);

// Empty registration config falls back to conservative worst-wins.
$sync = apmSyncStatusFromHealthRows($rows, []);
ok('empty registration is conservative', $sync === 'stopped', (string)$sync);

// --- Severity-aware alert assessment (info rows never degrade) ---
// Open alerts counted only at warning-or-above: a connection whose open
// alerts are all info-level diagnostics/review-queue items (routine field
// conflicts, fresh reconciliation candidates) is genuinely healthy.
$a = apmIntegrationAssessment(liveStatus(['open_alert_count' => 2, 'actionable_alert_count' => 0]));
ok('info-only open alerts do not degrade', $a['severity'] === 'healthy', $a['severity']);

// Warning-level open alerts degrade exactly as before.
$a = apmIntegrationAssessment(liveStatus(['open_alert_count' => 2, 'actionable_alert_count' => 1]));
ok('actionable open alerts degrade', $a['severity'] === 'warning', $a['severity']);

// Legacy callers without the actionable count fall back to total open.
$a = apmIntegrationAssessment(liveStatus(['open_alert_count' => 2]));
ok('missing actionable count falls back to total open', $a['severity'] === 'warning', $a['severity']);

// A disabled integration with only info-level alerts keeps its disabled
// label instead of warning.
$a = apmIntegrationAssessment(liveStatus(['state' => 'disabled', 'open_alert_count' => 1, 'actionable_alert_count' => 0]));
ok('disabled with info-only alerts stays disabled', $a['severity'] === 'disabled', $a['severity']);

// Rollup end-to-end: the field-conflict-only end-state is Healthy.
$out = apmIntegrationRollup(['open_dental' => liveStatus(['open_alert_count' => 1, 'actionable_alert_count' => 0])], true);
ok('info-only queue rolls up Healthy', $out['state'] === 'healthy', $out['state'] . '/' . $out['label']);

echo "\n{$passed} passed, {$failed} failed\n";
exit($failed > 0 ? 1 : 0);
