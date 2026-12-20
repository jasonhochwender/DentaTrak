<?php
/**
 * Lab Insights performance-layout wiring tests.
 *
 * Source-level assertions on js/lab-insights.js + main.php + locales:
 *   - performance payload consumed; legacy layout preserved on
 *     performance:null
 *   - every t()/I18n.pluralize key referenced by the renderer exists in
 *     locales/en-US.json
 *   - required DOM ids present in main.php
 *   - remake metrics distinct from revisions; reason/attribution labels
 *     resolve through the remakes.* catalogs
 *
 * Run: php tests/lab-insights-perf-test.php
 */

if (PHP_SAPI !== 'cli') {
    exit;
}

require_once __DIR__ . '/../api/appConfig.php';
require_once __DIR__ . '/../api/lab-assignment-history.php';
require_once __DIR__ . '/../api/remakes.php';

$pass = 0;
$fail = 0;

function assertTrue($condition, $message) {
    global $pass, $fail;
    if ($condition) { $pass++; echo "PASS: {$message}\n"; }
    else { $fail++; echo "FAIL: {$message}\n"; }
}

$js = file_get_contents(__DIR__ . '/../js/lab-insights.js');
$main = file_get_contents(__DIR__ . '/../main.php');
$locale = json_decode(file_get_contents(__DIR__ . '/../locales/en-US.json'), true);
assertTrue(is_array($locale), 'en-US.json parses');

// Flatten locale keys to dot notation for existence checks.
$flat = [];
$walk = function ($node, $prefix) use (&$walk, &$flat) {
    foreach ($node as $k => $v) {
        $key = $prefix === '' ? $k : $prefix . '.' . $k;
        if (is_array($v)) { $walk($v, $key); } else { $flat[$key] = true; }
    }
};
$walk($locale, '');

function i18nKeyExists($key, array $flat) {
    if (isset($flat[$key])) { return true; }
    // pluralize() resolves <key>_one / <key>_other
    return isset($flat[$key . '_one']) || isset($flat[$key . '_other']);
}

// ── Structural wiring ──────────────────────────────────────────────────
assertTrue(strpos($js, 'data.performance') !== false, 'consumes performance payload');
assertTrue(strpos($js, 'liLegacy') !== false && strpos($js, 'liPerf') !== false,
    'has both legacy and performance containers');
assertTrue(strpos($js, "perfWrap.style.display = 'none'") !== false
    && strpos($js, "legacy.style.display = 'block'") !== false,
    'performance:null preserves legacy layout');
assertTrue(strpos($js, 'remakeRatePct') !== false && strpos($js, 'labAttributedRatePct') !== false,
    'remake rate and lab-attributed rate are separate fields');
assertTrue(strpos($js, 'remakes.attribution.') !== false && strpos($js, 'remakes.reasons.') !== false,
    'reason/attribution labels resolve through remakes.* catalogs');
// Redesign: revisions demoted from a standalone secondary section to a
// summary metric card (#liRevisions populated from summary.totalRevisions)
// plus the consolidated quality section (#liQualitySection) which carries
// regression events. The separate #liRevisionsSection no longer exists.
assertTrue(strpos($js, 'liQualitySection') !== false
    && strpos($main, 'id="liRevisions"') !== false,
    'regressions consolidated into quality section + revisions metric card');
assertTrue(strpos($js, 'dueDateCoveragePct') !== false, 'due-date coverage surfaced');
assertTrue(strpos($js, 'not_enough_data') !== false, 'insufficient-sample messaging present');
assertTrue(strpos($js, 'vsPracticeText') !== false && strpos($js, 'prevPeriodText') !== false,
    'practice benchmark + previous-period context rendered');
assertTrue(strpos($js, "e.key === 'Enter'") !== false && strpos($js, 'tabIndex') !== false,
    'lab rows keyboard-operable');
assertTrue(strpos($js, 'previousPeriod') !== false, 'previous-period comparison consumed');
assertTrue(strpos($js, 'workload_now') !== false, 'current-state metrics marked "now"');
assertTrue(strpos($js, 'liTrendMetricSelect') !== false, 'trend metric selector rendered');
assertTrue(strpos($js, 'revisionCount') !== false, 'revisions still rendered (not removed)');

// ── UI polish wiring ───────────────────────────────────────────────────
assertTrue(strpos($js, 'liPerfNow') !== false && strpos($js, 'right_now') !== false,
    'current-state metrics render in a separate "right now" strip');
assertTrue(strpos($js, "insights.perf.context.cases_count") !== false,
    'workload renders "N cases" via pluralize (no pipe-delimited output)');
