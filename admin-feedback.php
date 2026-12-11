<?php
/**
 * Platform Administration > Customer Feedback
 * Tabs: Overview, Surveys, Campaigns, Responses, Testimonials, Settings.
 * Mutations go through api/survey-admin.php (CSRF + super-user + audit logged).
 */

require_once __DIR__ . '/api/session.php';
require_once __DIR__ . '/api/appConfig.php';
require_once __DIR__ . '/api/csrf.php';
require_once __DIR__ . '/api/security-headers.php';
setSecurityHeaders();

if (empty($_SESSION['db_user_id'])) {
    header('Location: login.php');
    exit;
}

require_once __DIR__ . '/api/dev-tools-access.php';
require_once __DIR__ . '/api/asset-url.php';
require_once __DIR__ . '/api/survey-store.php';
require_once __DIR__ . '/admin-layout.php';

$userEmail = $_SESSION['user_email'] ?? '';
if (!isSuperUser($appConfig, $userEmail)) {
    header('Location: main.php');
    exit;
}
require_once __DIR__ . '/api/feature-flags.php';
if (!isFeatureEnabled('CUSTOMER_FEEDBACK')) { echo 'Customer Feedback is disabled (CUSTOMER_FEEDBACK flag).'; exit; }
if (!dtSurveySchemaReady($pdo)) {
    echo 'Survey schema not installed — run migrations/2026_12_04_customer_feedback.php';
    exit;
}

$csrfToken = generateCsrfToken();
$tab = $_GET['tab'] ?? 'overview';
$tabs = ['overview' => 'Overview', 'surveys' => 'Surveys', 'campaigns' => 'Campaigns',
         'responses' => 'Responses', 'testimonials' => 'Testimonials', 'marketing' => 'Marketing', 'settings' => 'Settings'];
if (!isset($tabs[$tab])) $tab = 'overview';

