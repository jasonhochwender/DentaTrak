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
require_once __DIR__ . '/api/architecture/export.php';
$catalog['atlas'] = require __DIR__ . '/api/architecture/atlas.php';
$catalog['reports'] = require __DIR__ . '/api/architecture/reports.php';
$format = $_GET['download'] ?? null;
if ($format === 'zip') {
    $bytes = architectureZip($catalog);
    header('Content-Type: application/zip');
    header('Content-Disposition: attachment; filename="dentatrak-architecture-portal.zip"');
    header('Content-Length: ' . strlen($bytes));
    echo $bytes;
    exit;
}
if ($format === 'manifest') {
    header('Content-Type: application/json');
    header('Content-Disposition: attachment; filename="manifest.json"');
    echo json_encode(architectureManifest($catalog), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    exit;
}
$key = $_GET['view'] ?? 'platform';
$diagramCount = count($catalog['views']);
$reports = $catalog['reports']['docs'];
foreach ($reports as $slug => $report) {
    $catalog['views'][$slug] = $report + ['refs'=>[]];
}
if ($key === 'atlas') {
    $catalog['views']['atlas'] = [
        'title' => 'Diagnostics & 3D Atlas',
        'summary' => $catalog['atlas']['files'].' JavaScript files · '.$catalog['atlas']['counts']['warning'].' static analysis warnings. No static imports detected. PHP, browser globals and source excerpts are excluded.',
        'refs' => [], 'data' => $catalog['atlas']['data']
    ];
}
if (!is_string($key) || !isset($catalog['views'][$key])) { http_response_code(404); exit; }
$view = $catalog['views'][$key];
if ($format === 'json' && isset($view['json'])) {
    header('Content-Type: application/json');
    header('Content-Disposition: attachment; filename="dentatrak-' . $key . '.json"');
    echo gzdecode(base64_decode($view['json'], true));
    exit;
}
if ($format === 'json' && isset($view['model'])) {
    header('Content-Type: application/json');
    header('Content-Disposition: attachment; filename="dentatrak-' . $key . '.json"');
    echo json_encode($view['model'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    exit;
}
$html = gzdecode(base64_decode($view['data'], true));
if ($html === false) { http_response_code(500); exit; }
if ($format === '1') {
    header('Content-Type: application/octet-stream');
    header('Content-Disposition: attachment; filename="dentatrak-' . $key . '.html"');
    // A single downloaded diagram has no sibling diagnostics folder.
    if (isset($view['model'])) {
        $review = gzdecode(base64_decode($reports['review']['data'], true));
        $html = str_replace("location.href='../diagnostics/review.html'", "location.href=URL.createObjectURL(new Blob([" . json_encode($review, JSON_HEX_TAG | JSON_THROW_ON_ERROR) . "],{type:'text/html'}))", $html);
    }
    echo $html;
    exit;
}
// Compare only files shipped in the application. The CLI also checks migrations and new files.
$freshness = null;
if (isset($_GET['check'])) {
    $graph = json_decode(gzdecode(base64_decode($reports['php']['json'],true)),true,512,JSON_THROW_ON_ERROR);
    $freshness = architectureFreshness($graph['fingerprints'], __DIR__);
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
.arch-bar .arch-zip{background:#115e59;color:white;border-color:#115e59}
.arch-tools{display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:12px;margin-bottom:12px}
.arch-tools .arch-bar{margin:0}
.arch-tools small{color:#526577}
.arch-notes{white-space:pre-wrap;overflow-wrap:anywhere;font:inherit;line-height:1.6}
.arch-map{max-width:100%;box-sizing:border-box}
.arch-map{display:block;width:100%;height:calc(100vh - 250px);min-height:510px;border:1px solid #cbd5e1;border-radius:12px;background:white}
.arch-refs{font-size:13px;padding:12px 0;overflow-wrap:anywhere}
.arch-refs summary{cursor:pointer;font-weight:600}
.arch-refs li{padding:4px}
</style></head>
<?php paAdminChrome('architecture', $title, 'Archify ' . $catalog['version'] . ' · ' . substr($catalog['revision'], 0, 10)); ?>
<div class="arch-tools">
<small><?= $diagramCount ?> <?= paAdminEscape(t('admin_nav.architecture_diagrams')) ?> · <?= count($catalog['sources']) ?> <?= paAdminEscape(t('admin_nav.architecture_sources')) ?> · <?= paAdminEscape(substr($catalog['generated'],0,10)) ?></small>
<div class="arch-bar">
<a href="?view=<?= rawurlencode($key) ?>&amp;check=1"><?= paAdminEscape(t('admin_nav.architecture_check')) ?></a>
<a href="?download=manifest">Manifest JSON</a>
<?php if (isset($view['model']) || isset($view['json'])): ?><a href="?view=<?= rawurlencode($key) ?>&amp;download=json">JSON ↓</a><?php endif; ?>
<a href="?view=<?= rawurlencode($key) ?>&amp;download=1"><?= paAdminEscape(t('admin_nav.architecture_download')) ?></a>
<a class="arch-zip" href="?download=zip"><?= paAdminEscape(t('admin_nav.architecture_zip')) ?> ↓</a>
</div></div>
<?php if ($freshness !== null): ?>
<details class="arch-refs" open>
<summary><?= paAdminEscape(t('admin_nav.architecture_check')) ?> · <?= count($freshness['changed']) ?> / <?= $freshness['checked'] ?> <?= paAdminEscape(t('admin_nav.architecture_differ')) ?></summary>
<p><?= paAdminEscape(t('admin_nav.architecture_scope')) ?></p>
<?php foreach ($freshness['changed'] as $file): ?><div><code><?= paAdminEscape($file) ?></code></div><?php endforeach; ?>
</details>
<?php endif; ?>
<nav class="arch-bar" aria-label="<?= paAdminEscape($title) ?>">
<?php foreach (['review','database','php','atlas'] as $slug): ?>
<a href="?view=<?= $slug ?>" <?= $slug === $key ? 'aria-current="page"' : '' ?>><?= paAdminEscape($reports[$slug]['title'] ?? 'JavaScript & 3D Atlas') ?></a>
<?php endforeach; ?>
</nav>
<nav class="arch-bar" aria-label="<?= paAdminEscape(t('admin_nav.architecture_diagrams')) ?>">
<?php foreach ($catalog['views'] as $slug => $entry): if (!isset($entry['model'])) continue; ?>
<a href="?view=<?= rawurlencode($slug) ?>" <?= $slug === $key ? 'aria-current="page"' : '' ?>><?= paAdminEscape($entry['title']) ?></a>
<?php endforeach; ?>

</nav>
<p><?= paAdminEscape($view['summary']) ?></p>
<iframe class="arch-map" title="<?= paAdminEscape($view['title']) ?>" sandbox="allow-scripts allow-downloads allow-popups" referrerpolicy="no-referrer" srcdoc="<?= paAdminEscape($html) ?>"></iframe>
<?php if ($view['refs']): ?>
<details class="arch-refs"><summary><?= paAdminEscape(t('admin_nav.architecture_sources')) ?> (<?= count($view['refs']) ?>)</summary><ul>
<?php foreach ($view['refs'] as $ref): ?>
<li><?= paAdminEscape($ref['label']) ?> · <a target="_blank" rel="noopener noreferrer" href="https://github.com/jasonhochwender/DentaTrak/blob/<?= rawurlencode($catalog['revision']) ?>/<?= paAdminEscape($ref['path']) ?>#L<?= (int)$ref['line'] ?>-L<?= (int)$ref['end_line'] ?>"><?= paAdminEscape($ref['path']) ?> #<?= (int)$ref['line'] ?></a></li>
<?php endforeach; ?>
</ul></details>
<?php endif; ?>
<details class="arch-refs"><summary><?= paAdminEscape(t('admin_nav.architecture_guide')) ?></summary><pre class="arch-notes"><?= paAdminEscape($catalog['guide']) ?></pre></details>
<script>
window.addEventListener('message', function (event) {
    const viewer = document.querySelector('.arch-map');
    if (viewer && event.source === viewer.contentWindow && event.data === 'dtk-architecture-review') {
        location.assign('?view=review');
    }
});
</script>
<?php paAdminChromeEnd(); ?></html>
