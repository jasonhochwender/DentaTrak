<?php
/** Private, static Archify snapshot. No repository or build tools at runtime. */
require_once __DIR__ . '/api/session.php';
require_once __DIR__ . '/api/appConfig.php';
require_once __DIR__ . '/api/csrf.php';
require_once __DIR__ . '/api/security-headers.php';
require_once __DIR__ . '/api/dev-tools-access.php';
setSecurityHeaders();
header('Cache-Control: private, no-store');
if (empty($_SESSION['db_user_id'])) { header('Location: login.php'); exit; }
if (!isSuperUser($appConfig, $_SESSION['user_email'] ?? '') && ($appConfig['current_environment'] ?? '') !== 'development') {
    http_response_code(403);
    exit;
}
require_once __DIR__ . '/api/feature-flags.php';
require_once __DIR__ . '/admin-layout.php';
$catalog = require __DIR__ . '/api/architecture/catalog.php';
$key = $_GET['view'] ?? 'platform';
if (!is_string($key) || !isset($catalog['views'][$key])) { http_response_code(404); exit; }
$view = $catalog['views'][$key];
$html = gzdecode(base64_decode($view['data'], true));
if ($html === false) { http_response_code(500); exit; }
if (isset($_GET['download'])) {
    header('Content-Type: application/octet-stream');
    header('Content-Disposition: attachment; filename="dentatrak-' . $key . '.html"');
    echo $html;
    exit;
}
$title = t('admin_nav.architecture');
?>
<!doctype html>
<html lang="<?= paAdminEscape(getHtmlLang()) ?>"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<meta name="csrf-token" content="<?= paAdminEscape(generateCsrfToken()) ?>">
<title><?= paAdminEscape($title) ?> · DentaTrak</title>
<?php require __DIR__ . '/partials/brand-icons.php'; ?>
<link rel="stylesheet" href="<?= appAssetUrl('css/app.css') ?>">
<link rel="stylesheet" href="<?= appAssetUrl('css/admin.css') ?>">
<style>
.arch-bar{display:flex;flex-wrap:wrap;align-items:center;gap:8px;margin-bottom:12px}
.arch-bar a{padding:9px 12px;border:1px solid #cbd5e1;border-radius:8px;background:#fff;color:#164e63;font-weight:600;font-size:14px;text-decoration:none}
.arch-bar a:hover{border-color:#0e7490}
.arch-bar a[aria-current]{background:#115e59;border-color:#115e59;color:#fff}
.arch-bar a:last-child{margin-left:auto}
.arch-map{display:block;width:100%;height:calc(100vh - 250px);min-height:510px;border:1px solid #cbd5e1;border-radius:12px;background:white}
.arch-refs{font-size:13px;padding:12px 0;overflow-wrap:anywhere}
.arch-refs summary{cursor:pointer;font-weight:600}
.arch-refs li{padding:4px}
</style></head>
<?php paAdminChrome('architecture', $title, 'Archify ' . $catalog['version'] . ' · ' . substr($catalog['revision'], 0, 10)); ?>
<nav class="arch-bar" aria-label="<?= paAdminEscape($title) ?>">
<?php foreach ($catalog['views'] as $slug => $entry): ?>
<a href="?view=<?= rawurlencode($slug) ?>" <?= $slug === $key ? 'aria-current="page"' : '' ?>><?= paAdminEscape($entry['title']) ?></a>
<?php endforeach; ?>
<a href="?view=<?= rawurlencode($key) ?>&amp;download=1"><?= paAdminEscape(t('admin_nav.architecture_download')) ?> ↓</a>
</nav>
<p><?= paAdminEscape($view['summary']) ?></p>
<iframe class="arch-map" title="<?= paAdminEscape($view['title']) ?>" sandbox="allow-scripts allow-downloads allow-popups" referrerpolicy="no-referrer" srcdoc="<?= paAdminEscape($html) ?>"></iframe>
<details class="arch-refs"><summary><?= paAdminEscape(t('admin_nav.architecture_sources')) ?> (<?= count($view['refs']) ?>)</summary><ul>
<?php foreach ($view['refs'] as $ref): ?>
<li><?= paAdminEscape($ref['label']) ?> · <a target="_blank" rel="noopener noreferrer" href="https://github.com/jasonhochwender/DentaTrak/blob/<?= rawurlencode($catalog['revision']) ?>/<?= paAdminEscape($ref['path']) ?>#L<?= (int)$ref['line'] ?>-L<?= (int)$ref['end_line'] ?>"><?= paAdminEscape($ref['path']) ?> #<?= (int)$ref['line'] ?></a></li>
<?php endforeach; ?>
</ul></details>
<?php paAdminChromeEnd(); ?></html>
