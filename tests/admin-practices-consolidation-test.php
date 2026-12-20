<?php
/** Static regression coverage for the consolidated Practices redesign. */
declare(strict_types=1);
$baseDir = __DIR__ . '/..';
$failures = [];
$passes = 0;
function ok(bool $cond, string $message): void { global $failures,$passes; if ($cond) $passes++; else $failures[]=$message; }
function has(string $path,string $needle,string $message): void { $c=@file_get_contents($path); ok($c!==false && strpos($c,$needle)!==false,$message); }
function rx(string $path,string $pattern,string $message): void { $c=@file_get_contents($path); ok($c!==false && preg_match($pattern,$c)===1,$message); }

$admin = $baseDir.'/admin-practices.php';
$api = $baseDir.'/api/admin-practices.php';
$metrics = $baseDir.'/api/admin-practice-metrics.php';
$overviewApi = $baseDir.'/api/platform-admin-overview.php';
$overview = $baseDir.'/platform-admin.php';

// Five-tab information architecture and backward-compatible usage links.
has($admin,"const DETAIL_TABS = ['summary', 'users', 'settings', 'integrations', 'audit'];",'detail must expose exactly five consolidated tabs');
has($admin,"if (deepTab === 'usage') deepTab = 'summary';",'legacy tab=usage deep links must map to Summary');
has($admin,"summary: 'admin_practices.tabs_summary'",'Summary tab must use a locale key');
has($admin,"integrations: 'admin_practices.tabs_integrations'",'Integrations tab must use a locale key');
has($admin,"audit: 'admin_practices.tabs_compliance'",'Audit tab must use the existing locale key');

// Practice navigation, tab persistence, unsaved-settings protection, and scroll restoration.
foreach (['practiceSwitcherInput','renderPracticeSwitcherResults','navigatePractice(-1)','navigatePractice(1)','practicePosition(practiceId)','confirmDiscardSettingsChanges','adminPracticeDirectoryScroll','loadTabByName(currentDetailTab, practiceId)'] as $needle) {
    has($admin,$needle,'missing practice navigation/state feature: '.$needle);
}
has($admin,'You have unsaved settings changes. Discard them and switch practices?','settings navigation guard must warn about unsaved changes');
has($admin,"stats.style.display = 'none'",'platform-wide practice count cards must be hidden in detail view');
rx($admin,'/\.detail-content\s*\{[^}]*max-height:\s*none/s','detail content must use normal page scrolling rather than nested scrolling');

// Directory operational columns, filters, sorting, and compact layout.
foreach (['col-subscription','col-trial','col-users','col-cases','col-login','col-storage','col-integration','col-actions'] as $col) {
    has($admin,$col,'missing consolidated directory column '.$col);
}
foreach (['subscriptionFilter','storageFilter','integrationFilter','activityFilter','demoFilter','trial_window','registered'] as $filter) {
    has($admin,$filter,'missing directory filter '.$filter);
}
has($admin,"case 'cases': return (p.case_metrics && p.case_metrics.total_cases)",'case sorting must use total canonical cases');
has($admin,"case 'login': return (p.adoption && p.adoption.last_login) || '';",'last-login sorting must be distinct from practice-specific activity sorting');
has($admin,"case 'activity': return p.last_practice_activity_at || '';",'practice-specific activity must remain sortable');
has($admin,'directory-table-wrap','directory must use an accessible horizontal overflow wrapper');
has($admin,'width:21%; min-width:0;','practice column must not dominate directory width');
has($admin,'Not measured','uncalculated storage must use neutral measured-state wording');
has($admin,'No integration','unconfigured integrations must use neutral concise wording');

// Summary consolidation.
foreach (['Practice identity &amp; ownership','Subscription &amp; trial','Case activity &amp; adoption','Storage usage &amp; measurement','summary-metric-strip','Storage breakdown','refreshStorageUsage'] as $needle) {
    has($admin,$needle,'missing Summary consolidated section/feature: '.$needle);
}
has($admin,'Account-wide last login','Summary must distinguish account-wide login');
has($admin,'Last practice-specific activity','Summary must distinguish practice-specific activity');
has($admin,'adoption.last_case_activity','Summary practice-specific activity must use case activity rather than account-wide login');

