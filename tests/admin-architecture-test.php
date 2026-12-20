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
verifyArchitecture(array_keys($catalog['views']) === ['platform','cases','integrations','delivery','health','medit','security','creation','lab','billing','drive'], 'diagram inventory');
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
    verifyArchitecture(!empty($nav['architecture']) && !empty($nav['architecture_download']) && !empty($nav['architecture_sources']) && !empty($nav['architecture_zip']) && !empty($nav['architecture_guide']) && !empty($nav['architecture_diagrams']) && !empty($nav['architecture_check']) && !empty($nav['architecture_differ']) && !empty($nav['architecture_scope']), basename($file));
}

require $root . '/api/architecture/export.php';
$catalog['atlas'] = require $root . '/api/architecture/atlas.php';
$catalog['reports'] = require $root . '/api/architecture/reports.php';
verifyArchitecture($catalog['reports']['revision'] === $catalog['revision'], 'reports use the same source revision');
verifyArchitecture($catalog['atlas']['revision'] === $catalog['revision'], 'matching analysis and diagram revisions');
$archive = tempnam(sys_get_temp_dir(), 'test-arch-');
try {
    file_put_contents($archive, architectureZip($catalog));
    $zip = new ZipArchive();
    verifyArchitecture($zip->open($archive, ZipArchive::CHECKCONS) === true, 'valid archive');
    $index = $zip->getFromName('architecture/index.html');
    $manifest = json_decode($zip->getFromName('architecture/manifest.json'), true, 512, JSON_THROW_ON_ERROR);
    foreach ($manifest['views'] as $slug => $view) {
        verifyArchitecture(str_contains($index, $view['html']) && $zip->getFromName('architecture/'.$view['html']) === gzdecode(base64_decode($catalog['views'][$slug]['data'])), $slug.' offline copy');
        verifyArchitecture(json_decode($zip->getFromName('architecture/'.$view['model']), true, 512, JSON_THROW_ON_ERROR) === $catalog['views'][$slug]['model'], $slug.' model');
    }
    foreach (['review','database','php'] as $key) {
        $entry=$manifest['reports'][$key];
        verifyArchitecture(str_contains($index,$entry['html']) && str_contains($zip->getFromName('architecture/'.$entry['html']), $entry['title']), $key.' offline page');
        $data[$key]=json_decode($zip->getFromName('architecture/'.$entry['json']),true,512,JSON_THROW_ON_ERROR);
    }
    $db=$data['database'];
    verifyArchitecture(count($db['tables'])===$manifest['inventory']['tables'] && count($db['groups'])===count($db['tables']), 'all tables grouped');
    foreach ($db['relations'] as [$child,$col,$parent,$pk]) {
        if (!in_array($col,array_column($db['tables'][$child],0),true) || !in_array($pk,array_column($db['tables'][$parent],0),true)) throw new RuntimeException('Missing FK column');
    }
    foreach ($data['php']['include_sites_detail'] as $site) {
        if (isset($site['expression']) || isset($site['alternatives'])) throw new RuntimeException('Private source in graph');
    }
    verifyArchitecture(count($data['php']['edges'])===$manifest['inventory']['edges'], 'complete include graph');
    $fixture = 'api/practice-security.php';
    $digest = hash('sha256',str_replace("\r\n","\n",file_get_contents($root.'/'.$fixture)));
    $current = architectureFreshness([$fixture=>$digest,'../outside.php'=>'', 'scripts/architecture/build.mjs'=>''], $root);
    verifyArchitecture($current === ['checked'=>1,'changed'=>[]], 'unchanged source and path filtering');
    $changed = architectureFreshness([$fixture=>str_repeat('0',64),'api/nonexistent-architecture-fixture.php'=>''], $root);
    verifyArchitecture($changed['changed'] === [$fixture,'api/nonexistent-architecture-fixture.php'], 'changed and missing source');
    $atlas = $zip->getFromName('architecture/diagnostics/atlas.html');
    verifyArchitecture(str_contains($atlas,'bauify-atlas-data') && !str_contains($atlas,'MAMP') && str_contains($atlas,'"snippets":{}'), 'sanitized Atlas');
    $lines = explode("\n", trim($zip->getFromName('architecture/SHA256SUMS.txt')));
    verifyArchitecture(count($lines) === $zip->numFiles-1, 'all files covered by checksums');
    foreach ($lines as $line) {
        [$hash,$name] = explode('  ', $line, 2);
        if (hash('sha256',$zip->getFromName('architecture/'.$name)) !== $hash) throw new RuntimeException($name);
    }
    $zip->close();
} finally {
    unlink($archive);
}
