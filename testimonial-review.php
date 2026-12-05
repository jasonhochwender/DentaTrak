<?php
/**
 * Public testimonial approval page — customer reviews proposed wording
 * and attribution, then approves or declines. Token-gated; no login needed.
 */

require_once __DIR__ . '/api/bootstrap.php';
require_once __DIR__ . '/api/appConfig.php';
require_once __DIR__ . '/api/survey-store.php';

header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');
require_once __DIR__ . '/api/feature-flags.php';
if (function_exists('isFeatureEnabled') && !isFeatureEnabled('CUSTOMER_FEEDBACK')) { http_response_code(404); exit; }

$token = $_GET['t'] ?? ($_POST['t'] ?? '');
$message = '';
$error = '';
$row = null;

if (is_string($token) && strlen($token) >= 20) {
    $q = $pdo->prepare("SELECT * FROM survey_testimonials WHERE customer_token_hash = ?");
    $q->execute([hash('sha256', $token)]);
    $row = $q->fetch(PDO::FETCH_ASSOC);
}

if ($row) {
    $expired = $row['customer_token_expires'] && strtotime($row['customer_token_expires']) < time();
    if ($expired) {
        $error = 'This approval link has expired.';
        $row = null;
    } elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && $row['status'] === 'pending_approval') {
        $decision = $_POST['decision'] ?? '';
        if ($decision === 'approve') {
            $pdo->prepare("UPDATE survey_testimonials SET status = 'approved', approved_at = NOW(), customer_token_hash = NULL WHERE id = ?")->execute([$row['id']]);
            $message = 'Thank you — your testimonial has been approved for use.';
            $row = null;
        } elseif ($decision === 'decline') {
            $pdo->prepare("UPDATE survey_testimonials SET status = 'rejected', customer_token_hash = NULL WHERE id = ?")->execute([$row['id']]);
            $message = 'Understood — we will not use this testimonial.';
            $row = null;
        }
    } elseif ($row['status'] !== 'pending_approval') {
        $error = 'This testimonial is no longer awaiting your approval.';
        $row = null;
    }
} elseif (!$error) {
    $error = 'This approval link is invalid.';
}
?>
<!doctype html><html lang="en"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="referrer" content="no-referrer">
<title>Testimonial Review — DentaTrak</title>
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
</style></head><body><div class="wrap">
<div class="brand">DentaTrak</div>
<div class="card">
<?php if ($message): ?><p class="ok"><?= htmlspecialchars($message) ?></p><?php endif; ?>
<?php if ($error): ?><p class="err"><?= htmlspecialchars($error) ?></p><?php endif; ?>
<?php if ($row): ?>
<h1 style="font-size:20px;margin-top:0">Please review your testimonial</h1>
<p>You gave us permission to share your feedback. Here is the wording we would like to use:</p>
<blockquote><?= nl2br(htmlspecialchars($row['proposed_text'] ?? '')) ?></blockquote>
<p><strong>Attribution:</strong>
<?= htmlspecialchars(['name_practice' => 'Your name and practice name', 'practice_only' => 'Your practice name only', 'anonymous' => 'Anonymous'][$row['attribution_pref']] ?? 'Anonymous') ?></p>
<form method="post">
<input type="hidden" name="t" value="<?= htmlspecialchars($token) ?>">
<button type="submit" name="decision" value="approve" class="approve">Approve this testimonial</button>
<button type="submit" name="decision" value="decline" class="decline">Decline</button>
</form>
<?php endif; ?>
</div></div></body></html>