assertTrue(strpos($js, "insights.perf.context.late_count") !== false,
    'late workload renders as secondary "N late" text');
assertTrue(strpos($js, "t('insights.perf.detail.title')") !== false
    && strpos($js, 'scopeName') === false,
    'lab detail heading is static (no duplicated practice-wide scope text)');
assertTrue(strpos($js, 'li-trend-chart') !== false && strpos($js, 'firstIdx') !== false,
    'trend chart compact + trims leading empty buckets');
assertTrue(strpos($js, 'li-metric-note-quiet') !== false,
    'insufficient-sample notes use the quieter treatment');

// ── Smart Recommendations wiring ───────────────────────────────────────
// Redesign: the renderer is renderRecommendationLists() writing state-filtered
// lists into #liRecsActive/#liRecsPositive; empty state copy moved to the
// insights.labrecs.empty_active* keys.
assertTrue(strpos($js, 'renderRecommendationLists') !== false
    && strpos($js, 'insights.labrecs.empty_active') !== false,
    'recommendations renderer + empty state present');
// Capping survives the redesign as LI_RECS_PREVIEW (3) with a view-all toggle.
assertTrue(strpos($js, 'LI_RECS_PREVIEW') !== false && strpos($js, 'liRecsMore') !== false,
    'recommendation list is capped with a show-more control');
assertTrue(strpos($js, 'insights.recs.severity.') !== false,
    'severity labels render as text (not color alone)');

// ── DOM ids required by the renderer ───────────────────────────────────
$requiredIds = [
    'liPerf', 'liLegacy', 'liPerfSummary', 'liPerfTable', 'liPerfTableBody',
    'liLabDetail', 'liLabDetailBody', 'liLabDetailTitle', 'liLabDetailSubtitle',
    'liLabDetailSelect', 'liQualitySection', 'liQualityBody',
    'liLabTableBody', 'liTrendChart', 'liTrendSection',
    'liNoLabsEmptyState', 'liNoHistoryEmptyState', 'liLoading', 'liError', 'liRangeSelect',
    'liPerfNow', 'liRecs', 'liRecsActive', 'liRecsMore',
];
foreach ($requiredIds as $id) {
    assertTrue(strpos($main, 'id="' . $id . '"') !== false, "main.php has #{$id}");
}

// ── i18n coverage: every literal t()/pluralize() key used must exist ────
preg_match_all("/\\bt\\('([^']+)'/", $js, $m1);
preg_match_all("/pluralize\\([^,]+, '([^']+)'/", $js, $m2);
$missing = [];
foreach (array_merge($m1[1], $m2[1]) as $key) {
    // Skip dynamic-prefix keys (remakes.reasons.* resolved per-code below).
    if (substr($key, -1) === '.') { continue; }
    // Keys ending in '_' are composed at runtime with a variable suffix
    // (e.g. t('insights.quality.trend_' + metricKey)); require at least one
    // existing locale key with that prefix rather than the literal key.
    if (substr($key, -1) === '_') {
        $hasPrefixed = false;
        foreach ($flat as $fk => $_) {
            if (strpos($fk, $key) === 0) { $hasPrefixed = true; break; }
        }
        if (!$hasPrefixed) { $missing[] = $key . '<suffix>'; }
        continue;
    }
    if (!i18nKeyExists($key, $flat)) { $missing[] = $key; }
}
assertTrue(empty($missing), 'all t()/pluralize keys exist in en-US.json'
    . (empty($missing) ? '' : ' - missing: ' . implode(', ', $missing)));

// Dynamic remake catalog keys resolve per-code.
$missingRemakeKeys = [];
foreach (getRemakeReasons() as $code => $key) {
    if (!isset($flat[$key])) { $missingRemakeKeys[] = $key; }
}
foreach (getRemakeAttributions() as $code => $key) {
    if (!isset($flat[$key])) { $missingRemakeKeys[] = $key; }
}
assertTrue(empty($missingRemakeKeys), 'all remake reason/attribution i18n keys exist'
    . (empty($missingRemakeKeys) ? '' : ' - missing: ' . implode(', ', $missingRemakeKeys)));

// The JS prefix lookups must match the catalog namespaces.
assertTrue(strpos($js, "'remakes.reasons.'") !== false
    && strpos($js, "'remakes.attribution.'") !== false,
    'JS label prefixes match catalog key namespaces');

