<?php
/**
 * Public testimonial approval page — customer reviews proposed wording
 * and attribution, then approves or declines. Token-gated; no login needed.
 *
 * Phase 3: the customer sees the exact wording snapshotted at send time
 * (review_text / review_attribution), may choose a more conservative
 * attribution within their consent, and their approval records the exact
 * approved text + attribution. Any later wording/attribution change by an
 * administrator invalidates the approval (handled server-side).
 */

require_once __DIR__ . '/api/bootstrap.php';
require_once __DIR__ . '/api/appConfig.php';
require_once __DIR__ . '/api/survey-store.php';
require_once __DIR__ . '/api/i18n.php';
require_once __DIR__ . '/api/feature-flags.php';

header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store, no-cache, must-revalidate');
header('X-Robots-Tag: noindex, nofollow');
if (function_exists('isFeatureEnabled') && !isFeatureEnabled('CUSTOMER_FEEDBACK')) { http_response_code(404); exit; }

// Token exchange: valid GET ?t= -> encrypted HttpOnly cookie -> clean URL.
$token = $_GET['t'] ?? ($_POST['t'] ?? '');
if ((!is_string($token) || $token === '') && !empty($_COOKIE['dt_svy'])) {
    $token = dtSurveyTokenFromCookie($appConfig);
}

$message = '';
$error = '';
$row = null;

if (is_string($token) && strlen($token) >= 20 && strlen($token) <= 200) {
    $q = $pdo->prepare("SELECT t.*, con.choice AS consent_choice FROM survey_testimonials t
        JOIN survey_consents con ON con.id = t.consent_id WHERE t.customer_token_hash = ?");
    $q->execute([hash('sha256', $token)]);
    $row = $q->fetch(PDO::FETCH_ASSOC);
}

if ($row) {
    $lang = $row['language'] ?: 'en-US';
    $tt = fn(string $k) => dtSurveyT($lang, 'survey.testimonial.' . $k);
    $expired = $row['customer_token_expires'] && strtotime($row['customer_token_expires']) < time();
    if ($expired) {
        $error = $tt('link_expired');
        $row = null;
    } elseif (isset($_GET['t']) && $_SERVER['REQUEST_METHOD'] === 'GET'
        && dtSurveyTokenCookieSet($appConfig, $token)) {
        header('Location: testimonial-review.php', true, 302);
        exit;
    } elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && $row['status'] === 'pending_approval') {
        $decision = $_POST['decision'] ?? '';
        if ($decision === 'approve') {
            // Customer may pick any attribution allowed by their consent;
            // the chosen value + exact wording are snapshotted on approval.
            $allowed = dtSurveyAttributionAllowed((string)$row['consent_choice']);
            $chosen = in_array($_POST['attribution'] ?? '', $allowed, true)
                ? $_POST['attribution'] : ($row['review_attribution'] ?? 'anonymous');
            $pdo->prepare("UPDATE survey_testimonials SET status = 'approved', approved_at = NOW(),
                    approved_text = review_text, approved_attribution = ?, customer_attribution = ?,
                    customer_token_hash = NULL WHERE id = ? AND status = 'pending_approval'")
                ->execute([$chosen, $chosen, $row['id']]);
            dtSurveyTokenCookieClear($appConfig);
            $message = $tt('approved_msg');
            $row = null;
        } elseif ($decision === 'decline') {
            $pdo->prepare("UPDATE survey_testimonials SET status = 'rejected', customer_token_hash = NULL WHERE id = ?")->execute([$row['id']]);
            dtSurveyTokenCookieClear($appConfig);
            $message = $tt('declined_msg');
            $row = null;
        }
    } elseif ($row['status'] !== 'pending_approval') {
        $error = $tt('not_pending');
        $row = null;
    }
} elseif (!$error) {
    $lang = 'en-US';
    $tt = fn(string $k) => dtSurveyT($lang, 'survey.testimonial.' . $k);
    $error = $tt('link_invalid');
}
?>
<!doctype html><html lang="<?= htmlspecialchars(substr((string)($lang ?? 'en-US'), 0, 10)) ?>"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="referrer" content="no-referrer">
<title><?= htmlspecialchars($tt('page_title')) ?> — DentaTrak</title>
<style>
body{font-family:Arial,sans-serif;background:#f4f7f8;margin:0;color:#1f2937}
.wrap{max-width:640px;margin:40px auto;padding:0 16px}
.card{background:#fff;border-radius:10px;box-shadow:0 1px 3px rgba(0,0,0,.08);padding:28px}
.brand{font-weight:700;color:#0d7a8c;font-size:18px;margin-bottom:16px}
.ok{background:#e8f7ee;border:1px solid #9dd6ac;color:#1d6b3a;padding:14px;border-radius:8px}
.err{background:#fdeeee;border:1px solid #f0b4b4;color:#8a2f2f;padding:14px;border-radius:8px}
blockquote{border-left:3px solid #0d7a8c;padding-left:14px;color:#374151;font-style:italic}
button{border:none;border-radius:6px;padding:11px 22px;font-size:15px;cursor:pointer;margin-right:10px}
.approve{background:#0d7a8c;color:#fff}
.decline{background:#fff;color:#6b7280;border:1px solid #d1d5db}
.optrow{display:flex;align-items:flex-start;gap:8px;line-height:1.4;margin:6px 0}
</style></head><body><div class="wrap">
<div class="brand">DentaTrak</div>
<div class="card">
<?php if ($message): ?><p class="ok"><?= htmlspecialchars($message) ?></p><?php endif; ?>
<?php if ($error): ?><p class="err"><?= htmlspecialchars($error) ?></p><?php endif; ?>
<?php if ($row):
    $allowed = dtSurveyAttributionAllowed((string)$row['consent_choice']);
    $current = $row['review_attribution'] ?? $row['attribution_pref'] ?? 'anonymous';
?>
<h1 style="font-size:20px;margin-top:0"><?= htmlspecialchars($tt('heading')) ?></h1>
<p><?= htmlspecialchars($tt('intro')) ?></p>
<blockquote><?= nl2br(htmlspecialchars($row['review_text'] ?? $row['proposed_text'] ?? '')) ?></blockquote>
<form method="post">
<input type="hidden" name="t" value="<?= htmlspecialchars($token) ?>">
<p><strong><?= htmlspecialchars($tt('attribution')) ?></strong></p>
<?php foreach ($allowed as $a): ?>
<label class="optrow"><input type="radio" name="attribution" value="<?= $a ?>" <?= $current === $a ? 'checked' : '' ?>>
    <span><?= htmlspecialchars($tt('attr_' . $a)) ?></span></label>
<?php endforeach; ?>
<div style="margin-top:16px">
<button type="submit" name="decision" value="approve" class="approve"><?= htmlspecialchars($tt('approve')) ?></button>
<button type="submit" name="decision" value="decline" class="decline"><?= htmlspecialchars($tt('decline')) ?></button>
</div>
</form>
<?php endif; ?>
</div></div></body></html>