function h($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
?>
<!DOCTYPE html>
<html lang="<?php echo getHtmlLang(); ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Customer Feedback — DentaTrak Admin</title>
<link rel="stylesheet" href="<?php echo appAssetUrl('css/admin.css'); ?>">
<style>
.fb-tabs{display:flex;gap:0;margin:12px 0 14px;border-bottom:1px solid #e5e7eb;flex-wrap:wrap;overflow-x:auto}
.fb-tabs a{padding:9px 16px;text-decoration:none;color:#6b7280;font-size:0.9rem;border-bottom:2px solid transparent;margin-bottom:-1px;white-space:nowrap}
.fb-tabs a:hover{color:#374151}
.fb-tabs a.active{color:#3b82f6;border-bottom-color:#3b82f6;font-weight:500;background:none}
.fb-card{background:#fff;border:1px solid #e5e7eb;border-radius:8px;padding:12px 14px;margin-bottom:10px}
.fb-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(150px,1fr));gap:8px}
.fb-kpi{background:#f8fafc;border:1px solid #e5e7eb;border-radius:8px;padding:8px 10px}
.fb-kpi .n{font-size:19px;font-weight:700;color:#0d7a8c;line-height:1.2}
.fb-kpi .l{font-size:12px;color:#6b7280}
table.fb{width:100%;border-collapse:collapse;font-size:14px}
table.fb th{text-align:left;padding:5px 8px;border-bottom:2px solid #e5e7eb;color:#6b7280;font-size:12px;text-transform:uppercase}
table.fb td{padding:5px 8px;border-bottom:1px solid #f3f4f6;vertical-align:top}
.badge{display:inline-block;padding:2px 8px;border-radius:10px;font-size:12px;background:#e5e7eb}
.badge.active,.badge.sent{background:#d1fae5;color:#065f46}
.badge.draft{background:#fef3c7;color:#92400e}
.badge.completed,.badge.approved{background:#d1fae5;color:#065f46}
.badge.cancelled,.badge.rejected,.badge.withdrawn{background:#fee2e2;color:#991b1b}
.badge.flagged{background:#fee2e2;color:#991b1b}
button.small, .btn-small{background:#0d7a8c;color:#fff;border:none;border-radius:5px;padding:5px 10px;font-size:12px;cursor:pointer;margin:1px}
button.gray{background:#6b7280}
button.red{background:#b42318}
input[type=text],input[type=email],input[type=number],input[type=date],select,textarea{padding:7px 9px;border:1px solid #d1d5db;border-radius:5px;font:inherit;font-size:14px}
.fb-form label{display:block;font-size:13px;color:#374151;margin:10px 0 4px}
.q-item{border:1px solid #e5e7eb;border-radius:6px;padding:10px;margin-bottom:8px;background:#fafafa}
.q-item .row{display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin-bottom:6px}
.flash{padding:10px 14px;border-radius:6px;margin-bottom:12px;display:none}
.flash.ok{display:block;background:#d1fae5;color:#065f46}
.flash.err{display:block;background:#fee2e2;color:#991b1b}
details{margin-top:6px}
</style>
</head>
<?php paAdminChrome('feedback', 'Customer Feedback', 'Surveys, campaigns, responses and testimonials'); ?>
<div class="pa-content">
<div class="fb-tabs">
<?php foreach ($tabs as $k => $label): ?>
    <a href="?tab=<?= $k ?>" class="<?= $tab === $k ? 'active' : '' ?>"><?= h($label) ?></a>
<?php endforeach; ?>
</div>
<div id="flash" class="flash"></div>

<?php
// ---------- Shared data ----------
$campaigns = $pdo->query("SELECT c.*, s.title AS survey_title, s.id AS survey_id,
    (SELECT COUNT(*) FROM survey_invitations i WHERE i.campaign_id = c.id) AS invitations,
    (SELECT COUNT(*) FROM survey_invitations i WHERE i.campaign_id = c.id AND i.status = 'completed') AS completed
    FROM survey_campaigns c JOIN survey_versions v ON v.id = c.survey_version_id JOIN surveys s ON s.id = v.survey_id
    ORDER BY c.updated_at DESC")->fetchAll(PDO::FETCH_ASSOC);
$surveys = $pdo->query("SELECT s.*, v.version_no FROM surveys s LEFT JOIN survey_versions v ON v.id = s.current_version_id ORDER BY s.updated_at DESC")->fetchAll(PDO::FETCH_ASSOC);
$versions = $pdo->query("SELECT v.id, v.version_no, s.title FROM survey_versions v JOIN surveys s ON s.id = v.survey_id ORDER BY s.title, v.version_no DESC")->fetchAll(PDO::FETCH_ASSOC);
?>

<?php if ($tab === 'overview'):
    $stats = dtSurveyAggregate($pdo, []);
    $pendingT = (int)$pdo->query("SELECT COUNT(*) FROM survey_testimonials WHERE status IN ('candidate','draft','pending_approval')")->fetchColumn();
    $approvedT = (int)$pdo->query("SELECT COUNT(*) FROM survey_testimonials WHERE status = 'approved'")->fetchColumn();
    $followups = (int)$pdo->query("SELECT COUNT(*) FROM survey_responses WHERE followup_status = 'required'")->fetchColumn();
    $activeSurveys = (int)$pdo->query("SELECT COUNT(*) FROM surveys WHERE status = 'active'")->fetchColumn();
    $activeCamps = (int)$pdo->query("SELECT COUNT(*) FROM survey_campaigns WHERE status = 'active'")->fetchColumn();
    $invites = (int)$pdo->query("SELECT COUNT(*) FROM survey_invitations WHERE is_test = 0 AND status IN ('sent','opened','completed')")->fetchColumn();
    $completed = (int)$pdo->query("SELECT COUNT(*) FROM survey_responses")->fetchColumn();
    ?>
    <div class="fb-card"><h3 style="margin:0 0 8px;font-size:0.95rem">Feedback activity</h3>
    <div class="fb-grid">
        <div class="fb-kpi"><div class="n"><?= $activeSurveys ?></div><div class="l">Active surveys</div></div>
        <div class="fb-kpi"><div class="n"><?= $activeCamps ?></div><div class="l">Active campaigns</div></div>
        <div class="fb-kpi"><div class="n"><?= $invites ?></div><div class="l">Invitations sent</div></div>
        <div class="fb-kpi"><div class="n"><?= $completed ?></div><div class="l">Completed responses</div></div>
        <div class="fb-kpi"><div class="n"><?= $invites ? round(100 * $completed / max(1, $invites)) . '%' : '—' ?></div><div class="l">Response rate (<?= $completed ?>/<?= $invites ?>)</div></div>
        <div class="fb-kpi"><div class="n"><?= $followups ?></div><div class="l">Requiring follow-up</div></div>
        <div class="fb-kpi"><div class="n"><?= $pendingT ?></div><div class="l">Testimonials in pipeline</div></div>
        <div class="fb-kpi"><div class="n"><?= $approvedT ?></div><div class="l">Approved testimonials</div></div>
    </div></div>
    <div class="fb-card"><h3 style="margin:0 0 8px;font-size:0.95rem">Ratings (all campaigns)</h3>
    <?php if ($stats['responses'] === 0): ?>
        <p>Not enough response data to show averages yet.</p>
    <?php else: ?>
    <table class="fb"><tr><th>Question</th><th>Average</th><th>Answers</th><th>N/A excluded</th></tr>
    <?php foreach ($stats['per_question'] as $k => $q): ?>
        <tr><td><?= h($k) ?></td><td><?= $q['avg_num'] !== null ? number_format((float)$q['avg_num'], 2) : '—' ?></td>
        <td><?= (int)$q['answers'] - (int)$q['na_count'] ?></td><td><?= (int)$q['na_count'] ?></td></tr>
    <?php endforeach; ?>
    </table>
    <?php endif; ?></div>
    <?php
    $tr = dtSurveyTrends($pdo);
    $maxN = 1;
    foreach ($tr['satisfaction_series'] as $row) $maxN = max($maxN, (int)$row['responses']);
    ?>
    <div class="fb-card"><h3 style="margin:0 0 8px;font-size:0.95rem">Satisfaction trend</h3>
    <?php if (!$tr['satisfaction_series']): ?><p>No responses yet.</p><?php else: ?>
    <div style="display:flex;align-items:flex-end;gap:8px;min-height:90px;padding-top:8px">
    <?php foreach ($tr['satisfaction_series'] as $row): $hpx = 20 + (int)round(60 * $row['responses'] / $maxN); ?>
        <div style="text-align:center;flex:0 0 70px" title="<?= h($row['m']) ?>: avg <?= h($row['avg_rating']) ?> (n=<?= (int)$row['rated'] ?>)">
            <div style="font-size:11px;color:#0d7a8c;font-weight:600"><?= $row['avg_rating'] !== null ? h($row['avg_rating']) : '—' ?></div>
            <div style="background:#0d7a8c;border-radius:4px 4px 0 0;height:<?= $hpx ?>px"></div>
            <div style="font-size:10px;color:#6b7280"><?= h($row['m']) ?><br>n=<?= (int)$row['responses'] ?></div>
        </div>
    <?php endforeach; ?>
    </div>
    <p style="font-size:12px;color:#6b7280">Monthly average rating with response counts (n). Averages exclude N/A answers.</p>
    <?php endif; ?></div>

    <div class="fb-card"><h3 style="margin:0 0 8px;font-size:0.95rem">Campaign performance</h3>
    <table class="fb"><tr><th>Campaign</th><th>Status</th><th>Sent</th><th>Completed</th><th>Response rate</th><th>Practices</th></tr>
    <?php foreach ($tr['per_campaign'] as $c): $rate = (int)$c['sent'] ? round(100 * $c['completed'] / $c['sent']) : 0; ?>
        <tr><td><?= h($c['name']) ?></td><td><span class="badge <?= h($c['status']) ?>"><?= h($c['status']) ?></span></td>
        <td><?= (int)$c['sent'] ?></td><td><?= (int)$c['completed'] ?></td>
        <td><?= $c['sent'] ? $rate . '% (' . (int)$c['completed'] . '/' . (int)$c['sent'] . ')' : '—' ?></td>
        <td><?= (int)$c['practices'] ?></td></tr>
    <?php endforeach; ?>
    </table></div>

    <div class="fb-card"><h3 style="margin:0 0 8px;font-size:0.95rem">Response segments</h3>
    <div style="display:grid;grid-template-columns:1fr 1fr;gap:16px">
    <div><h4 style="margin:0 0 6px">Owner vs staff</h4>
        <table class="fb"><tr><th>Segment</th><th>Responses</th></tr>
        <?php foreach ($tr['by_role'] as $r): ?><tr><td><?= h($r['seg']) ?></td><td><?= (int)$r['n'] ?></td></tr><?php endforeach; ?>
        </table></div>
    <div><h4 style="margin:0 0 6px">Trial vs paid (at submission)</h4>
        <table class="fb"><tr><th>Segment</th><th>Responses</th></tr>
        <?php foreach ($tr['by_subscription'] as $r): ?><tr><td><?= h($r['seg']) ?></td><td><?= (int)$r['n'] ?></td></tr><?php endforeach; ?>
        </table></div>
    </div>
    <p style="font-size:12px;color:#6b7280">Unique participating practices: <strong><?= (int)$tr['practice_participation'] ?></strong>. Segments reflect the adoption snapshot captured at submission time, not current subscription state.</p>
    </div>

    <?php
    $qd = [];
    foreach ($tr['question_dist'] as $row) $qd[$row['question_key']][] = $row;
    if ($qd): ?>
    <div class="fb-card"><h3 style="margin:0 0 8px;font-size:0.95rem">Structured answer distribution</h3>
    <p style="font-size:12px;color:#6b7280">Frequency of fixed-option answers (e.g. reported concerns). Free-text answers are never interpreted here.</p>
    <?php foreach ($qd as $qk => $rows): ?>
        <h4 style="margin:12px 0 4px"><?= h($qk) ?></h4>
        <table class="fb"><tr><th>Answer</th><th>Responses</th></tr>
        <?php foreach ($rows as $r): ?><tr><td><?= h($r['val']) ?></td><td><?= (int)$r['n'] ?></td></tr><?php endforeach; ?>
        </table>
    <?php endforeach; ?></div>
    <?php endif; ?>

    <div class="fb-card"><h3 style="margin:0 0 8px;font-size:0.95rem">Follow-up status</h3>
    <table class="fb"><tr><th>Status</th><th>Responses</th><th>Overdue</th></tr>
    <?php foreach ($tr['followups'] as $r): ?>
        <tr><td><?= h($r['st']) ?></td><td><?= (int)$r['n'] ?></td><td><?= (int)$r['overdue'] ?: '—' ?></td></tr>
    <?php endforeach; ?>
    </table></div>
<?php endif; ?>

<?php if ($tab === 'surveys'): ?>
    <div class="fb-card"><h3 style="margin:0 0 8px;font-size:0.95rem">Surveys</h3>
    <table class="fb"><tr><th>Title</th><th>Status</th><th>Version</th><th>Actions</th></tr>
    <?php foreach ($surveys as $s): ?>
    <tr><td><strong><?= h($s['title']) ?></strong><br><span style="color:#6b7280;font-size:12px"><?= h($s['description']) ?></span></td>
        <td><span class="badge <?= h($s['status']) ?>"><?= h($s['status']) ?></span></td>
        <td>v<?= (int)$s['version_no'] ?></td>
        <td>
            <button class="small" onclick="editSurvey(<?= (int)$s['id'] ?>)">Edit</button>
            <button class="small gray" onclick="dupSurvey(<?= (int)$s['id'] ?>)">Duplicate</button>
            <a class="btn-small" style="background:#6b7280" href="survey.php?preview=1&sid=<?= (int)$s['id'] ?>" target="_blank">Preview</a>
            <?php if ($s['status'] === 'draft'): ?><button class="small" onclick="surveyStatus(<?= (int)$s['id'] ?>,'active')">Activate</button><?php endif; ?>
            <?php if ($s['status'] === 'active'): ?><button class="small gray" onclick="surveyStatus(<?= (int)$s['id'] ?>,'closed')">Close</button><?php endif; ?>
            <button class="small gray" onclick="surveyStatus(<?= (int)$s['id'] ?>,'archived')">Archive</button>
        </td></tr>
    <?php endforeach; ?>
    </table></div>

    <div class="fb-card"><h3 style="margin:0 0 8px;font-size:0.95rem">Create / edit survey</h3>
    <div class="fb-form">
        <input type="hidden" id="sv_id">
        <label>Title</label><input type="text" id="sv_title" style="width:100%">
        <label>Description (admin only)</label><input type="text" id="sv_desc" style="width:100%">
        <label>Introductory text (shown to respondents)</label><textarea id="sv_intro" style="width:100%" rows="3"></textarea>
        <label>Questions</label>
        <div id="qlist"></div>
        <button class="small gray" type="button" onclick="addQ()">+ Add question</button>
        <div style="margin-top:14px">
            <button class="small" type="button" onclick="saveSurvey()">Save survey</button>
            <button class="small" type="button" onclick="saveDefinition()">Save questions (versions if responses exist)</button>
        </div>
    </div></div>
<?php endif; ?>

<?php if ($tab === 'campaigns'): ?>
    <div class="fb-card"><h3 style="margin:0 0 8px;font-size:0.95rem">Campaigns</h3>
    <table class="fb"><tr><th>Name</th><th>Survey</th><th>Status</th><th>Invites</th><th>Done</th><th>Actions</th></tr>
    <?php foreach ($campaigns as $c): ?>
    <tr><td><?= h($c['name']) ?></td><td><?= h($c['survey_title']) ?></td>
        <td><span class="badge <?= h($c['status']) ?>"><?= h($c['status']) ?></span></td>
        <td><?= (int)$c['invitations'] ?? 0 ?></td><td><?= (int)($c['completed'] ?? 0) ?></td>
        <td>
            <button class="small" onclick="editCampaign(<?= (int)$c['id'] ?>)">Edit</button>
            <button class="small gray" onclick="audiencePreview(<?= (int)$c['id'] ?>)">Audience</button>
            <button class="small gray" onclick="campaignReport(<?= (int)$c['id'] ?>)">Report</button>
            <button class="small gray" onclick="testInvite(<?= (int)$c['id'] ?>)">Test invite</button>
            <?php if ($c['status'] === 'draft' || $c['status'] === 'paused'): ?><button class="small" onclick="campStatus(<?= (int)$c['id'] ?>,'active')">Activate</button><?php endif; ?>
            <?php if ($c['status'] === 'active'): ?><button class="small gray" onclick="campStatus(<?= (int)$c['id'] ?>,'paused')">Pause</button>
            <button class="small gray" onclick="campStatus(<?= (int)$c['id'] ?>,'completed')">Complete</button><?php endif; ?>
            <?php if (in_array($c['status'], ['draft','active','paused'], true)): ?><button class="small red" onclick="campStatus(<?= (int)$c['id'] ?>,'cancelled')">Cancel</button><?php endif; ?>
        </td></tr>
    <?php endforeach; ?>
    </table></div>

    <div class="fb-card"><h3 style="margin:0 0 8px;font-size:0.95rem">Create / edit campaign</h3>
    <div class="fb-form">
        <input type="hidden" id="c_id">
        <label>Name</label><input type="text" id="c_name" style="width:100%">
        <label>Survey version</label>
        <select id="c_version"><?php foreach ($versions as $v): ?>
            <option value="<?= (int)$v['id'] ?>"><?= h($v['title']) ?> — v<?= (int)$v['version_no'] ?></option>
        <?php endforeach; ?></select>
        <label>Delivery channels</label>
        <label style="display:inline"><input type="checkbox" id="c_ch_email" checked> Email</label>
        <label style="display:inline"><input type="checkbox" id="c_ch_inapp" checked> In-app notification</label>
        <label style="display:inline"><input type="checkbox" id="c_ch_dash"> Dashboard banner</label>
        <label>Schedule mode</label>
        <select id="c_mode">
            <option value="manual">Manual (admin-triggered)</option>
            <option value="immediate">Send immediately on activation</option>
            <option value="fixed_date">Fixed date</option>
            <option value="trial_relative">Days before trial expiration</option>
            <option value="after_registration">Days after practice registration</option>
            <option value="after_subscription">Days after subscription start</option>
        </select>
        <div style="display:flex;gap:12px;flex-wrap:wrap;margin-top:8px">
            <span><label>Fixed date</label><input type="date" id="c_send_at"></span>
            <span><label>Days before trial end</label><input type="number" id="c_inv_before" value="20" style="width:70px"></span>
            <span><label>Reminder before end</label><input type="number" id="c_rem_before" value="8" style="width:70px"></span>
            <span><label>After-registration days</label><input type="number" id="c_reg_days" value="0" style="width:70px"></span>
            <span><label>After-sub days</label><input type="number" id="c_sub_days" value="0" style="width:70px"></span>
            <span><label>Reminder after days</label><input type="number" id="c_rem_days" value="7" style="width:70px"></span>
            <span><label>Max reminders</label><input type="number" id="c_max_rem" value="1" style="width:60px"></span>
            <span><label>Token TTL days</label><input type="number" id="c_ttl" value="45" style="width:60px"></span>
        </div>
        <label>Targeting (JSON — e.g. {"groups":["fabg"],"roles":["owner","staff"],"trial_status":"trialing"})</label>
        <textarea id="c_audience" style="width:100%" rows="3">{"active_only":true,"roles":["owner","staff"]}</textarea>
        <label style="display:inline"><input type="checkbox" id="c_fatigue" checked> Fatigue guard — skip users with another outstanding survey invite</label>
        <div style="margin-top:14px">
            <button class="small" type="button" onclick="saveCampaign()">Save campaign</button>
        </div>
    </div></div>
    <div class="fb-card" id="audience-panel" style="display:none"><h3 style="margin:0 0 8px;font-size:0.95rem">Audience preview</h3><div id="audience-out"></div></div>
<?php endif; ?>

<?php if ($tab === 'responses'):
    $fCampaign = (int)($_GET['campaign'] ?? 0);
    $w = '1=1'; $params = [];
    if ($fCampaign) { $w .= ' AND r.campaign_id = ?'; $params[] = $fCampaign; }
    if (($_GET['group'] ?? '') === 'fabg') $w .= ' AND p.fabg_pilot = 1';
    if (($_GET['followup'] ?? '') !== '') { $w .= ' AND r.followup_status = ?'; $params[] = $_GET['followup']; }
    $q = $pdo->prepare("SELECT r.*, p.practice_name, u.email, c.name AS campaign_name, con.choice
        FROM survey_responses r JOIN practices p ON p.id = r.practice_id JOIN users u ON u.id = r.user_id
        LEFT JOIN survey_campaigns c ON c.id = r.campaign_id
        LEFT JOIN survey_consents con ON con.response_id = r.id
        WHERE $w ORDER BY r.submitted_at DESC LIMIT 100");
    $q->execute($params);
    $responses = $q->fetchAll(PDO::FETCH_ASSOC);
    ?>
    <div class="fb-card">
    <form method="get" style="display:flex;gap:10px;align-items:end;flex-wrap:wrap">
        <input type="hidden" name="tab" value="responses">
        <span><label style="font-size:12px">Campaign</label><select name="campaign">
            <option value="">All</option>
            <?php foreach ($campaigns as $c): ?><option value="<?= (int)$c['id'] ?>" <?= $fCampaign === (int)$c['id'] ? 'selected' : '' ?>><?= h($c['name']) ?></option><?php endforeach; ?>
        </select></span>
        <span><label style="font-size:12px">Group</label><select name="group"><option value="">All</option><option value="fabg" <?= ($_GET['group'] ?? '') === 'fabg' ? 'selected' : '' ?>>FABG</option></select></span>
        <span><label style="font-size:12px">Follow-up</label><select name="followup"><option value="">All</option>
            <?php foreach (['required','in_progress','resolved','no_action','new'] as $fs): ?><option <?= ($_GET['followup'] ?? '') === $fs ? 'selected' : '' ?>><?= $fs ?></option><?php endforeach; ?>
        </select></span>
        <button class="small">Filter</button>
        <button class="small gray" type="button" onclick="exportCsv(<?= $fCampaign ?>)">Export CSV</button>
    </form></div>
    <div class="fb-card"><table class="fb">
    <tr><th>Respondent</th><th>Practice</th><th>Role</th><th>Campaign</th><th>Submitted</th><th>Consent</th><th>Follow-up</th><th></th></tr>
    <?php foreach ($responses as $r): ?>
    <tr>
        <td><?= h($r['email']) ?><?= $r['has_flagged_content'] ? ' <span class="badge flagged">PHI?</span>' : '' ?></td>
        <td><?= h($r['practice_name']) ?></td>
        <td><?= h($r['respondent_role']) ?></td>
        <td><?= h($r['campaign_name']) ?></td>
        <td><?= h($r['submitted_at']) ?></td>
        <td><?= h($r['choice'] ?? 'private') ?></td>
        <td><span class="badge"><?= h($r['followup_status']) ?></span>
            <?php if ($r['flag_reasons_json']): ?><br><span style="font-size:11px;color:#b42318"><?= h(implode(', ', json_decode($r['flag_reasons_json'], true) ?: [])) ?></span><?php endif; ?></td>
        <td><button class="small" onclick="viewResponse(<?= (int)$r['id'] ?>)">View</button></td>
    </tr>
    <?php endforeach; ?>
    </table></div>
    <div class="fb-card" id="resp-detail" style="display:none"></div>
<?php endif; ?>

<?php if ($tab === 'testimonials'):
    $ts = $pdo->query("SELECT t.*, p.practice_name, u.email, con.choice AS consent_choice, con.status AS consent_status
        FROM survey_testimonials t JOIN practices p ON p.id = t.practice_id JOIN users u ON u.id = t.user_id
        JOIN survey_consents con ON con.id = t.consent_id ORDER BY t.updated_at DESC")->fetchAll(PDO::FETCH_ASSOC);
    $cands = $pdo->query("SELECT r.id, p.practice_name, u.email, con.choice
        FROM survey_responses r JOIN survey_consents con ON con.response_id = r.id
        JOIN practices p ON p.id = r.practice_id JOIN users u ON u.id = r.user_id
        WHERE con.choice != 'private' AND con.status = 'active' AND r.has_flagged_content = 0
          AND NOT EXISTS (SELECT 1 FROM survey_testimonials t WHERE t.response_id = r.id)
        ORDER BY r.submitted_at DESC LIMIT 50")->fetchAll(PDO::FETCH_ASSOC);
    $statusFlow = ['candidate','draft','pending_approval','approved','published','rejected','withdrawn'];
    ?>
    <div class="fb-card"><h3 style="margin:0 0 8px;font-size:0.95rem">Testimonial candidates</h3>
    <p style="font-size:12px;color:#6b7280;margin-top:0">Responses with active non-private marketing consent and no flagged content.</p>
    <?php if (!$cands): ?><p>No eligible responses.</p><?php endif; ?>
    <table class="fb"><?php foreach ($cands as $c): ?>
    <tr><td><?= h($c['practice_name']) ?></td><td><?= h($c['email']) ?></td><td><?= h($c['choice']) ?></td>
        <td><button class="small" onclick="mkTestimonial(<?= (int)$c['id'] ?>)">Create testimonial</button></td></tr>
    <?php endforeach; ?></table></div>
    <div class="fb-card"><h3 style="margin:0 0 8px;font-size:0.95rem">Testimonials</h3>
    <p style="font-size:12px;color:#6b7280;margin-top:0">Editing wording or attribution after customer approval revokes the approval and returns the testimonial to draft. Publishing requires the exact customer-approved wording and active consent.</p>
    <table class="fb"><tr><th>Practice</th><th>Status</th><th>Wording (original → proposed → approved)</th><th>Actions</th></tr>
    <?php foreach ($ts as $t): $allowed = dtSurveyAttributionAllowed((string)$t['consent_choice']); ?>
    <tr><td><?= h($t['practice_name']) ?><br><span style="font-size:11px;color:#6b7280"><?= h($t['email']) ?> · <?= h($t['language'] ?: '—') ?>/<?= h($t['country_code'] ?: '—') ?></span></td>
        <td><span class="badge <?= h($t['status']) ?>"><?= h($t['status']) ?></span>
            <?= $t['consent_status'] === 'withdrawn' ? ' <span class="badge withdrawn">consent withdrawn</span>' : '' ?>
            <?= $t['unpublished_at'] ? '<br><span style="font-size:10px;color:#6b7280">unpublished ' . h(substr((string)$t['unpublished_at'], 0, 10)) . '</span>' : '' ?>
            <?= $t['published_at'] && $t['status'] === 'published' ? '<br><span style="font-size:10px;color:#065f46">live since ' . h(substr((string)$t['published_at'], 0, 10)) . '</span>' : '' ?></td>
        <td style="max-width:400px">
            <details><summary>Original response</summary><div style="font-size:12px;background:#f8fafc;padding:8px;border-radius:6px;white-space:pre-wrap"><?= h($t['original_text']) ?></div></details>
            <details><summary>Proposed wording (attribution: <?= h($t['attribution_pref']) ?>)</summary>
            <textarea id="tt_<?= (int)$t['id'] ?>" style="width:100%" rows="4"><?= h($t['proposed_text']) ?></textarea>
            <select id="attr_<?= (int)$t['id'] ?>">
                <?php foreach ($allowed as $a): ?><option value="<?= $a ?>" <?= $t['attribution_pref'] === $a ? 'selected' : '' ?>><?= $a ?></option><?php endforeach; ?>
            </select>
            <button class="small" onclick="updTestimonial(<?= (int)$t['id'] ?>)">Save</button>
            </details>
            <?php if ($t['approved_text']): ?><details><summary style="color:#065f46">Customer-approved wording</summary><div style="font-size:12px;background:#e8f7ee;padding:8px;border-radius:6px;white-space:pre-wrap"><?= h($t['approved_text']) ?><br><em>attribution: <?= h($t['approved_attribution']) ?> (customer chose: <?= h($t['customer_attribution'] ?: '—') ?>)</em></div></details><?php endif; ?>
        </td>
        <td>
            <?php if (in_array($t['status'], ['candidate','draft','rejected'], true)): ?>
            <button class="small" onclick="sendApproval(<?= (int)$t['id'] ?>)">Send for customer approval</button>
            <?php endif; ?>
            <?php if ($t['status'] === 'pending_approval'): ?><span style="font-size:11px;color:#92400e">awaiting customer</span><?php endif; ?>
            <?php if ($t['status'] === 'approved' && $t['consent_status'] === 'active'): ?>
            <button class="small" onclick="tStatus(<?= (int)$t['id'] ?>,'published')">Publish</button>
            <?php endif; ?>
            <?php if ($t['status'] === 'published'): ?>
            <button class="small gray" onclick="unpublishT(<?= (int)$t['id'] ?>)">Unpublish</button>
            <?php endif; ?>
            <?php if (!in_array($t['status'], ['rejected','withdrawn'], true)): ?>
            <button class="small red" onclick="tStatus(<?= (int)$t['id'] ?>,'rejected')">Reject</button>
            <?php endif; ?>
        </td></tr>
    <?php endforeach; ?></table></div>
<?php endif; ?>

<?php if ($tab === 'marketing'):
    $mstats = $pdo->query("SELECT s.*, c.name AS campaign_name, sv.title AS survey_title, v.version_no
        FROM survey_marketing_stats s
        LEFT JOIN survey_campaigns c ON c.id = s.campaign_id
        LEFT JOIN survey_versions v ON v.id = s.survey_version_id
        LEFT JOIN surveys sv ON sv.id = s.survey_id
        ORDER BY s.computed_at DESC LIMIT 100")->fetchAll(PDO::FETCH_ASSOC);
    ?>
    <div class="fb-card"><h3 style="margin:0 0 8px;font-size:0.95rem">Record a marketing statistic</h3>
    <p style="font-size:12px;color:#6b7280;margin-top:0">Computed statistics preserve full provenance and require explicit approval before any marketing use. Test responses and flagged content are excluded. Nothing is published automatically.</p>
    <div class="fb-form" style="display:flex;gap:8px;align-items:end;flex-wrap:wrap">
        <span><label>Campaign</label><select id="ms_campaign"><?php foreach ($campaigns as $c): ?><option value="<?= (int)$c['id'] ?>"><?= h($c['name']) ?></option><?php endforeach; ?></select></span>
        <span><label>Metric key (question key)</label><input type="text" id="ms_key" placeholder="overall_satisfaction"></span>
        <span><label>Proposed claim</label><input type="text" id="ms_claim" style="width:300px" placeholder="e.g. Practices rate DentaTrak 4.6/5 on average"></span>
        <button class="small" onclick="recordStat()">Compute & record</button>
    </div></div>
    <div class="fb-card"><h3 style="margin:0 0 8px;font-size:0.95rem">Recorded statistics</h3>
    <?php if (!$mstats): ?><p>No statistics recorded yet.</p><?php endif; ?>
    <table class="fb"><tr><th>Claim / metric</th><th>Provenance</th><th>Sample</th><th>Value</th><th>Status</th><th>Actions</th></tr>
    <?php foreach ($mstats as $s): $small = (int)$s['eligible_count'] < 30; ?>
    <tr><td><strong><?= h($s['claim_text'] ?: $s['metric_key']) ?></strong><br>
            <span style="font-size:11px;color:#6b7280"><?= h($s['methodology']) ?><?= $s['population_notes'] ? '<br>' . h($s['population_notes']) : '' ?></span></td>
        <td style="font-size:12px"><?= h($s['survey_title']) ?> v<?= (int)$s['version_no'] ?><br><?= h($s['campaign_name']) ?><br>
            period: <?= h($s['period_start'] ?: '—') ?> → <?= h($s['period_end'] ?: '—') ?><br>
            computed <?= h(substr((string)$s['computed_at'], 0, 10)) ?></td>
        <td style="font-size:12px"><?= (int)$s['respondent_count'] ?> respondents<br><?= (int)$s['practice_count'] ?> practices<br>
            <?= (int)$s['eligible_count'] ?> eligible answers
            <?= $small ? '<br><span class="badge flagged">small sample</span>' : '' ?></td>
        <td><strong><?= h($s['metric_value'] ?? '—') ?></strong></td>
        <td><span class="badge <?= h($s['status']) ?>"><?= h($s['status']) ?></span>
            <?= $s['reviewed_at'] ? '<br><span style="font-size:10px;color:#6b7280">reviewed ' . h(substr((string)$s['reviewed_at'], 0, 10)) . '</span>' : '' ?></td>
        <td>
            <?php if ($s['status'] === 'recorded'): ?>
            <button class="small" onclick="statStatus(<?= (int)$s['id'] ?>,'approved')">Approve</button>
            <?php endif; ?>
            <?php if (in_array($s['status'], ['recorded','approved'], true)): ?>
            <button class="small red" onclick="statStatus(<?= (int)$s['id'] ?>,'retracted')">Retract</button>
            <?php endif; ?>
        </td></tr>
    <?php endforeach; ?></table></div>
<?php endif; ?>

<?php if ($tab === 'settings'):
    $optouts = $pdo->query("SELECT o.*, u.email AS user_email FROM survey_opt_outs o LEFT JOIN users u ON u.id = o.user_id ORDER BY o.created_at DESC")->fetchAll(PDO::FETCH_ASSOC);
    ?>
    <div class="fb-card"><h3 style="margin:0 0 8px;font-size:0.95rem">Survey opt-outs</h3>
    <div class="fb-form" style="display:flex;gap:8px;align-items:end">
        <span><label>Email</label><input type="email" id="oo_email"></span>
        <span><label>Scope</label><select id="oo_scope"><option value="surveys">surveys</option><option value="all_feedback">all_feedback</option></select></span>
        <button class="small" onclick="addOptout()">Add opt-out</button>
    </div>
    <table class="fb" style="margin-top:12px"><tr><th>Email / user</th><th>Scope</th><th>Date</th><th></th></tr>
    <?php foreach ($optouts as $o): ?>
    <tr><td><?= h($o['email'] ?? $o['user_email'] ?? ('user #' . $o['user_id'])) ?></td><td><?= h($o['scope']) ?></td><td><?= h($o['created_at']) ?></td>
        <td><button class="small red" onclick="delOptout(<?= (int)$o['id'] ?>)">Remove</button></td></tr>
    <?php endforeach; ?></table></div>
    <div class="fb-card"><h3 style="margin:0 0 8px;font-size:0.95rem">Communication previews</h3>
    <p style="font-size:12px;color:#6b7280;margin-top:0">Rendered templates with sample personalization. Previews never send email or create invitations.</p>
    <div class="fb-form" style="display:flex;gap:8px;align-items:end;flex-wrap:wrap">
        <span><label>Type</label><select id="ep_type"><option value="invite">Invitation</option><option value="reminder">Reminder</option><option value="testimonial">Testimonial approval</option></select></span>
        <span><label>Language</label><select id="ep_lang"><?php foreach (['en-US','en-CA','es-ES','es-MX','fr-FR','fr-CA','de-DE','it-IT','pt-BR','ko-KR','ru-RU'] as $L): ?><option><?= $L ?></option><?php endforeach; ?></select></span>
        <span><label>First name</label><input type="text" id="ep_name" value="Jordan"></span>
        <button class="small" onclick="previewEmail()">Preview</button>
    </div>
    <div id="ep_out" style="display:none;margin-top:14px">
        <p style="margin:0 0 8px"><strong id="ep_subject"></strong></p>
        <iframe id="ep_frame" style="width:100%;height:380px;border:1px solid #e5e7eb;border-radius:8px;background:#fff"></iframe>
    </div></div>
    <div class="fb-card"><h3 style="margin:0 0 8px;font-size:0.95rem">Environment</h3>
    <p>Email capture (local): <strong><?= !empty($appConfig['test_record_emails']) ? 'ON — emails recorded to testResults/last-email.json, nothing sent' : 'off' ?></strong></p>
    <p>Outbound email disabled: <strong><?= !empty($appConfig['email_outbound_disabled']) ? 'yes' : 'no' ?></strong></p>
    <p>Base URL for survey links: <code><?= h($appConfig['app_base_url'] ?? '') ?></code></p>
    <p>Database: <code><?= h($appConfig['db_name'] ?? '') ?></code></p>
    </div>
<?php endif; ?>
</div>

<script>
const CSRF = '<?= h($csrfToken) ?>';
const API = 'api/survey-admin.php';
async function api(action, body = {}) {
    const r = await fetch(API + '?action=' + action, {
        method: 'POST', headers: {'Content-Type': 'application/json', 'X-CSRF-Token': CSRF},
        body: JSON.stringify(body)
    });
    const t = await r.text();
    let j; try { j = JSON.parse(t); } catch(e) { return {ok:false, error:'bad response'}; }
    if (!j.ok && j.error) flash('err', j.error);
    return j;
}
function flash(kind, msg) { const f = document.getElementById('flash'); f.className = 'flash ' + kind; f.textContent = msg; }
async function reload(msg) { if (msg) flash('ok', msg); setTimeout(() => location.reload(), 400); }

// ---------- Survey editor ----------
let QUESTIONS = [];
function qTypeOpts(t) {
    return ['rating5','single','multi','text','yesno'].map(x => `<option ${x===t?'selected':''}>${x}</option>`).join('');
}
function renderQs() {
    document.getElementById('qlist').innerHTML = QUESTIONS.map((q, i) => `
    <div class="q-item"><div class="row">
        <input type="text" placeholder="Question text" style="flex:2" value="${(q.label||'').replace(/"/g,'&quot;')}" onchange="QUESTIONS[${i}].label=this.value">
        <select onchange="QUESTIONS[${i}].type=this.value">${qTypeOpts(q.type)}</select>
        <label style="display:inline"><input type="checkbox" ${q.required?'checked':''} onchange="QUESTIONS[${i}].required=this.checked"> required</label>
        <label style="display:inline"><input type="checkbox" ${q.na_allowed?'checked':''} onchange="QUESTIONS[${i}].na_allowed=this.checked"> allow N/A</label>
        <button class="small gray" type="button" onclick="moveQ(${i},-1)">↑</button>
        <button class="small gray" type="button" onclick="moveQ(${i},1)">↓</button>
        <button class="small red" type="button" onclick="QUESTIONS.splice(${i},1);renderQs()">✕</button>
    </div><div class="row">
        <input type="text" placeholder="key" value="${q.key||''}" onchange="QUESTIONS[${i}].key=this.value" style="width:140px">
        <input type="text" placeholder="options (comma-sep) for single/multi" value="${(q.options||[]).join(', ')}" onchange="QUESTIONS[${i}].options=this.value.split(',').map(s=>s.trim()).filter(Boolean)" style="flex:1">
    </div></div>`).join('');
}
function moveQ(i, dir) { const j = i + dir; if (j < 0 || j >= QUESTIONS.length) return; [QUESTIONS[i], QUESTIONS[j]] = [QUESTIONS[j], QUESTIONS[i]]; renderQs(); }
function addQ() { QUESTIONS.push({key: 'q' + (QUESTIONS.length + 1), type: 'text', label: '', required: false}); renderQs(); }
async function editSurvey(id) {
    const j = await api('get_survey', {id});
    if (!j.ok) return;
    document.getElementById('sv_id').value = id;
    document.getElementById('sv_title').value = j.survey.title;
    document.getElementById('sv_desc').value = j.survey.description || '';
    document.getElementById('sv_intro').value = j.survey.intro_text || '';
    const ver = j.versions.find(v => v.id == j.survey.current_version_id) || j.versions[0];
    const def = ver ? JSON.parse(ver.definition_json) : {questions: []};
    QUESTIONS = def.questions || [];
    renderQs();
    window.scrollTo(0, document.body.scrollHeight);
}
async function saveSurvey() {
    const j = await api('save_survey', {id: +document.getElementById('sv_id').value || 0,
        title: sv_title.value, description: sv_desc.value, intro_text: sv_intro.value,
        definition: {questions: QUESTIONS, consent: {enabled: true, wording_version: 'v1',
            heading: 'Permission to share your feedback',
            body: 'With your permission, we may feature your feedback on the DentaTrak website or in other marketing materials.',
            note: 'Your selection will not affect your subscription, trial, benefits or access to DentaTrak.',
            options: {name_practice: 'Yes, with my name and practice name.', practice_only: 'Yes, with my practice name only.', anonymous: 'Yes, anonymously.', private: 'No, please keep my feedback private.'},
            default: 'private'}}});
    if (j.ok) reload('Saved');
}
async function saveDefinition() {
    const id = +document.getElementById('sv_id').value;
    if (!id) { flash('err', 'Save the survey first'); return; }
    const j = await api('save_definition', {id, definition: {questions: QUESTIONS, consent: {enabled: true, wording_version: 'v1', default: 'private'}}});
    if (j.ok) reload(j.versioned ? 'Saved as new version v' + j.version : 'Saved');
}
async function dupSurvey(id) { const j = await api('duplicate_survey', {id}); if (j.ok) reload('Duplicated'); }
async function surveyStatus(id, status) { const j = await api('set_survey_status', {id, status}); if (j.ok) reload('Status updated'); }

// ---------- Campaigns ----------
function editCampaign(id) {
    const rows = <?= json_encode(array_map(fn($c) => ['id' => (int)$c['id'], 'name' => $c['name'], 'vid' => (int)$c['survey_version_id'], 'audience' => $c['audience_json'], 'channels' => $c['channels_json'], 'schedule' => $c['schedule_json'], 'fatigue' => (int)$c['fatigue_guard']], $campaigns)) ?>;
    const c = rows.find(r => r.id === id); if (!c) return;
    c_id.value = c.id; c_name.value = c.name; c_version.value = c.vid;
    const ch = JSON.parse(c.channels || '{}');
    c_ch_email.checked = !!ch.email; c_ch_inapp.checked = !!ch.inapp; c_ch_dash.checked = !!ch.dashboard;
    const s = JSON.parse(c.schedule || '{}');
    c_mode.value = s.mode || 'manual'; c_send_at.value = (s.send_at || '').slice(0, 10);
    c_inv_before.value = s.invite_before_expiry_days ?? 20; c_rem_before.value = s.reminder_before_expiry_days ?? 8;
    c_reg_days.value = s.days_after_registration ?? 0; c_sub_days.value = s.days_after_subscription ?? 0;
    c_rem_days.value = s.reminder_after_days ?? 7; c_max_rem.value = s.max_reminders ?? 1; c_ttl.value = s.token_ttl_days ?? 45;
    c_audience.value = c.audience || '{}'; c_fatigue.checked = !!c.fatigue;
    window.scrollTo(0, document.body.scrollHeight);
}
async function saveCampaign() {
    let audience; try { audience = JSON.parse(c_audience.value); } catch(e) { flash('err', 'Audience JSON invalid'); return; }
    const j = await api('save_campaign', {id: +c_id.value || 0, name: c_name.value,
        survey_version_id: +c_version.value, audience,
        channels: {email: c_ch_email.checked, inapp: c_ch_inapp.checked, dashboard: c_ch_dash.checked},
        schedule: {mode: c_mode.value, send_at: c_send_at.value || null,
            invite_before_expiry_days: +c_inv_before.value, reminder_before_expiry_days: +c_rem_before.value,
            days_after_registration: +c_reg_days.value, days_after_subscription: +c_sub_days.value,
            reminder_after_days: +c_rem_days.value, max_reminders: +c_max_rem.value, token_ttl_days: +c_ttl.value},
        fatigue_guard: c_fatigue.checked, incentive: {enabled: false}});
    if (j.ok) reload('Campaign saved');
}
async function campStatus(id, status) {
    if (status === 'active' && !confirm('Activate this campaign? Customer invitations may be delivered on the next worker pass.')) return;
    let j = await api('set_campaign_status', {id, status});
    if (!j.ok && j.error === 'broad_audience_confirm_required') {
        if (confirm(`Broad audience: ${j.recipients} recipients (${j.exclusions} excluded). Activate anyway?`)) {
            j = await api('set_campaign_status', {id, status, broad_confirm: true});
        }
    }
    if (j.ok) reload('Campaign ' + status);
}
async function audiencePreview(id) {
    const j = await api('audience_preview', {id});
    if (!j.ok) return;
    document.getElementById('audience-panel').style.display = 'block';
    document.getElementById('audience-out').innerHTML =
        `<p><strong>${j.count}</strong> eligible recipients, <strong>${j.exclusions.length}</strong> exclusions.</p>
        <table class="fb"><tr><th>Practice</th><th>Email</th><th>Role</th><th>Trial ends</th></tr>` +
        j.recipients.map(r => `<tr><td>${r.practice_name}</td><td>${r.email}</td><td>${r.respondent_role}</td><td>${r.trial_ends_at || '—'}</td></tr>`).join('') +
        `</table><details><summary>Exclusions</summary><table class="fb">` +
        j.exclusions.map(e => `<tr><td>${e.practice_name || ''}</td><td>${e.email || ''}</td><td>${e.reason}</td></tr>`).join('') +
        `</table></details>`;
}
async function campaignReport(id) {
    const j = await api('campaign_report', {campaign_id: id});
    if (!j.ok) return;
    const r = j.report, f = r.funnel || {};
    document.getElementById('audience-panel').style.display = 'block';
    let html = `<h4>Campaign report</h4><div class="fb-grid">` +
        `<div class="fb-kpi"><div class="n">${f.materialized||0}</div><div class="l">Invitations</div></div>` +
        `<div class="fb-kpi"><div class="n">${f.sent||0}</div><div class="l">Sent</div></div>` +
        `<div class="fb-kpi"><div class="n">${f.completed||0}</div><div class="l">Completed</div></div>` +
        `<div class="fb-kpi"><div class="n">${f.sent ? Math.round(100*f.completed/f.sent)+'%' : '—'}</div><div class="l">Rate (${f.completed||0}/${f.sent||0})</div></div>` +
        `<div class="fb-kpi"><div class="n">${f.practices||0}</div><div class="l">Practices</div></div></div>`;
    if (r.distributions && r.distributions.length) {
        html += '<details open><summary>Score distributions</summary><table class="fb"><tr><th>Question</th><th>Value</th><th>n</th></tr>' +
            r.distributions.map(d => `<tr><td>${d.question_key}</td><td>${d.v}</td><td>${d.n}</td></tr>`).join('') + '</table></details>';
    }
    if (r.by_role && r.by_role.length) {
        html += '<details open><summary>Owner vs staff</summary><table class="fb"><tr><th>Role</th><th>n</th><th>Avg ease</th><th>Avg responsiveness</th></tr>' +
            r.by_role.map(d => `<tr><td>${d.respondent_role}</td><td>${d.n}</td><td>${d.avg_ease?Number(d.avg_ease).toFixed(2):'—'}</td><td>${d.avg_resp?Number(d.avg_resp).toFixed(2):'—'}</td></tr>`).join('') + '</table></details>';
    }
    if (r.by_subscription && r.by_subscription.length) {
        html += '<details><summary>By subscription segment</summary><table class="fb"><tr><th>Segment</th><th>n</th></tr>' +
            r.by_subscription.map(d => `<tr><td>${d.seg}</td><td>${d.n}</td></tr>`).join('') + '</table></details>';
    }
    if (r.trend && r.trend.length) {
        html += '<details><summary>Response trend</summary><table class="fb"><tr><th>Date</th><th>n</th></tr>' +
            r.trend.map(d => `<tr><td>${d.d}</td><td>${d.n}</td></tr>`).join('') + '</table></details>';
    }
    html += `<p><button class="small" onclick="recordStat(${id})">Record marketing statistic (provenance)</button></p>`;
    document.getElementById('audience-out').innerHTML = html;
}
async function recordStat(cid) {
    const key = prompt('Metric key (e.g. ease_of_use, value):', 'ease_of_use');
    if (!key) return;
    const j = await api('record_marketing_stat', {campaign_id: cid, metric_key: key});
    if (j.ok) flash('ok', 'Statistic recorded with provenance (not published)');
}

async function testInvite(id) {
    const email = prompt('Send a test invitation to which admin email?', '<?= h($userEmail) ?>');
    if (!email) return;
    const j = await api('send_test_invite', {campaign_id: id, email});
    if (j.ok) {
        flash('ok', 'Test invite ' + (j.recorded_locally ? 'recorded locally (testResults/last-email.json)' : 'sent'));
        if (j.url && confirm('Open the test survey link?')) window.open(j.url, '_blank');
    }
}

// ---------- Responses ----------
async function viewResponse(id) {
    const reveal = confirm('View flagged content? Choose OK to reveal flagged text (this is audit-logged).');
    const j = await api('get_response', {id, reveal_flagged: reveal});
    if (!j.ok) return;
    const d = j.response, def = j.definition;
    const qlabel = {}; (def.questions || []).forEach(q => qlabel[q.key] = q.label);
    document.getElementById('resp-detail').style.display = 'block';
    document.getElementById('resp-detail').innerHTML = `<h3 style="margin:0 0 8px;font-size:0.95rem">Response #${d.id} — ${d.practice_name} (${d.email})</h3>` +
        j.answers.map(a => `<div style="margin-bottom:8px"><strong>${qlabel[a.question_key] || a.question_key}</strong><br>` +
            (a.phi_flag ? `<span class="badge flagged">flagged${a.reviewed_at ? ' (reviewed)' : ''}</span> ` : '') +
            (a.na_flag ? '<em>Not applicable</em>' :
             (a.value_text !== null ? escapeHtml(a.value_text) : (a.value_num !== null ? a.value_num : '—'))) +
            ` <button class="small gray" onclick="flagAnswer(${a.id}, ${a.phi_flag ? 0 : 1})">${a.phi_flag ? 'unflag' : 'flag PHI'}</button>` +
            ` <button class="small red" onclick="redactAnswer(${a.id})">redact</button>` +
            (a.phi_flag ? ` <button class="small" onclick="reviewed(${a.id})">mark reviewed</button>` : '') +
            `</div>`).join('') +
        `<p><strong>Follow-up:</strong> <select id="fu_${d.id}">` +
        ['new','required','in_progress','resolved','no_action'].map(s => `<option ${d.followup_status===s?'selected':''}>${s}</option>`).join('') +
        `</select> <select id="fp_${d.id}">` +
        ['low','normal','high','urgent'].map(p => `<option ${d.followup_priority===p?'selected':''}>${p}</option>`).join('') +
        `</select> <input type="date" id="fd_${d.id}" value="${d.followup_due||''}">
        <input type="text" id="fun_${d.id}" placeholder="note" style="width:220px">
         <button class="small" onclick="setFollowup(${d.id})">Update</button>
         <button class="small red" onclick="withdrawConsent(${d.id})">Withdraw marketing consent</button></p>`;
}
function escapeHtml(s) { const d = document.createElement('div'); d.textContent = s == null ? '' : s; return d.innerHTML; }
async function flagAnswer(id, flag) { const j = await api('flag_answer', {answer_id: id, flag}); if (j.ok) reload('Updated'); }
async function redactAnswer(id) {
    const v = prompt('Replacement text (default [redacted]):', '[redacted]');
    if (v === null) return;
    const j = await api('redact_answer', {answer_id: id, value: v}); if (j.ok) reload('Redacted');
}
async function reviewed(id) { const j = await api('mark_reviewed', {answer_id: id}); if (j.ok) reload('Marked reviewed'); }
async function setFollowup(id) {
    const j = await api('set_followup', {id, status: document.getElementById('fu_' + id).value, notes: document.getElementById('fun_' + id).value});
    await api('set_followup_meta', {id, priority: document.getElementById('fp_' + id).value, due: document.getElementById('fd_' + id).value});
    if (j.ok) reload('Follow-up updated');
}
async function withdrawConsent(rid) {
    if (!confirm('Withdraw marketing consent and unpublish any related testimonial?')) return;
    const j = await api('withdraw_consent', {response_id: rid}); if (j.ok) reload('Consent withdrawn');
}
function exportCsv(campaignId) {
    fetch(API + '?action=export_csv', {method: 'POST', headers: {'Content-Type': 'application/json', 'X-CSRF-Token': CSRF},
        body: JSON.stringify({filters: {campaign_id: campaignId || undefined}})})
        .then(r => r.blob()).then(b => { const a = document.createElement('a'); a.href = URL.createObjectURL(b); a.download = 'survey-responses.csv'; a.click(); });
}

// ---------- Testimonials ----------
async function mkTestimonial(rid) { const j = await api('create_testimonial', {response_id: rid}); if (j.ok) reload('Testimonial created'); }
async function updTestimonial(id) {
    const j = await api('update_testimonial', {id, proposed_text: document.getElementById('tt_' + id).value,
        attribution_pref: document.getElementById('attr_' + id).value});
    if (j.ok) reload('Saved');
}
async function sendApproval(id) {
    const j = await api('send_testimonial_approval', {id});
    if (j.ok) { flash('ok', 'Approval request ' + (j.email_result && j.email_result.provider === 'test_record' ? 'recorded locally' : 'sent')); }
}
async function tStatus(id, status) { const j = await api('set_testimonial_status', {id, status}); if (j.ok) reload('Updated'); }
async function unpublishT(id) { const j = await api('unpublish_testimonial', {id}); if (j.ok) reload('Unpublished — approval and history retained'); }
async function recordStat() {
    const j = await api('record_marketing_stat', {campaign_id: +document.getElementById('ms_campaign').value,
        metric_key: document.getElementById('ms_key').value, claim_text: document.getElementById('ms_claim').value});
    if (j.ok) reload('Statistic recorded (status: recorded — requires approval)');
}
async function statStatus(id, status) { const j = await api('set_stat_status', {id, status}); if (j.ok) reload('Updated'); }
async function previewEmail() {
    const j = await api('preview_email', {type: document.getElementById('ep_type').value,
        lang: document.getElementById('ep_lang').value, first_name: document.getElementById('ep_name').value});
    if (!j.ok) return;
    document.getElementById('ep_out').style.display = 'block';
    document.getElementById('ep_subject').textContent = j.subject;
    document.getElementById('ep_frame').srcdoc = j.html;
}

// ---------- Settings ----------
async function addOptout() { const j = await api('add_optout', {email: oo_email.value, scope: oo_scope.value}); if (j.ok) reload('Added'); }
async function delOptout(id) { const j = await api('remove_optout', {id}); if (j.ok) reload('Removed'); }
</script>
<?php paAdminChromeEnd(); ?>
