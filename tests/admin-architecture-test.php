<?php
// Metadata and diagram checks only. No database connection or customer data.
if (PHP_SAPI !== 'cli') exit;
$root = dirname(__DIR__);
$catalog = require $root . '/api/architecture/catalog.php';
$page = file_get_contents($root . '/admin-architecture.php');
function verifyArchitecture(bool $ok, string $what): void {
    if (!$ok) throw new RuntimeException($what);
    echo "PASS $what\n";
}
$load = strpos($page, 'api/architecture/catalog.php');
foreach (['db_user_id','isSuperUser(', 'private, no-store'] as $guard) {
    verifyArchitecture(strpos($page, $guard) !== false && strpos($page, $guard) < $load, $guard . ' before catalog access');
}
verifyArchitecture(str_contains($page, 'sandbox="allow-scripts allow-downloads allow-popups"'), 'isolated viewer');
verifyArchitecture(array_keys($catalog['views']) === ['platform','cases','integrations','delivery'], 'diagram inventory');
foreach ($catalog['views'] as $slug => $entry) {
    $html = gzdecode(base64_decode($entry['data'], true));
    verifyArchitecture(str_contains($html, '<svg') && str_contains($html, $catalog['revision']) && str_contains($html, $entry['title']), $slug . ' diagram and revision');
    foreach ($entry['refs'] as $ref) {
        $path = $root . '/' . $ref['path'];
        if (!is_file($path) || $ref['line'] < 1 || $ref['end_line'] > count(file($path))) throw new RuntimeException('Invalid source reference ' . $path);
    }
}
foreach (glob($root . '/locales/*.json') as $file) {
    $nav = json_decode(file_get_contents($file), true, 512, JSON_THROW_ON_ERROR)['admin_nav'];
    verifyArchitecture(!empty($nav['architecture']) && !empty($nav['architecture_download']) && !empty($nav['architecture_sources']), basename($file));
}
