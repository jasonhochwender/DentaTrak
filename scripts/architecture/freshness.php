<?php
// Advisory only. Run from a Git checkout, never from a web request.
if (PHP_SAPI !== 'cli') exit;
chdir(dirname(__DIR__,2));
$reports = require 'api/architecture/reports.php';
$analysis = json_decode(gzdecode(base64_decode($reports['docs']['php']['json'],true)),true,512,JSON_THROW_ON_ERROR);
$hashes = $analysis['fingerprints'];
$changes = [];
foreach ($hashes as $file=>$expected) {
    if (!is_file($file)) $changes[$file]='missing';
    elseif (hash('sha256',str_replace("\r\n","\n",file_get_contents($file))) !== $expected) $changes[$file]='changed';
}
exec('git ls-files -- "*.php" "js/*.js" "cloudbuild.yaml" "Dockerfile" "migrations/*.sql" "scripts/provision-integration-worker.sh"', $tracked, $status);
if ($status || !$tracked) throw new RuntimeException('Git inventory unavailable');
foreach ($tracked as $file) {
    if (!preg_match('#^(tests/|scripts/architecture/|api/architecture/|admin-architecture\.php$)#',$file) && !isset($hashes[$file])) $changes[$file]='added';
}
echo json_encode(['status'=>$changes?'Potentially outdated':'Tracked sources unchanged','analyzed'=>$reports['revision'],'files'=>count($hashes),'changes'=>$changes,'schema_capture'=>$reports['captured'],'note'=>'No live database comparison. Review migrations separately.'],JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES),PHP_EOL;
