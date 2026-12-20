<?php
/**
 * Source-level regression test for the PHI access audit feature.
 * Verifies the centralized logging helper, endpoint instrumentation, the
 * admin report endpoint, UI markup, JS module, i18n keys, and the migration.
 *
 * Run: php tests/phi-audit-test.php
 */

$root = dirname(__DIR__);
$hipaa = file_get_contents($root . '/api/hipaa-compliance.php');
$att = file_get_contents($root . '/api/attachment-content.php');
$signed = file_get_contents($root . '/api/download-signed-url.php');
$zip = file_get_contents($root . '/api/download-case-attachments-zip.php');
$export = file_get_contents($root . '/api/data-export.php');
$getcase = file_get_contents($root . '/api/get-case.php');
$print = file_get_contents($root . '/api/print-case.php');
$list = file_get_contents($root . '/api/list-cases.php');
$report = file_get_contents($root . '/api/phi-access-log.php');
$migration = file_get_contents($root . '/migrations/2026_10_01_phi_access_log_resources.php');
// CRLF-normalized: checkout line endings are platform-dependent
$main = str_replace("\r\n", "\n", file_get_contents($root . '/main.php'));
$app = file_get_contents($root . '/js/app.js');
$mobileCss = file_get_contents($root . '/css/mobile.css');
$locale = json_decode(file_get_contents($root . '/locales/en-US.json'), true);

$passed = 0; $failed = 0;
function check($name, $cond) {
    global $passed, $failed;
    if ($cond) { $passed++; echo "PASS $name\n"; }
    else { $failed++; echo "FAIL $name\n"; }
}

// ---- Central helper ----
check('action constants defined', strpos($hipaa, "PHI_ACTION_CASE_VIEW', 'view_case'") !== false);
check('all actions in allowlist', strpos($hipaa, 'function getPHIAccessActions') !== false
    && substr_count($hipaa, 'PHI_ACTION_') >= 9);
check('unknown actions refused + logged', strpos($hipaa, 'Refusing non-allowlisted PHI access type') !== false);
check('resource_type defaults from action', strpos($hipaa, 'getPHIAccessActionResourceType') !== false);
check('meta keys whitelisted', strpos($hipaa, 'getPHILogMetaAllowedKeys') !== false
    && strpos($hipaa, "'file_count'") !== false && strpos($hipaa, "'export_id'") !== false);
check('dedupe applies to view actions only', strpos($hipaa, 'getPHILogDedupeEligibleActions') !== false
    && strpos($hipaa, 'PHI_LOG_DEDUPE_SECONDS') !== false
    && strpos($hipaa, 'PHI_ACTION_ATTACHMENT_DOWNLOAD') !== false);
check('dedupe query matches user+action+resource', strpos($hipaa, 'accessed_at >= DATE_SUB') !== false
    && strpos($hipaa, 'resource_id <=> :resource_id') !== false);
check('log failure is error_log only (does not block)', strpos($hipaa, "error_log('[HIPAA] Error logging PHI access") !== false);
check('INSERT writes new columns', strpos($hipaa, 'resource_type, resource_id, meta_json') !== false);
check('schema adds resource columns idempotently', strpos($hipaa, "in_array('resource_type', \$logColumns)") !== false
    && strpos($hipaa, "in_array('meta_json', \$logColumns)") !== false);
check('composite index (practice_id, accessed_at)', strpos($hipaa, 'idx_practice_accessed') !== false);

// ---- Endpoint instrumentation ----
check('attachment-content includes hipaa helper', strpos($att, "hipaa-compliance.php") !== false);
// The endpoint has two serving paths (GCS stream + dev local fallback), each
// with its own audit call. The invariant: EVERY audit call happens after
// authorization, and the streaming path's call happens after the existence
// check. First occurrence is the dev-fallback path; last is the GCS path.
check('attachment view logged after auth + existence',
    strpos($att, 'auditAttachmentAccess(PHI_ACTION_ATTACHMENT_VIEW') !== false
    && strrpos($att, 'auditAttachmentAccess(PHI_ACTION_ATTACHMENT_VIEW') > strpos($att, '$object->exists()')
    && strpos($att, 'auditAttachmentAccess(PHI_ACTION_ATTACHMENT_VIEW') > strpos($att, 'requireCaseAccess'));
