<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit;
require_once __DIR__.'/PhpDependencyAnalyzer.php';
$root = dirname(__DIR__,2);
chdir($root);
$files = [];
exec('git ls-files -- "*.php" "js/*.js" "cloudbuild.yaml" "Dockerfile" "migrations/*.sql" "scripts/provision-integration-worker.sh"', $tracked, $rc);
if ($rc || !$tracked) throw new RuntimeException('Run in a Git checkout');
$hashes = [];
$metrics = [];
foreach ($tracked as $file) {
    if (preg_match('#^(tests/|scripts/architecture/|api/architecture/|admin-architecture\.php$)#',$file)) continue;
    $src = str_replace("\r\n","\n",file_get_contents($file));
    $hashes[$file] = hash('sha256',$src);
    if (!preg_match('~^(?:api/.*|partials/.*|[^/]+)\.php$~',$file)) continue;
    $files[] = $file;
    // Token counts are a comparative review signal. No source expressions are stored.
    $tokens=token_get_all($src);
    $stack=[]; $pending=null; $depth=0; $branches=0;
    foreach ($tokens as $i=>$t) {
        if (is_array($t)) {
            [$kind,$text,$line]=$t;
            if ($kind===T_FUNCTION) {
                $j=$i+1;
                while (isset($tokens[$j]) && (is_array($tokens[$j]) && in_array($tokens[$j][0],[T_WHITESPACE,T_COMMENT,T_DOC_COMMENT,T_AMPERSAND_NOT_FOLLOWED_BY_VAR_OR_VARARG],true))) $j++;
                $name=is_array($tokens[$j]??null) && $tokens[$j][0]===T_STRING ? $tokens[$j][1] : 'closure';
                $pending=['file'=>$file,'name'=>$name,'line'=>$line,'branches'=>0,'depth'=>$depth];
            }
            if (in_array($kind,[T_CURLY_OPEN,T_DOLLAR_OPEN_CURLY_BRACES],true)) $depth++;
            if ($stack && in_array($kind,[T_IF,T_ELSEIF,T_FOR,T_FOREACH,T_WHILE,T_CASE,T_CATCH,T_BOOLEAN_AND,T_BOOLEAN_OR,T_LOGICAL_AND,T_LOGICAL_OR],true)) $stack[count($stack)-1]['branches']++;
        } elseif ($t==='{') {
            if ($pending) { $stack[]=$pending; $pending=null; }
            $depth++;
        } elseif ($t===';') {
            $pending=null;
        } elseif ($t==='}') {
            $depth--;
            if ($stack && end($stack)['depth']===$depth) {
                $fn=array_pop($stack);
                unset($fn['depth']);
                $metrics[]=$fn;
            }
        }
    }
    unset($tokens);
}
usort($metrics,fn($a,$b)=>$b['branches']<=>$a['branches']);
$a=(new PhpDependencyAnalyzer($root,[],$files))->analyze();
$a['functions']=$metrics;
$a['fingerprints']=$hashes;
foreach ($a['include_sites_detail'] as &$site) {
    $site=array_intersect_key($site,array_flip(['from','line','kind','classification','targets']));
}
unset($site);
if (($argv[1]??'')==='--local') {
    require_once __DIR__.'/schema.php';
    require_once $root.'/api/appConfig.php';
    if ($appConfig['current_environment']!=='development'||(int)$appConfig['db_port']!==3308) throw new RuntimeException('Expected local development DB on 3308');
    file_put_contents(__DIR__.'/review/schema.json',json_encode(architectureSchema($pdo,'local development'),JSON_THROW_ON_ERROR));
}
file_put_contents(__DIR__.'/review/php.json',json_encode($a,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES));
echo json_encode([$a['files_scanned'],$a['resolved_edges'],$a['classification_counts'],count($a['include_cycles']),array_slice($metrics,0,4),array_slice($a['top_fanin'],0,3)]);
