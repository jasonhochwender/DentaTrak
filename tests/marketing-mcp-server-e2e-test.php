<?php
/**
 * MCP server end-to-end wiring test: boots a real php -S serving api/mcp/server.php
 * with a self-provisioned superuser token, then exercises the JSON-RPC surface:
 *   - unauthenticated requests are refused (401)
 *   - initialize + tools/list enumerate every hunter_* tool with schemas
 *   - hunter_get_usage dispatches and fails closed cleanly without HUNTER_API_KEY
 *   - pre-existing tools remain listed (regression guard)
 * No live Hunter calls are made; no credits are consumed. Self-cleaning.
 */
if (PHP_SAPI !== 'cli') { exit; }
require_once __DIR__ . '/test-server-helper.php';

$env = [];
foreach (file(__DIR__ . '/../.env', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $l)
    if (strpos($l, '=') !== false && $l[0] !== '#') { [$k, $v] = explode('=', $l, 2); $env[trim($k)] = trim($v); }
$pdo = null;
foreach ([3308, 3306] as $port) {
    try {
        $pdo = new PDO('mysql:host=127.0.0.1;port=' . $port . ';dbname=' . ($env['DB_NAME'] ?? 'dental_case_tracker'),
            $env['DB_USER_LOCAL'] ?? 'root', $env['DB_PASSWORD_LOCAL'] ?? '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        break;
    } catch (Throwable $e) {}
}
if (!$pdo) { echo "SKIP: dev DB unreachable\n"; exit(0); }

$pass = 0; $fail = 0;
$t = function (string $n, bool $c, $x = '') use (&$pass, &$fail) { $c ? $pass++ : $fail++; echo ($c ? 'PASS' : 'FAIL') . " $n" . ($x !== '' ? "  [$x]" : '') . "\n"; };

// --- fixture: superuser token row -----------------------------------------
$user = createLoginFixtureUser($pdo, 'mcphunter');
$userId = $user['id'];
$fixtureEmail = $user['email'];
$token = 'mcptest-' . bin2hex(random_bytes(16));
$tokenRowId = sprintf('%04x%04x-%04x-%04x-%04x-%04x%04x%04x', mt_rand(0, 0xffff), mt_rand(0, 0xffff), mt_rand(0, 0xffff), mt_rand(0, 0x0fff) | 0x4000, mt_rand(0, 0x3fff) | 0x8000, mt_rand(0, 0xffff), mt_rand(0, 0xffff), mt_rand(0, 0xffff));
$pdo->prepare("INSERT INTO mcp_access_tokens (id, user_id, client_id, token_hash, scope, expires_at) VALUES (?, ?, 'test-client', ?, 'marketing', DATE_ADD(NOW(), INTERVAL 1 HOUR))")
    ->execute([$tokenRowId, $userId, hash('sha256', $token)]);
register_shutdown_function(function () use ($pdo, $tokenRowId) {
    try { $pdo->prepare("DELETE FROM mcp_access_tokens WHERE id = ?")->execute([$tokenRowId]); } catch (Throwable $e) {}
});

// --- boot php -S with the fixture email appended to SUPER_USERS ------------
// Children inherit the parent environment by default, so adjusting it here
// (before the spawn) is the reliable cross-platform mechanism.
$port = allocateTestPort();
$docroot = realpath(__DIR__ . '/..');
putenv('SUPER_USERS=' . ($env['SUPER_USERS'] ?? '') . ',' . $fixtureEmail);
putenv('EMAIL_OUTBOUND_DISABLED=true');
putenv('HUNTER_API_KEY'); // explicitly absent: the fail-closed path is what we verify
$serverCmd = "php -S 127.0.0.1:{$port} -t \"{$docroot}\"";
$descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
$proc = proc_open($serverCmd, $descriptors, $pipes);
if (!is_resource($proc)) { testFatal("could not start php -S\n"); }
stream_set_blocking($pipes[1], false);
stream_set_blocking($pipes[2], false);
register_shutdown_function(function () use (&$proc, &$pipes) {
    foreach ((array)$pipes as $p) if (is_resource($p)) fclose($p);
    if (is_resource($proc)) { proc_terminate($proc); proc_close($proc); }
});

$base = 'http://127.0.0.1:' . $port . '/api/mcp/server.php';
$ready = false;
for ($i = 0; $i < 40; $i++) {
    $fp = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.3);
    if (is_resource($fp)) { fclose($fp); $ready = true; break; }
    usleep(250000);
}
if (!$ready) { testFatal("server never became ready\n"); }

$rpc = function (string $method, array $params = [], ?string $bearer = null) use ($base) {
    $payload = json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params]);
    $hdrs = "Content-Type: application/json\r\n";
    if ($bearer !== null) $hdrs .= "Authorization: Bearer $bearer\r\n";
    $ctx = stream_context_create(['http' => ['method' => 'POST', 'header' => $hdrs, 'content' => $payload, 'ignore_errors' => true, 'timeout' => 20]]);
    $raw = @file_get_contents($base, false, $ctx);
    $code = 0;
    foreach (($http_response_header ?? []) as $h) if (preg_match('#^HTTP/\S+\s+(\d+)#', $h, $m)) $code = (int)$m[1];
    return ['status' => $code, 'json' => json_decode((string)$raw, true), 'raw' => $raw];
};