check('centralized attachment audit helper exists', strpos($hipaa, 'function auditAttachmentAccess') !== false
    && strpos($hipaa, 'logPHIAccess($accessType, $auditCaseId, $meta, $resourceType') !== false);
check('helper derives comment_image + pending case context', strpos($hipaa, "'/comments/'") !== false
    && strpos($hipaa, "'comment_image'") !== false && strpos($hipaa, "'pending_'") !== false);
check('helper strips user filename from resource_id',
    strpos($hipaa, "strpos(\$objectName, '-')") !== false
    && strpos($hipaa, 'substr($objectName, 0, $dashPos)') !== false
    && strpos($hipaa, 'logPHIAccess($accessType, $auditCaseId, $meta, $resourceType, $storagePath)') === false);
check('denied cross-practice access logged via security convention', strpos($att, "logSecurityEvent('attachment_access_denied'") !== false
    && substr_count($att, "'attachment_access_denied'") >= 2);

check('signed-url includes hipaa helper', strpos($signed, 'hipaa-compliance.php') !== false);
check('download logged after URL generation',
    strpos($signed, 'auditAttachmentAccess(PHI_ACTION_ATTACHMENT_DOWNLOAD') !== false
    && strpos($signed, 'auditAttachmentAccess(PHI_ACTION_ATTACHMENT_DOWNLOAD') > strpos($signed, 'generateSignedDownloadUrl'));
check('signed-url denied access logged', strpos($signed, "logSecurityEvent('attachment_access_denied'") !== false);

check('zip includes hipaa helper', strpos($zip, 'hipaa-compliance.php') !== false);
check('zip logs single bulk event with file_count',
    strpos($zip, 'logPHIAccess(PHI_ACTION_ATTACHMENTS_ZIP') !== false && strpos($zip, "'file_count' => count(\$eligible)") !== false);
check('zip logging after access check', strpos($zip, 'logPHIAccess(PHI_ACTION_ATTACHMENTS_ZIP') > strpos($zip, 'requireCaseAccess'));
check('zip logging before stream output', strpos($zip, 'logPHIAccess(PHI_ACTION_ATTACHMENTS_ZIP') < strpos($zip, 'Content-Type: application/zip'));

check('export includes hipaa helper', strpos($export, 'hipaa-compliance.php') !== false);
check('export generation logged', strpos($export, 'logPHIAccess(PHI_ACTION_DATA_EXPORT') !== false
    && strpos($export, "'export_id' => \$exportId") !== false);
check('export download logged separately', strpos($export, 'PHI_ACTION_DATA_EXPORT_DOWNLOAD') !== false);
check('export download log before readfile', strpos($export, 'PHI_ACTION_DATA_EXPORT_DOWNLOAD') < strpos($export, 'readfile('));

check('get-case still logs view_case', strpos($getcase, "logPHIAccess(PHI_ACTION_CASE_VIEW") !== false
    && strpos($getcase, "logPHIAccess(PHI_ACTION_CASE_ATTACHMENTS_VIEW") !== false);
check('print still logs print_case', strpos($print, "logPHIAccess(PHI_ACTION_CASE_PRINT") !== false);
check('no free-form action strings remain', strpos($getcase, "logPHIAccess('") === false
    && strpos($print, "logPHIAccess('") === false && strpos($att, "logPHIAccess('") === false
    && strpos($signed, "logPHIAccess('") === false && strpos($zip, "logPHIAccess('") === false);
check('case list endpoint intentionally not PHI-logged (ambient)', strpos($list, 'logPHIAccess') === false);

// ---- Report endpoint ----
check('report requires practice context', strpos($report, 'requireValidPracticeContext()') !== false);
check('report is admin-only', strpos($report, 'isPracticeAdmin($currentPracticeId)') !== false
    && strpos($report, 'http_response_code(403)') !== false);
check('report blocks lab collaborators', strpos($report, 'requireNotLabCollaborator') !== false);
check('report scopes WHERE practice_id', strpos($report, 'pal.practice_id = :practice_id') !== false);
check('sort whitelist enforced', strpos($report, 'PHI_AUDIT_SORTS') !== false
    && strpos($report, "in_array(\$params['sort'] ?? '', PHI_AUDIT_SORTS, true)") !== false);
