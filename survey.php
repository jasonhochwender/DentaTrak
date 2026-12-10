<?php
/**
 * Public customer survey page.
 *
 * Access: secure invitation token (?t=) — no login required.
 * Preview: admin preview mode (?preview=1&sid=) — never records responses.
 * Opt-out: ?optout=<base64 uid|hmac> records a survey opt-out.
 *
 * Token hygiene: Referrer-Policy no-referrer, no external resources,
 * only sha256 token hashes are stored server-side.
 */

require_once __DIR__ . '/api/bootstrap.php';
require_once __DIR__ . '/api/appConfig.php';
require_once __DIR__ . '/api/session.php';
require_once __DIR__ . '/api/rate-limit.php';
require_once __DIR__ . '/api/survey-store.php';
require_once __DIR__ . '/api/dev-tools-access.php';
require_once __DIR__ . '/api/feature-flags.php';
require_once __DIR__ . '/api/i18n.php';

header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store, no-cache, must-revalidate');
header('Pragma: no-cache');
header('X-Robots-Tag: noindex, nofollow');

$appName = 'DentaTrak';
$message = '';
$error = '';
$done = false;
$dev = ($appConfig['current_environment'] ?? '') === 'development';

// ---------- Opt-out ----------
if (isset($_GET['optout'])) {
    $raw = base64_decode((string)$_GET['optout'], true);
    $parts = $raw ? explode('|', $raw) : [];
    if (count($parts) === 2) {
        [$uid, $sig] = $parts;
        $eq = $pdo->prepare("SELECT email FROM users WHERE id = ?");
        $eq->execute([(int)$uid]);
        $email = $eq->fetchColumn();
        if ($email && hash_equals(hash_hmac('sha256', $email, 'dt-survey-optout'), $sig)) {
            $pdo->prepare("INSERT INTO survey_opt_outs (user_id, email, scope) VALUES (?, ?, 'surveys')")
                ->execute([(int)$uid, $email]);
            $message = t("survey.optout_done");
        } else {
            $error = t("survey.optout_invalid");
        }
    } else {
        $error = t("survey.optout_invalid");
    }
    renderSurveyShell($appName, $message, $error);
    exit;
}

// ---------- Rate limit public POSTs ----------
$ip = $_SERVER['REMOTE_ADDR'] ?? 'cli';
if (function_exists('checkRateLimit')) {
    checkRateLimit($pdo, 'survey_' . $ip, 20, 300); // 20 requests / 5 min per IP
}

$feedbackEnabled = !function_exists("isFeatureEnabled") || isFeatureEnabled("CUSTOMER_FEEDBACK");
if (!$feedbackEnabled) { renderSurveyShell($appName, "", t("survey.unavailable")); exit; }

$isPreview = false;
$inv = null;
$version = null;
$survey = null;

