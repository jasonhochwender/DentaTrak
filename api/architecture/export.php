<?php
// Call only with the static, versioned catalog. Never accept a path from HTTP.
function architectureManifest(array $catalog): array {
    $manifest = array_intersect_key($catalog, array_flip(['revision','version','generated','sources']));
    $manifest['inventory'] = $catalog['reports']['counts'];
    $manifest['schema'] = ['environment'=>$catalog['reports']['environment'],'captured'=>$catalog['reports']['captured']];
    $manifest['reviewed'] = $catalog['reports']['reviewed'];
    foreach ($catalog['reports']['docs'] as $key => $report) {
        $manifest['reports'][$key] = ['title'=>$report['title'],'html'=>"diagnostics/$key.html",'json'=>"diagnostics/$key.json"];
    }
    $manifest['diagnostics'] = array_diff_key($catalog['atlas'], ['data'=>true]);
    foreach ($catalog['views'] as $key => $view) {
        $manifest['views'][$key] = [
            'title' => $view['title'], 'summary' => $view['summary'],
            'html' => "diagrams/$key.html", 'model' => "source/$key.json",
            'references' => $view['refs'],
        ];
    }
    return $manifest;
}

function architectureZip(array $catalog): string {
    $path = tempnam(sys_get_temp_dir(), 'dtk-arch-');
    if ($path === false) throw new RuntimeException('Temporary storage unavailable');
    try {
        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Cannot open archive');
        }
        $checksums = '';
        $add = static function(string $name, string $body) use ($zip, &$checksums): void {
            if (!$zip->addFromString('architecture/' . $name, $body)) throw new RuntimeException('Cannot add file');
            $checksums .= hash('sha256', $body) . '  ' . $name . "\n";
        };
        $esc = static fn($s) => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
        $manifest = architectureManifest($catalog);
        $index = '<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>DentaTrak architecture</title>
<style>body{max-width:920px;margin:5vh auto;padding:0 5%;background:#f3f7f9;color:#162f43;font:16px/1.55 system-ui}header{border-top:5px solid #08796f;padding-top:1rem}h1{font-size:clamp(26px,5vw,42px);margin:12px 0;letter-spacing:-.04em}main{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,350px),1fr));gap:16px;margin:28px 0}article{background:white;border:1px solid #d2dfe6;border-radius:14px;padding:22px}a{color:#00685f;text-underline-offset:4px}h2{margin:0;font-size:21px}small{color:#446078}footer{padding:18px 0;border-top:1px solid #bbcbd5}</style>
<header><strong>DentaTrak &nbsp; / &nbsp; Internal documentation</strong><h1>Architecture</h1><small>Archify ' . $esc($catalog['version']) . ' · ' . $esc(substr($catalog['revision'],0,10)) . ' · ' . $esc(substr($catalog['generated'],0,10)) . '</small></header><main>';
        foreach (['review','database','php'] as $slug) {
            $report = $catalog['reports']['docs'][$slug];
            $entry = $manifest['reports'][$slug];
            $add($entry['html'], gzdecode(base64_decode($report['data'], true)));
            $add($entry['json'], gzdecode(base64_decode($report['json'], true)));
            $index .= '<article><h2><a href="'.$entry['html'].'">'.$esc($entry['title']).'</a></h2><p>'.$esc($report['summary']).'</p><a href="'.$entry['json'].'">Download JSON</a></article>';
        }
        foreach ($catalog['reports']['tools'] as $name => $bytes) {
            $add('source/'.$name, gzdecode(base64_decode($bytes,true)));
        }
        foreach ($manifest['views'] as $key => $view) {
            $entry = $catalog['views'][$key];
            $html = gzdecode(base64_decode($entry['data'], true));
            if ($html === false || !str_contains($html, '<svg')) throw new RuntimeException('Invalid diagram');
            $add($view['html'], $html);
            $add($view['model'], json_encode($entry['model'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
            $index .= '<article><h2><a href="'.$view['html'].'">'.$esc($view['title']).'</a></h2><p>'.$esc($view['summary']).'</p><a href="'.$view['model'].'">Diagram JSON</a></article>';
        }
        $add('diagnostics/atlas.html', gzdecode(base64_decode($catalog['atlas']['data'], true)));
        $add('source/atlas.mjs', $catalog['atlasGenerator']);
        $index .= '<article><h2><a href="diagnostics/atlas.html">JavaScript diagnostics &amp; 3D Atlas</a></h2><p>Archify analyzed '.(int)$catalog['atlas']['files'].' JavaScript files. Static imports only. PHP and browser globals are outside this analysis. Source excerpts and task prompts are omitted.</p></article></main><footer><a href="manifest.json">Source references</a> · <a href="README.md">Regeneration guide</a> · <a href="SHA256SUMS.txt">Checksums</a><p>Diagrams work offline. GitHub source links require repository access.</p></footer></html>';
        $add('index.html', $index);
        $add('manifest.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        $add('README.md', "Extract the entire archive and open index.html in a browser.\n\n" . $catalog['guide']);
        $add('source/build.mjs', $catalog['generator']);
        $add('SHA256SUMS.txt', $checksums);
        if (!$zip->close()) throw new RuntimeException('Cannot finalize archive');
        $bytes = file_get_contents($path);
        if ($bytes === false) throw new RuntimeException('Cannot read archive');
        return $bytes;
    } finally {
        unset($add, $zip);
        unlink($path);
    }
}

/** Compare the allowlisted PHP and JS inventory without reading any application data. */
function architectureFreshness(array $fingerprints, string $root): array {
    $freshness = ['checked'=>0,'changed'=>[]];
    foreach ($fingerprints as $path => $hash) {
        if (!preg_match('~^(?:(?:api|partials)/[\\w./-]+\\.php|[\\w.-]+\\.php|js/[\\w./-]+\\.js)$~D', $path) || str_contains($path,'..')) continue;
        $contents = @file_get_contents($root . '/' . $path);
        $freshness['checked']++;
        if ($contents === false || !hash_equals($hash,hash('sha256',str_replace("\r\n","\n",$contents)))) {
            $freshness['changed'][] = $path;
        }
    }
    return $freshness;
}