check('direction whitelist', strpos($report, "=== 'asc' ? 'ASC' : 'DESC'") !== false);
check('action filter allowlisted', strpos($report, 'in_array($action, getPHIAccessActions(), true)') !== false);
check('resource_type filter allowlisted', strpos($report, 'PHI_AUDIT_RESOURCE_TYPES') !== false);
check('tracking_number filter escapes LIKE wildcards', strpos($report, "ESCAPE") !== false && strpos($report, 'strtr($trackingFilter') !== false);
check('tracking filter matches resolved tracking number, not case_id', strpos($report, 'cc.tracking_number LIKE :filter_tracking') !== false
    && strpos($report, "pal.case_id LIKE") === false);
check('cases_cache join is practice-scoped', strpos($report, 'cc.case_id = pal.case_id AND cc.practice_id = pal.practice_id') !== false);
check('report resolves tracking number via join', strpos($report, 'cc.tracking_number AS case_tracking_number') !== false);
check('report exposes has_case instead of raw case_id', strpos($report, '(pal.case_id IS NOT NULL) AS has_case') !== false);
check('internal case_id not selected for display', strpos($report, 'pal.case_id,') === false);
check('CSV exports tracking_number column', strpos($report, "'tracking_number', 'metadata'") !== false);
check('CSV never writes raw case_id', strpos($report, "\$row['case_id']") === false);
check('CSV unresolved case uses localized fallback', strpos($report, "t('phiAudit.unavailable')") !== false);
check('tracking_number sort whitelisted + mapped', strpos($report, "'tracking_number'") !== false
    && strpos($report, "\$sortExpr = 'cc.tracking_number'") !== false);
check('no $_GET interpolation into SQL', preg_match('/(WHERE|ORDER BY|LIMIT)\s+[^;]*\$_GET/', $report) === 0);
check('custom range inclusive end-of-day', strpos($report, 'DATE_ADD(:date_to, INTERVAL 1 DAY)') !== false);
check('invalid custom range falls back to default', strpos($report, 'PHI_AUDIT_DEFAULT_DAYS') !== false);
check('page_size capped', strpos($report, 'min(100') !== false);
check('page step-back when filtered set shrinks', strpos($report, '$page > $totalPages') !== false);
check('CSV is POST + CSRF', strpos($report, "requireCsrfToken()") !== false
    && strpos($report, "\$_SERVER['REQUEST_METHOD'] !== 'POST'") !== false);
check('CSV export self-logs once', strpos($report, 'PHI_ACTION_AUDIT_REPORT_EXPORT') !== false);
check('CSV capped', strpos($report, 'PHI_AUDIT_CSV_LIMIT') !== false);
check('CSV shows basename not full path', strpos($report, 'basename((string)$row[') !== false);
check('meta endpoint lists users/actions/resource types', strpos($report, 'buildPhiAuditMeta') !== false);
check('report joins users for display name', strpos($report, "CONCAT(u.first_name, ' ', u.last_name)") !== false);

// ---- Migration ----
check('migration is idempotent (per-column SHOW guards)', strpos($migration, 'SHOW COLUMNS FROM phi_access_log') !== false
    && substr_count($migration, 'if (!$quoted(') >= 3 && strpos($migration, 'SHOW INDEX FROM phi_access_log') !== false);
check('migration adds all three columns', strpos($migration, 'resource_type') !== false
    && strpos($migration, 'resource_id') !== false && strpos($migration, 'meta_json') !== false);
check('migration adds composite index', strpos($migration, 'idx_practice_accessed') !== false);
check('migration preserves existing rows (no DELETE/TRUNCATE/UPDATE)',
    preg_match('/(DELETE|TRUNCATE|UPDATE)\s+(FROM\s+)?phi_access_log/i', $migration) === 0);
check('migration entry-point gated', strpos($migration, 'isMigrationEntryPoint') !== false);

// ---- UI markup ----
check('audit section admin-gated server-side', strpos($main, 'if ($isCurrentUserPracticeAdmin): ?>') !== false
    && strpos($main, 'phiAuditOpenBtn') !== false);
