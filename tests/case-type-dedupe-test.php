<?php
/**
 * Case-type alias deduplication tests.
 *
 * 'Mixed' and 'Mixed Case Type' are legacy aliases sharing the 'mixed'
 * slug and the same display label. They must not both appear as
 * selectable dropdown options, while BOTH stored values must remain
 * valid (validation), displayable (label resolution), and reachable
 * (slug-aware filtering).
 */

$base = __DIR__ . '/..';

// case-view-preferences-store.php is the function library (the -store.php
// file), not the endpoint; case-view-preferences.php is the endpoint and
// would run the auth gate on include.
require_once $base . '/api/case-view-preferences-store.php';
require_once $base . '/api/case-types.php';

$passed = 0;
$failed = 0;

function assertTrue(string $name, bool $condition, ?string $detail = null): void {
    global $passed, $failed;
    if ($condition) {
        $passed++;
        echo "PASS: {$name}\n";
    } else {
        $failed++;
        echo "FAIL: {$name}" . ($detail ? " ({$detail})" : "") . "\n";
    }
}

// -- Alias slugs ----------------------------------------------------------

assertTrue('Mixed and Mixed Case Type share slug',
    normalizeCaseType('Mixed') === normalizeCaseType('Mixed Case Type'));
assertTrue('mixed slug is mixed', normalizeCaseType('Mixed') === 'mixed');
assertTrue('Mixed displays as Mixed Case Type',
    getCaseTypeDisplayLabel('Mixed') === 'Mixed Case Type');
assertTrue('Mixed Case Type displays as Mixed Case Type',
    getCaseTypeDisplayLabel('Mixed Case Type') === 'Mixed Case Type');

// -- Selectable list dedupes ----------------------------------------------

$selectable = getSelectableCaseTypes();
$slugs = array_map('normalizeCaseType', $selectable);
assertTrue('selectable has no slug duplicates',
    count($slugs) === count(array_unique($slugs)), json_encode($slugs));
assertTrue('selectable offers exactly one mixed option',
    count(array_filter($slugs, function ($s) { return $s === 'mixed'; })) === 1);
assertTrue('selectable keeps Mixed Case Type as the mixed option',
    in_array('Mixed Case Type', $selectable, true));
assertTrue('selectable drops the Mixed alias',
    !in_array('Mixed', $selectable, true));
assertTrue('selectable still offers legacy Implant',
    in_array('Implant', $selectable, true));
assertTrue('selectable contains every canonical type',
    count(array_diff(getCanonicalCaseTypes(), $selectable)) === 0);

// -- Filterable == selectable ----------------------------------------------

assertTrue('filterable equals selectable', getFilterableCaseTypes() === $selectable);

// -- Validation still accepts both stored aliases ---------------------------

assertTrue('Mixed remains a valid stored type', isValidCaseType('Mixed'));
assertTrue('Mixed Case Type remains a valid stored type', isValidCaseType('Mixed Case Type'));
assertTrue('all-known still contains both aliases',
    in_array('Mixed', getAllKnownCaseTypes(), true)
    && in_array('Mixed Case Type', getAllKnownCaseTypes(), true));

// -- Preferences allowlist accepts the alias ---------------------------------

foreach (['Mixed', 'Mixed Case Type'] as $stored) {
    try {
        normalizeCaseViewPreferences(['filters' => ['filterCaseType' => $stored]], true);
        assertTrue("preferences accept stored '{$stored}'", true);
    } catch (Throwable $e) {
        assertTrue("preferences accept stored '{$stored}'", false, $e->getMessage());
    }
}
try {
    normalizeCaseViewPreferences(['filters' => ['filterCaseType' => 'Not A Type']], true);
    assertTrue('preferences reject unknown type', false);
} catch (Throwable $e) {
    assertTrue('preferences reject unknown type', true);
}

// -- Rendered options -------------------------------------------------------

$html = renderCaseTypeOptions(getSelectableCaseTypes());
assertTrue('rendered options contain one Mixed Case Type option',
    substr_count($html, '<option value="Mixed Case Type"') === 1
    && substr_count($html, '>Mixed Case Type<') === 1, $html);
assertTrue('rendered options contain no <option value="Mixed">',
    strpos($html, '<option value="Mixed"') === false);

// -- Source wiring -----------------------------------------------------------

$main = file_get_contents($base . '/main.php');
assertTrue('main.php filter select uses filterable list',
    substr_count($main, 'renderCaseTypeOptions(getFilterableCaseTypes())') === 2);
// The create/edit select deliberately uses the CREATABLE (canonical-only)
// list: new cases must pick a canonical type, while editing a case stored
// under a legacy value re-injects that value client-side (documented in
// api/case-types.php). The rendered-output checks above already prove the
// mixed representative appears exactly once and legacy 'Mixed' never does,
// which is strictly stronger than grepping the markup for literal options.
assertTrue('main.php edit select uses creatable (canonical) list',
    strpos($main, 'renderCaseTypeOptions(getCreatableCaseTypes())') !== false);
assertTrue('main.php edit select renders no legacy literal Mixed option',
    strpos($main, '<option value="Mixed">') === false);

$fakeGen = file_get_contents($base . '/api/generate-fake-cases.php');
assertTrue('fake-case generator derives types from canonical source',
    strpos($fakeGen, 'getCanonicalCaseTypes()') !== false
    && strpos($fakeGen, "'Mixed'") === false);

$demoGen = file_get_contents($base . '/api/generate-dental-practice-demo-data.php');
assertTrue('demo-data generator writes no legacy Mixed value',
    strpos($demoGen, "'Mixed'") === false && strpos($demoGen, '"Mixed"') === false);

$listCases = file_get_contents($base . '/api/list-cases.php');
assertTrue('list-cases filters case_type by normalized slug',
    strpos($listCases, 'normalizeCaseType($filterCaseType)') !== false);

$app = file_get_contents($base . '/js/app.js');
assertTrue('app.js archived filter is slug-aware',
    strpos($app, 'getCaseTypeSlug') !== false);
assertTrue('app.js edit populate has slug fallback',
    substr_count($app, 'getCaseTypeSlug') >= 2);

$search = file_get_contents($base . '/js/patient-search.js');
assertTrue('patient-search kanban filter is slug-aware',
    strpos($search, 'getCaseTypeSlug') !== false);

$i18n = file_get_contents($base . '/js/i18n.js');
assertTrue('i18n.js exports getCaseTypeSlug',
    strpos($i18n, 'global.getCaseTypeSlug') !== false);

// -- Full alias scan: no other slug groups hide duplicates ---------------------

$allSlugs = array_map('normalizeCaseType', getAllKnownCaseTypes());
$dupeSlugs = array_filter(array_count_values($allSlugs), function ($c) { return $c > 1; });
assertTrue('mixed is the only multi-value slug group',
    array_keys($dupeSlugs) === ['mixed'], json_encode($dupeSlugs));

echo "\n=== {$passed} passed, {$failed} failed ===\n";
exit($failed > 0 ? 1 : 0);
