<?php
/**
 * Source-level regression test for the Archived Cases search/filter/sort
 * implementation. Verifies the security and structural properties of
 * api/get-archived-cases.php, the archive toolbar markup in main.php,
 * the state-driven frontend in js/app.js, and the i18n keys.
 *
 * Run: php tests/archive-filters-test.php
 */

$root = dirname(__DIR__);
$api = file_get_contents($root . '/api/get-archived-cases.php');
$main = file_get_contents($root . '/main.php');
$app = file_get_contents($root . '/js/app.js');
$css = file_get_contents($root . '/css/app.css');
$mobileCss = file_get_contents($root . '/css/mobile.css');
$locale = json_decode(file_get_contents($root . '/locales/en-US.json'), true);

$passed = 0; $failed = 0;
function check($name, $cond) {
    global $passed, $failed;
    if ($cond) { $passed++; echo "PASS $name\n"; }
    else { $failed++; echo "FAIL $name\n"; }
}

// ---- Endpoint: security ----
check('endpoint requires valid practice context', strpos($api, 'requireValidPracticeContext()') !== false);
// Scoping evolved to org-aware multi-practice authorization: the endpoint
// builds its practice filter through buildAuthorizedPracticeScopeSql over
// cc.practice_id (covers single-practice and organization-wide scopes).
check('endpoint scopes to practice_id', strpos($api, "buildAuthorizedPracticeScopeSql(\$scopePracticeIds, 'cc.practice_id')") !== false);
check('endpoint enforces archived = 1', strpos($api, 'cc.archived = 1') !== false);
check('endpoint honors limited visibility', strpos($api, 'hasLimitedVisibility') !== false);
check('all user input bound as parameters (no $_GET interpolation into SQL)',
    preg_match('/(WHERE|ORDER BY|LIMIT)[^;]*\$_GET/', $api) === 0);
check('sort field whitelist', strpos($api, 'in_array($_GET[\'sort\'], $ARCHIVE_SORTS, true)') !== false);
check('sort direction whitelist', strpos($api, 'strtolower($_GET[\'dir\']) === \'asc\'') !== false);
check('pageSize capped', strpos($api, 'min(200') !== false);
check('invalid date range returns 400', strpos($api, "'invalid_date_range'") !== false && strpos($api, 'http_response_code(400)') !== false);
check('meta mode returns dentist list', strpos($api, "\$_GET['meta']") !== false && strpos($api, "'dentists'") !== false);
check('response includes filtered and unfiltered counts', strpos($api, "'totalCount'") !== false && strpos($api, "'totalArchived'") !== false);
check('SQL path exists for default view', strpos($api, '$useSqlPath') !== false && strpos($api, 'LIMIT :limit OFFSET :offset') !== false);
check('PHP path decrypts for search/sort', strpos($api, 'PIIEncryption::decrypt') !== false && strpos($api, 'mb_strtolower') !== false);
check('date filters use format-agnostic LEFT(col,10) compares', strpos($api, 'LEFT(cc.archived_date, 10)') !== false && strpos($api, 'LEFT(cc.creation_date, 10)') !== false);
check('case-type filter is slug-aware (map inversion)', strpos($api, 'getCaseTypeMap()') !== false && strpos($api, 'normalizeCaseType') !== false);
check('null-safe ordering (empties last)', strpos($api, "archived_date IS NULL") !== false && strpos($api, '$emptyA') !== false);

// ---- main.php markup ----
check('status select present', strpos($main, 'id="archivedStatus"') !== false);
check('status options rendered from workflow labels', strpos($main, '$allWorkflowStageLabels') !== false);
check('dentist select present', strpos($main, 'id="archivedDentist"') !== false);
check('created-date select present', strpos($main, 'id="archivedCreatedRange"') !== false);
check('custom range options present', substr_count($main, 'value="custom"') >= 2);
check('custom range inputs have labels', substr_count($main, 'type="date" id="archived') >= 4);
check('active-filters chips container', strpos($main, 'id="archivedActiveFilters"') !== false);
check('date error container', strpos($main, 'id="archivedDateError"') !== false);
// The PHI audit table reuses .archived-sort, so scope the count to the
// archived-cases modal markup.
$archiveModalMarkup = substr($main, strpos($main, 'id="archivedCasesModal"'), strpos($main, 'id="phiAuditModal"') - strpos($main, 'id="archivedCasesModal"'));
check('sortable headers use buttons', substr_count($archiveModalMarkup, 'class="archived-sort" data-sort=') === 6);
check('sort columns cover all fields', strpos($main, 'data-sort="patient"') !== false && strpos($main, 'data-sort="archived"') !== false && strpos($main, 'data-sort="created"') !== false);

// ---- app.js ----
check('single state source of truth', strpos($app, 'archivedFilterDefaults') !== false && strpos($app, 'archivedState') !== false);
check('server-side query params built from state', strpos($app, 'archivedQueryParams') !== false);
check('no more fetch-all hack (pageSize 1000 removed)', strpos($app, 'pageSize: 1000') === false && strpos($app, 'pageSize=1000') === false);
check('debounced search', strpos($app, 'archivedSearchDebounce') !== false);
check('clear resets state not just controls', strpos($app, 'archivedState = Object.assign({}, archivedFilterDefaults)') !== false);
check('chips rendered with remove buttons', strpos($app, 'archive-filter-chip-remove') !== false && strpos($app, 'renderArchivedChips') !== false);
check('aria-sort managed on headers', strpos($app, "setAttribute('aria-sort'") !== false);
check('date-range validation before fetch', strpos($app, 'archivedCustomRangeValid') !== false);
check('empty state differentiates filtered vs unfiltered', strpos($app, 'archivedFiltersAreActive()') !== false && strpos($app, 'archivedEmptyClear') !== false);
check('result count uses start/end/total', strpos($app, 'results_range') !== false);
check('dentist meta fetch on open', substr_count($app, 'loadArchivedDentists()') >= 3);
check('PII names escaped on render', strpos($app, "escapeHtml((case_.patientFirstName") !== false);

// ---- CSS ----
check('sortable header styles', strpos($css, '.archived-sort') !== false);
check('chip styles', strpos($css, '.archive-filter-chip') !== false);
check('custom range styles', strpos($css, '.archived-custom-range') !== false);
check('mobile custom-range rules', strpos($mobileCss, '.archived-custom-range') !== false);

// ---- i18n ----
$archive = $locale['archive'] ?? [];
$requiredKeys = [
    'filters.all_statuses', 'filters.all_dentists', 'filters.custom_range',
    'filters.clear_filters', 'filters.archived_label', 'filters.created_label',
    'filters.created_all', 'filters.archived_from', 'filters.archived_to',
    'filters.created_from', 'filters.created_to', 'filters.invalid_date_range',
    'filters.remove_filter', 'active_filters.search',
    'sort.sort_by', 'sort.sorted_by', 'sort.ascending', 'sort.descending',
    'pagination.results_range',
];
foreach ($requiredKeys as $key) {
    $node = $archive;
    $ok = true;
    foreach (explode('.', $key) as $part) {
        if (!isset($node[$part])) { $ok = false; break; }
        $node = $node[$part];
    }
    check("i18n key archive.$key", $ok);
}
check('search placeholder updated', ($archive['search']['placeholder'] ?? '') === 'Search archived cases...');
check('no-match empty state copy', strpos($archive['empty']['no_matches'] ?? '', 'current search and filters') !== false);

echo "\n$passed passed, $failed failed\n";
exit($failed ? 1 : 0);