// --- assertions -------------------------------------------------------------
$r = $rpc('tools/list');
$t('unauthenticated tools/list refused 401', $r['status'] === 401, 'got ' . $r['status']);

$r = $rpc('initialize', [], $token);
$t('initialize authenticates', $r['status'] === 200 && isset($r['json']['result']['serverInfo']), substr((string)$r['raw'], 0, 80));

$r = $rpc('tools/list', [], $token);
$tools = [];
foreach ((array)($r['json']['result']['tools'] ?? []) as $tool) $tools[$tool['name'] ?? '?'] = $tool;
$expectedHunter = [
    'hunter_get_usage', 'hunter_domain_search', 'hunter_bulk_domain_search', 'hunter_email_finder',
    'hunter_verify_email', 'hunter_bulk_verify_emails', 'hunter_email_count', 'hunter_discover',
    'hunter_company_enrichment', 'hunter_person_enrichment', 'hunter_combined_enrichment',
];
$missing = array_diff($expectedHunter, array_keys($tools));
$t('all 11 hunter tools discoverable', count($missing) === 0, implode(',', $missing));
$t('pre-existing CRM tools still discoverable', isset($tools['search_prospects'], $tools['create_prospect'], $tools['check_eligibility']));
$schemasOk = true;
foreach ($expectedHunter as $n) {
    $s = $tools[$n]['inputSchema'] ?? null;
    if (!is_array($s) || ($s['type'] ?? '') !== 'object' || empty($tools[$n]['description'])) $schemasOk = false;
}
$t('every hunter tool has object schema + description', $schemasOk);
$reqOk = true;
foreach (['hunter_verify_email' => 'email', 'hunter_bulk_verify_emails' => 'emails', 'hunter_bulk_domain_search' => 'domains', 'hunter_company_enrichment' => 'domain'] as $n => $reqField) {
    if (!in_array($reqField, (array)($tools[$n]['inputSchema']['required'] ?? []), true)) $reqOk = false;
}
$t('required fields declared in schemas', $reqOk);

// hunter_get_usage dispatch: no key configured -> clean fail-closed error, not a crash
$r = $rpc('tools/call', ['name' => 'hunter_get_usage', 'arguments' => []], $token);
$errMsg = (string)($r['json']['error']['message'] ?? '');
$t('hunter_get_usage dispatches to hunter tools', strpos($errMsg, 'unknown tool') === false, substr($errMsg, 0, 80));
$t('missing key fails closed with clear message', strpos($errMsg, 'HUNTER_API_KEY') !== false, substr($errMsg, 0, 100));

// unknown tool still rejected
$r = $rpc('tools/call', ['name' => 'hunter_not_a_tool', 'arguments' => []], $token);
$t('unknown hunter-ish names rejected', strpos((string)($r['json']['error']['message'] ?? ''), 'unknown tool') !== false);

echo "\n== mcp server e2e: $pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