check('modal admin-gated server-side', substr_count($main, 'id="phiAuditModal"') === 1
    && strpos($main, 'if ($isCurrentUserPracticeAdmin): ?>' . "\n" . '      <!-- PHI Access Audit Modal') !== false);
check('date preset default 30 days', strpos($main, '<option value="30" selected>') !== false);
check('all filter controls present', strpos($main, 'id="phiAuditUser"') !== false
    && strpos($main, 'id="phiAuditAction"') !== false && strpos($main, 'id="phiAuditResource"') !== false
    && strpos($main, 'id="phiAuditTracking"') !== false);
check('custom range inputs labeled', strpos($main, 'for="phiAuditFrom"') !== false && strpos($main, 'for="phiAuditTo"') !== false);
check('sortable headers on audit table', substr_count($main, 'class="archived-sort" data-sort="') >= 11); // 6 archive + 5 audit
check('chips + error containers present', strpos($main, 'id="phiAuditActiveFilters"') !== false
    && strpos($main, 'id="phiAuditDateError"') !== false);
check('CSV export button present', strpos($main, 'id="phiAuditExportCsv"') !== false);

// ---- app.js module ----
check('module gated on markup presence', strpos($app, 'phiAuditModal && phiAuditOpenBtn') !== false);
check('single state source', strpos($app, 'phiAuditDefaults') !== false && strpos($app, 'phiAuditState') !== false);
check('server-side params', strpos($app, 'phiAuditQueryParams') !== false && strpos($app, 'api/phi-access-log.php') !== false);
check('chips + individual removal', strpos($app, 'renderPhiAuditChips') !== false && strpos($app, 'removePhiAuditChip') !== false);
check('aria-sort managed', strpos($app, 'updatePhiAuditSortHeaders') !== false && strpos($app, "setAttribute('aria-sort'") !== false);
check('debounced tracking number filter', strpos($app, 'phiAuditTrackingDebounce') !== false);
check('case cell uses tracking number + localized fallback', strpos($app, 'phiAuditCaseCell') !== false
    && strpos($app, "t('phiAudit.unavailable')") !== false && strpos($app, 'entry.case_tracking_number') !== false);
check('case cell never renders raw case_id', strpos($app, "escapeHtml(entry.case_id") === false);
check('CSV via POST form + csrf', strpos($app, "api/phi-access-log.php?action=export") !== false
    && strpos($app, "add('csrf_token', csrfToken)") !== false);
check('empty states differentiated', strpos($app, 'phiAudit.empty_filtered') !== false && strpos($app, 'phiAudit.empty') !== false);
check('localized timestamps', strpos($app, 'phiAuditFormatTimestamp') !== false && strpos($app, 'I18n.formatDate') !== false);
check('resource id shows basename only', strpos($app, "split('/').pop()") !== false);
check('action labels translated with raw fallback', strpos($app, "t('phiAudit.actions.' + action) || action") !== false);

// ---- CSS ----
check('mobile rules for audit modal', strpos($mobileCss, '#phiAuditModal') !== false);
check('mobile: audit table scrolls horizontally', strpos($mobileCss, '#phiAuditModal .archived-table-container') !== false);

// ---- i18n ----
check('phiAudit keys exist', isset($locale['phiAudit']['title'], $locale['phiAudit']['actions']['view_case'],
    $locale['phiAudit']['actions']['download_attachments_zip'], $locale['phiAudit']['resources']['comment_image'],
    $locale['phiAudit']['empty_filtered'], $locale['phiAudit']['export_csv'], $locale['phiAudit']['access_denied']));
check('tracking number filter + unavailable keys exist', isset($locale['phiAudit']['filters']['tracking_number'],
    $locale['phiAudit']['filters']['tracking_number_placeholder'], $locale['phiAudit']['unavailable']));
check('old case_id filter keys removed', !isset($locale['phiAudit']['filters']['case_id'])
    && !isset($locale['phiAudit']['filters']['case_id_placeholder']));
check('count uses interpolation', strpos($locale['phiAudit']['count'], '{from}') !== false);

echo "\n{$passed} passed, {$failed} failed\n";
exit($failed ? 1 : 0);