// Users and Settings preservation and usability.
foreach (['Role & permissions','Security &amp; timeout','2FA enabled','classifyPracticeUser','openEmailModal','Practice activity'] as $needle) {
    has($admin,$needle,'missing Users tab data/action: '.$needle);
}
foreach (['General practice information','Security &amp; inactivity','Display &amp; behavior','Due date highlighting','Workflow stages','Assignments &amp; labs','Other configuration','Default inactivity timeout','Member customization permitted','Maximum member timeout','Read-only in super-admin','Practice configuration','Notification recipients','Incoming Scans'] as $needle) {
    has($admin,$needle,'missing Settings visibility/security field: '.$needle);
}
has($admin,'grid-template-columns:minmax(155px,42%)','settings rows must use consistent two-column label/control alignment');
has($admin,'settings-save-bar','settings save action must be easy to locate');
has($admin,'user-actions','user Email and Classify actions must remain side by side');
foreach (['save_settings','extend_trial','set_plan_override','set_country','refresh_storage','set_user_classification','set_integration_notification_channel'] as $action) {
    has($api,"case '".$action."'",'missing preserved administrative action '.$action);
}

has($admin,'confirmPermanentPracticeDeletion','permanent deletion must remain accessible when retention eligible');
has($admin,'Permanently Delete Practice','permanent deletion control must be explicit');
has($admin,'Deletion reconcile: last run','integration detail must preserve deletion reconciliation state');
has($baseDir.'/api/hipaa-compliance.php',"'can_delete' =>",'compliance summary must expose deletion eligibility');

// Agreement evidence compatibility fix and integration detail security boundary.
has($api,"TRIM(CONCAT(COALESCE(u.first_name, ''), ' ', COALESCE(u.last_name, ''))) AS user_name",'agreement acceptance query must use existing first/last name columns');
has($api,"case 'integration_detail'",'lazy per-practice integration detail endpoint must exist');
has($api,"if (empty(\$_SESSION['db_user_id']))",'admin practice API must retain the authenticated-session gate');
has($api,'isSuperUser($appConfig, $userEmail)','admin practice API must retain the super-user authorization gate');
has($metrics,'function apmBatchStorageUsage','batched cached storage projection missing');
has($metrics,'function apmBatchCaseInventory','batched case inventory projection missing');
has($metrics,'function apmBatchIntegrationHealth','batched integration health projection missing');

// Overview hierarchy, plural grammar, demo scope propagation, and storage consistency.
foreach (['Paying customers','Active trials','Active practices · 30d','Case activity · 30d','Practice scope','Usage & storage'] as $needle) {
    has($overview,$needle,'missing Overview hierarchy element: '.$needle);
}
has($overview,'demo=exclude','Overview directory links must carry demo exclusion by default');
has($overview,'registered=30d','Overview recent registrations must link to the filtered directory');
has($overviewApi,'practice has integration errors or stopped sync','integration attention label must support singular grammar');
has($overviewApi,'practice has no practice-specific activity in 30 days','inactive-activity attention label must support singular grammar');
has($overviewApi,"'calculated' => 0",'overview storage payload must distinguish calculated measurement coverage');
has($overview,'Largest measured storage consumers','overview storage list must use the same cached-measurement scope as its count');

// Translation completeness for new tab labels in every locale.
foreach (glob($baseDir.'/locales/*.json') as $file) {
    $json=json_decode(file_get_contents($file),true);
    $name=basename($file);
    ok(is_array($json),$name.' must be valid JSON');
    if (is_array($json)) {
        ok(!empty($json['admin_practices']['tabs_summary']),$name.' missing admin_practices.tabs_summary');
        ok(!empty($json['admin_practices']['tabs_integrations']),$name.' missing admin_practices.tabs_integrations');
        ok(!empty($json['admin_practices']['tabs_compliance']),$name.' missing admin_practices.tabs_compliance');
    }
}

if ($failures) { echo "FAILURES: ".count($failures)."\n"; foreach($failures as $f)echo "- $f\n"; echo "PASSES: $passes\n"; exit(1); }
echo "All $passes consolidated practice administration checks passed.\n";
exit(0);