// ── Payload field-name parity (JS reads what the service emits) ─────────
$svc = file_get_contents(__DIR__ . '/../api/lab-performance-metrics.php');
$fields = [
    'uniqueCases', 'engagements', 'avgDays', 'medianDays', 'onTime',
    'remakeRatePct', 'labAttributedRatePct', 'multiRemakeCases', 'openRemakes',
    'avgDurationDays', 'dueDateCoveragePct', 'caseTypePct', 'turnaroundPct',
    'remakeLinkagePct', 'previousPeriod', 'vsPractice', 'caseTypes', 'trends',
    'minSampleSize', 'casesWithRemakes', 'durationN', 'rateDenominator',
    'openCases', 'openPeriods', 'currentlyAssigned',
];
$missingFields = [];
foreach ($fields as $f) {
    if (strpos($svc, "'" . $f . "'") === false && strpos($svc, '"' . $f . '"') === false) {
        $missingFields[] = $f;
    }
}
assertTrue(empty($missingFields), 'JS-consumed fields emitted by service'
    . (empty($missingFields) ? '' : ' - missing: ' . implode(', ', $missingFields)));

// Endpoint exposes the additive key.
$endpoint = file_get_contents(__DIR__ . '/../api/get-lab-insights.php');
assertTrue(strpos($endpoint, "'performance'") !== false
    && strpos($endpoint, 'computeLabPerformanceMetrics') !== false,
    'get-lab-insights.php exposes the performance block');
assertTrue(strpos($endpoint, "'recommendations'") !== false
    && strpos($endpoint, 'buildLabRecommendations') !== false
    && strpos($endpoint, 'lab-recommendations.php') !== false,
    'get-lab-insights.php exposes structured recommendations');

// ── UI polish contract ─────────────────────────────────────────────────
$css = file_get_contents(__DIR__ . '/../css/lab-insights.css');
$sharedCss = file_get_contents(__DIR__ . '/../css/analytics-pro.css');
assertTrue(strpos($main, 'liPerfSummary') !== false
    && strpos($main, 'ap-metrics-grid--compact') !== false
    && strpos($sharedCss, '.ap-now-strip') !== false,
    'overview uses the shared compact KPI grid + a separate now-strip');
assertTrue(strpos($css, '.li-trend-chart') !== false
    && preg_match('/\.li-trend-chart\s*\{[^}]*height:\s*(1[6-9]\d|2[0-4]\d)px/', $css),
    'trend chart height reduced below the shared 280px container');
assertTrue(strpos($sharedCss, '.ap-rec-list') !== false && strpos($sharedCss, '.ap-rec-attention') !== false
    && strpos($sharedCss, '.ap-rec-improvement') !== false && strpos($sharedCss, '.ap-rec-severity') !== false,
    'recommendation styles cover all severities with text labels');
assertTrue(strpos($sharedCss, '.li-metric-note-quiet') !== false
    && strpos($sharedCss, '.ap-metric-note-quiet') !== false,
    'quiet sample-size note style exists (shared + li- alias)');
assertTrue(strpos($main, 'id="liRecs"') !== false
    && strpos($main, 'id="liKpiGrid"') < strpos($main, 'id="liRecs"')
    && strpos($main, 'id="liRecs"') < strpos($main, 'insights.sections.lab_performance'),
    'Smart Recommendations sits after Overview and before Lab Performance');

// Label is a rate, not a count.
assertTrue(($locale['insights']['perf']['summary']['lab_remake_rate'] ?? '') === 'Lab-Attributed Remake Rate',
    'lab-attributed metric labelled as a rate');

// Date-range options: the redesign standardized on 30d/90d/12m presets plus
// all-time and a custom range (replacing the older 3/6/12/24-month options).
assertTrue(strpos($main, 'insights.filters.last_30_days') !== false
    && strpos($main, 'insights.filters.last_90_days') !== false
    && strpos($main, 'insights.filters.last_12_months') !== false
    && strpos($main, 'insights.filters.all_time') !== false
    && strpos($main, 'insights.filters.custom_range') !== false,
    'date-range options preserved');

// ── Regression guards (production incident: t() shadowed by local var) ──
// No function in this file may declare a local `var t`/`let t`/`const t`:
// `t()` resolves to window.t (js/i18n.js), and a local declaration would
// shadow it for the entire function scope.
assertTrue(!preg_match('/\b(var|let|const)\s+t\s*=/', $js),
    'no local `t` variable shadows the global t() translator');

// renderPerformance must degrade to the legacy layout on any render error,
// mirroring the backend's performance:null contract.
assertTrue(preg_match('/function renderPerformance\(data\)[\s\S]*?catch\s*\(e\)/', $js)
    && strpos($js, 'using legacy layout') !== false,
    'renderPerformance falls back to legacy on render exception');

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail > 0 ? 1 : 0);