// ---------- Admin preview ----------
if (isset($_GET['preview'])) {
    $userEmail = $_SESSION['user_email'] ?? '';
    if (empty($_SESSION['db_user_id']) || !isSuperUser($appConfig, $userEmail)) {
        http_response_code(403);
        renderSurveyShell($appName, '', t("survey.preview_requires_admin"));
        exit;
    }
    $sid = (int)($_GET['sid'] ?? 0);
    $s = $pdo->prepare("SELECT * FROM surveys WHERE id = ?");
    $s->execute([$sid]);
    $survey = $s->fetch(PDO::FETCH_ASSOC);
    if ($survey) {
        $v = $pdo->prepare("SELECT * FROM survey_versions WHERE id = ?");
        $v->execute([$survey['current_version_id']]);
        $version = $v->fetch(PDO::FETCH_ASSOC);
    }
    if (!$survey || !$version) {
        renderSurveyShell($appName, '', t("survey.not_found"));
        exit;
    }
    $isPreview = true;
} else {
    // ---------- Token access ----------
    // Token exchange: a valid GET ?t= is moved to an encrypted HttpOnly
    // cookie and the browser is redirected to the clean URL, so repeat
    // request lines (access logs), referers and refreshes carry no token.
    $token = $_GET['t'] ?? ($_POST['t'] ?? '');
    if ((!is_string($token) || $token === '') && !empty($_COOKIE['dt_svy'])) {
        $token = dtSurveyTokenFromCookie($appConfig);
    }
    if (!is_string($token) || strlen($token) < 20 || strlen($token) > 200) {
        renderSurveyShell($appName, '', t("survey.link_invalid"));
        exit;
    }
    $q = $pdo->prepare("SELECT i.*, c.status AS campaign_status, c.name AS campaign_name
        FROM survey_invitations i JOIN survey_campaigns c ON c.id = i.campaign_id
        WHERE i.token_hash = ?");
    $q->execute([hash('sha256', $token)]);
    $inv = $q->fetch(PDO::FETCH_ASSOC);
    if (!$inv) {
        renderSurveyShell($appName, '', t("survey.link_invalid_revoked"));
        exit;
    }
    if ($inv['expires_at'] && strtotime($inv['expires_at']) < time() && $inv['status'] !== 'completed') {
        $pdo->prepare("UPDATE survey_invitations SET status = 'expired' WHERE id = ? AND status NOT IN ('completed','expired')")
            ->execute([$inv['id']]);
        renderSurveyShell($appName, '', t("survey.link_expired"));
        exit;
    }
    if ($inv['status'] === 'revoked' || $inv['status'] === 'cancelled' || $inv['campaign_status'] === 'cancelled') {
        renderSurveyShell($appName, '', t("survey.link_closed"));
        exit;
    }
    if ($inv['status'] === 'completed') {
        renderSurveyShell($appName, t("survey.confirmation"), '');
        exit;
    }
    if (isset($_GET['t']) && $_SERVER['REQUEST_METHOD'] === 'GET'
        && dtSurveyTokenCookieSet($appConfig, $token)) {
        // Cookie exchange succeeded — serve the form from the clean URL.
        // If encryption is unavailable we fall through and render here;
        // no-store + no-referrer headers still apply.
        header('Location: survey.php', true, 302);
        exit;
    }
    if ($inv['status'] === 'sent' || $inv['status'] === 'pending') {
        $pdo->prepare("UPDATE survey_invitations SET status = 'opened', opened_at = COALESCE(opened_at, NOW()) WHERE id = ? AND status IN ('sent','pending')")
            ->execute([$inv['id']]);
    }
    $v = $pdo->prepare("SELECT v.*, s.title, s.intro_text FROM survey_versions v JOIN surveys s ON s.id = v.survey_id
        JOIN survey_campaigns c ON c.survey_version_id = v.id WHERE c.id = ?");
    $v->execute([$inv['campaign_id']]);
    $version = $v->fetch(PDO::FETCH_ASSOC);
    if (!$version) {
        renderSurveyShell($appName, '', t("survey.not_found"));
        exit;
    }
    $survey = ['title' => $version['title'], 'intro_text' => $version['intro_text']];
}

$def = dtSurveyDecodeJson($version['definition_json']);
$questions = $def['questions'] ?? [];
$consent = $def['consent'] ?? [];

// ---------- POST submission ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$isPreview) {
    $answers = [];
    foreach ($questions as $q) {
        $key = $q['key'];
        $field = 'q_' . $key;
        $raw = $_POST[$field] ?? null;
        if ($raw === 'na') {
            $answers[$key] = ['na' => true];
        } elseif ($q['type'] === 'multi') {
            $answers[$key] = is_array($raw) ? array_map('strval', $raw) : ($raw !== null && $raw !== '' ? [(string)$raw] : null);
        } else {
            $answers[$key] = $raw !== null && $raw !== '' ? (string)$raw : null;
        }
    }
    $consentChoice = $_POST['consent'] ?? 'private';
    $res = dtSurveySubmit($pdo, $inv, $version, $answers, $consentChoice);
    if ($res['ok']) {
        dtSurveyTokenCookieClear($appConfig); // invitation consumed — drop token cookie
        renderSurveyShell($appName, t("survey.confirmation"), '');
        exit;
    }
    if (($res['error'] ?? '') === 'already_completed') {
        dtSurveyTokenCookieClear($appConfig);
        renderSurveyShell($appName, t("survey.confirmation"), '');
        exit;
    }
    $error = ($res['error'] ?? '') === 'validation'
        ? t("survey.validation_required")
        : t("survey.submit_error");
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && $isPreview) {
    $message = t('survey.preview_not_recorded');
}

renderSurveyForm($appName, $survey, $def, $questions, $consent, $isPreview, $error, $message, $inv, $pdo, $isPreview ? '' : $token);

function renderSurveyShell(string $appName, string $message, string $error): void
{
    ?>
    <!doctype html><html lang="en"><head>
    <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="referrer" content="no-referrer">
    <title>DentaTrak Survey</title>
    <style>
    body{font-family:Arial,sans-serif;background:#f4f7f8;margin:0;color:#1f2937}
    .wrap{max-width:640px;margin:40px auto;padding:0 16px}
    .card{background:#fff;border-radius:10px;box-shadow:0 1px 3px rgba(0,0,0,.08);padding:28px}
    h1{font-size:22px;color:#0d7a8c;margin:0 0 8px}
    .ok{background:#e8f7ee;border:1px solid #9dd6ac;color:#1d6b3a;padding:14px 16px;border-radius:8px}
    .err{background:#fdeeee;border:1px solid #f0b4b4;color:#8a2f2f;padding:14px 16px;border-radius:8px}
    .brand{font-weight:700;color:#0d7a8c;font-size:18px;margin-bottom:16px}
    </style></head><body><div class="wrap">
    <div class="brand"><?= htmlspecialchars($appName) ?></div>
    <div class="card">
    <?php if ($message): ?><p class="ok"><?= htmlspecialchars($message) ?></p><?php endif; ?>
    <?php if ($error): ?><p class="err"><?= htmlspecialchars($error) ?></p><?php endif; ?>
    </div></div></body></html>
    <?php
}

function renderSurveyForm(string $appName, array $survey, array $def, array $questions, array $consent, bool $isPreview, string $error, string $message, ?array $inv, PDO $pdo, string $token = ''): void
{
    ?>
    <!doctype html><html lang="en"><head>
    <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="referrer" content="no-referrer">
    <title><?= htmlspecialchars($survey['title']) ?> — DentaTrak</title>
    <style>
    body{font-family:Arial,sans-serif;background:#f4f7f8;margin:0;color:#1f2937}
    .wrap{max-width:640px;margin:32px auto;padding:0 16px 48px}
    .card{background:#fff;border-radius:10px;box-shadow:0 1px 3px rgba(0,0,0,.08);padding:28px;margin-bottom:16px}
    .brand{font-weight:700;color:#0d7a8c;font-size:18px}
    h1{font-size:22px;margin:0 0 6px}
    .intro{color:#4b5563;margin-bottom:0}
    fieldset{border:none;margin:0 0 22px;padding:0}
    legend{font-weight:600;margin-bottom:8px;padding:0}
    .req{color:#b42318;margin-left:4px}
    .opt{color:#6b7280;font-weight:400;font-size:13px;margin-left:6px}
    .labels{display:flex;flex-direction:column;gap:8px}
    .optrow{display:flex;align-items:flex-start;gap:8px;line-height:1.4}
    input[type=radio],input[type=checkbox]{margin-top:3px}
    textarea{width:100%;min-height:90px;border:1px solid #d1d5db;border-radius:6px;padding:10px;font:inherit;box-sizing:border-box}
    .phinote{background:#fff8e6;border:1px solid #f2d98d;color:#7a5d00;padding:12px 14px;border-radius:8px;font-size:14px;margin:0 0 18px}
    .consent{border-top:1px solid #e5e7eb;padding-top:18px;margin-top:8px}
    .consent h2{font-size:17px;margin:0 0 6px}
    .consent .note{font-size:13px;color:#6b7280;margin:10px 0 0}
    button{background:#0d7a8c;color:#fff;border:none;border-radius:6px;padding:12px 26px;font-size:16px;cursor:pointer}
    button:hover{background:#0a6473}
    .err{background:#fdeeee;border:1px solid #f0b4b4;color:#8a2f2f;padding:12px 14px;border-radius:8px;margin-bottom:16px}
    .ok{background:#e8f7ee;border:1px solid #9dd6ac;color:#1d6b3a;padding:12px 14px;border-radius:8px;margin-bottom:16px}
    .disclosure{font-size:13px;color:#6b7280;margin-top:18px}
    .preview{background:#eef4ff;border:1px solid #b6cdfa;color:#1e40af;padding:10px 14px;border-radius:8px;margin-bottom:16px;font-size:14px}
    </style></head><body><div class="wrap">
    <div class="brand"><?= htmlspecialchars($appName) ?></div>
    <div class="card">
    <?php if ($isPreview): ?><p class="preview"><?= htmlspecialchars(t('survey.preview_banner')) ?></p><?php endif; ?>
    <h1><?= htmlspecialchars($survey['title']) ?></h1>
    <?php if (!empty($survey['intro_text'])): ?><p class="intro"><?= nl2br(htmlspecialchars($survey['intro_text'])) ?></p><?php endif; ?>
    </div>
    <form method="post" action="survey.php" id="survey-form">
    <?php if ($token): ?><input type="hidden" name="t" value="<?= htmlspecialchars($token) ?>"><?php endif; ?>
    <?php if ($isPreview): ?><input type="hidden" name="preview" value="1"><input type="hidden" name="sid" value="<?= (int)($_GET['sid'] ?? 0) ?>"><?php endif; ?>
    <?php if ($error): ?><p class="err" role="alert"><?= htmlspecialchars($error) ?></p><?php endif; ?>
    <?php if ($message): ?><p class="ok"><?= htmlspecialchars($message) ?></p><?php endif; ?>
    <div class="card">
    <p class="phinote"><?= htmlspecialchars(t('survey.phi_notice')) ?></p>
    <?php foreach ($questions as $i => $q):
        $key = 'q_' . $q['key'];
        $posted = $_POST[$key] ?? null;
    ?>
    <fieldset>
        <legend><?= ($i + 1) . '. ' . htmlspecialchars($q['label']) ?>
            <?php if (!empty($q['required'])): ?><span class="req" aria-label="<?= htmlspecialchars(t('survey.required_aria')) ?>">*</span><?php else: ?><span class="opt"><?= htmlspecialchars(t('survey.optional')) ?></span><?php endif; ?>
        </legend>
        <div class="labels">
        <?php if ($q['type'] === 'rating5'): ?>
            <?php for ($n = 1; $n <= 5; $n++): ?>
            <label class="optrow"><input type="radio" name="<?= $key ?>" value="<?= $n ?>" <?= $posted === (string)$n ? 'checked' : '' ?> <?= !empty($q['required']) ? 'required' : '' ?>>
                <span><?= $n ?> – <?= htmlspecialchars($q['labels'][(string)$n] ?? '') ?></span></label>
            <?php endfor; ?>
            <?php if (!empty($q['na_allowed'])): ?>
            <label class="optrow"><input type="radio" name="<?= $key ?>" value="na" <?= $posted === 'na' ? 'checked' : '' ?>>
                <span><?= htmlspecialchars($q['na_label'] ?? 'Not applicable') ?></span></label>
            <?php endif; ?>
        <?php elseif ($q['type'] === 'single'): ?>
            <?php foreach (($q['options'] ?? []) as $opt): ?>
            <label class="optrow"><input type="radio" name="<?= $key ?>" value="<?= htmlspecialchars($opt) ?>" <?= $posted === $opt ? 'checked' : '' ?> <?= !empty($q['required']) ? 'required' : '' ?>>
                <span><?= htmlspecialchars($opt) ?></span></label>
            <?php endforeach; ?>
        <?php elseif ($q['type'] === 'multi'): ?>
            <?php foreach (($q['options'] ?? []) as $opt): ?>
            <label class="optrow"><input type="checkbox" name="<?= $key ?>[]" value="<?= htmlspecialchars($opt) ?>" <?= is_array($posted) && in_array($opt, $posted, true) ? 'checked' : '' ?>>
                <span><?= htmlspecialchars($opt) ?></span></label>
            <?php endforeach; ?>
        <?php elseif ($q['type'] === 'yesno'): ?>
            <label class="optrow"><input type="radio" name="<?= $key ?>" value="yes" <?= $posted === 'yes' ? 'checked' : '' ?> <?= !empty($q['required']) ? 'required' : '' ?>><span>Yes</span></label>
            <label class="optrow"><input type="radio" name="<?= $key ?>" value="no" <?= $posted === 'no' ? 'checked' : '' ?> <?= !empty($q['required']) ? 'required' : '' ?>><span>No</span></label>
        <?php else: ?>
            <textarea name="<?= $key ?>" maxlength="5000" aria-label="<?= htmlspecialchars($q['label']) ?>"><?= htmlspecialchars(is_string($posted) ? $posted : '') ?></textarea>
        <?php endif; ?>
        </div>
    </fieldset>
    <?php endforeach; ?>

    <?php if (!empty($consent['enabled'])): ?>
    <div class="consent">
        <h2><?= htmlspecialchars($consent['heading'] ?? 'Permission to share your feedback') ?></h2>
        <p><?= htmlspecialchars($consent['body'] ?? '') ?></p>
        <div class="labels">
        <?php foreach (($consent['options'] ?? []) as $val => $label): ?>
            <label class="optrow"><input type="radio" name="consent" value="<?= htmlspecialchars($val) ?>"
                <?= (($_POST['consent'] ?? $consent['default'] ?? 'private') === $val) ? 'checked' : '' ?>>
                <span><?= htmlspecialchars($label) ?></span></label>
        <?php endforeach; ?>
        </div>
        <p class="note"><?= htmlspecialchars($consent['note'] ?? 'Your selection will not affect your subscription, trial, benefits or access to DentaTrak.') ?></p>
    </div>
    <?php endif; ?>

    <p class="disclosure"><?= htmlspecialchars(t('survey.disclosure')) ?></p>
    <button type="submit"><?= $isPreview ? t('survey.preview_submit') : t('survey.submit') ?></button>
    </div>
    </form>
    </div></body></html>
    <?php
}
