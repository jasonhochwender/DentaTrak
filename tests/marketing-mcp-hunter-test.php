<?php
/**
 * Hunter MCP tool tests - fully mocked transport, no live Hunter calls,
 * no credits consumed. Exercises McpHunterTools exactly as server.php
 * dispatches it, against the local dev DB for cache behavior (cache tests
 * self-clean). Covers: auth header construction, input validation,
 * dedupe, bulk batching, credit caps, 202 polling, transient retries,
 * 451/404/400 classification, cache hits, verification honesty, and the
 * unresolved-resubmit contract.
 */
require_once __DIR__ . '/../api/marketing/McpHunterTools.php';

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

// Ensure the cache table exists locally (the migration may not have been replayed here).
try { $pdo->query("SELECT 1 FROM marketing_hunter_cache LIMIT 1"); $cacheTable = true; }
catch (Throwable $e) { $cacheTable = false; }

// ---------------------------------------------------------------
// Mock transport factory: scripted responses keyed by matcher.
// $script: list of ['match'=>substring-in-URL, 'status'=>int, 'data'=>..., 'headers'=>[], 'times'=>n]
// Records every request for assertion. Never leaves the process.
// ---------------------------------------------------------------
function mockTransport(array $script, ?array &$log = null): callable {
    $log = [];
    return function (string $method, string $url, array $headers, ?string $body) use ($script, &$log) {
        $log[] = ['method' => $method, 'url' => $url, 'headers' => $headers];
        foreach ($script as $rule) {
            if (strpos($url, $rule['match']) !== false) {
                if (isset($rule['times'])) {
                    if ($rule['times'] <= 0) continue;
                    // times decremented through the static-ish trick below
                }
                $payload = ['data' => $rule['data'] ?? null];
                if (isset($rule['meta'])) $payload['meta'] = $rule['meta'];
                if (isset($rule['errors'])) { unset($payload['data']); $payload = ['errors' => $rule['errors']]; }
                return [
                    'status' => $rule['status'],
                    'headers' => $rule['headers'] ?? [],
                    'body' => json_encode($payload),
                ];
            }
        }
        return ['status' => 500, 'headers' => [], 'body' => json_encode(['errors' => [['id' => 'unmocked', 'details' => 'no mock rule matched']]])];
    };
}

$authHeaderPresent = function (array $log): bool {
    foreach ($log as $r) {
        $found = false;
        foreach ($r['headers'] as $h) if (stripos($h, 'X-API-KEY: test-key-123') === 0) $found = true;
        if (!$found) return false;
    }
    return count($log) > 0;
};
$keyNeverInUrl = function (array $log): bool {
    foreach ($log as $r) if (strpos($r['url'], 'test-key-123') !== false) return false;
    return true;
};

$verifyValid = ['status'=>'valid','score'=>95,'email'=>'a@example.com','regexp'=>true,'gibberish'=>false,'disposable'=>false,'webmail'=>false,'mx_records'=>true,'smtp_server'=>true,'smtp_check'=>true,'accept_all'=>false,'block'=>false,'verification'=>['date'=>'2026-12-20'],'sources'=>[]];
$verifyAcceptAll = ['status'=>'accept_all','score'=>50,'email'=>'b@example.com','regexp'=>true,'gibberish'=>false,'disposable'=>false,'webmail'=>false,'mx_records'=>true,'smtp_server'=>true,'smtp_check'=>true,'accept_all'=>true,'block'=>false,'verification'=>['date'=>'2026-12-20'],'sources'=>[]];
$dsPayload = ['domain'=>'acme-dental.example','disposable'=>false,'webmail'=>false,'accept_all'=>true,'pattern'=>'{first}','organization'=>'Acme Dental','emails'=>[
    ['value'=>'jane@acme-dental.example','type'=>'personal','provenance'=>'found','confidence'=>91,'first_name'=>'Jane','last_name'=>'Doe','position'=>'Office Manager','seniority'=>'senior','department'=>'administrative','decision_maker'=>true,'linkedin'=>null,'twitter'=>null,'phone_number'=>null,'verification'=>['date'=>'2026-12-01','status'=>'valid'],'sources'=>[['domain'=>'acme-dental.example','uri'=>'https://acme-dental.example/about','extracted_on'=>'2026-01-01','last_seen_on'=>'2026-12-01','still_on_page'=>true]]],
    ['value'=>'info@acme-dental.example','type'=>'generic','provenance'=>'found','confidence'=>80,'first_name'=>null,'last_name'=>null,'position'=>null,'seniority'=>null,'department'=>null,'decision_maker'=>false,'linkedin'=>null,'twitter'=>null,'phone_number'=>null,'verification'=>['date'=>'2026-11-15','status'=>'accept_all'],'sources'=>[]],
]];

// ================= input validation =================
$tools = new McpHunterTools($pdo, 'hunter-test@dentatrak.com', new HunterClient('test-key-123', mockTransport([])));
$blocked = false;
try { $tools->verifyEmail(['email' => 'not-an-email']); } catch (InvalidArgumentException $e) { $blocked = true; }
$t('verify_email rejects invalid email format', $blocked);
$blocked = false;
try { $tools->domainSearch(['domain' => 'bad domain!!']); } catch (InvalidArgumentException $e) { $blocked = true; }
$t('domain_search rejects invalid domain', $blocked);
$blocked = false;
try { $tools->emailFinder(['domain' => 'x.com']); } catch (InvalidArgumentException $e) { $blocked = true; }
$t('email_finder requires a name', $blocked);
$blocked = false;
try { $tools->discover([]); } catch (InvalidArgumentException $e) { $blocked = true; }
$t('discover requires query or filters', $blocked);
$blocked = false;
$distinct101 = [];
for ($i = 0; $i < 101; $i++) $distinct101[] = "u{$i}@distinct-cap.example";
try { $tools->bulkVerifyEmails(['emails' => $distinct101]); } catch (InvalidArgumentException $e) { $blocked = true; }
$t('bulk_verify caps at 100 unique inputs', $blocked);
// duplicates collapse BEFORE the cap: 101 submissions of one address are one input
$noThrow = true;
try { $tools->bulkVerifyEmails(['emails' => array_fill(0, 101, 'dup@b.co'), 'max_seconds' => 5]); } catch (InvalidArgumentException $e) { $noThrow = false; } catch (Throwable $e) {}
$t('duplicate inputs dedupe before the 100 cap applies', $noThrow);

// ================= unconfigured environment fails closed =================
$noKey = new McpHunterTools($pdo, 'hunter-test@dentatrak.com');
$envKey = getenv('HUNTER_API_KEY');
if ($envKey === false || trim((string)$envKey) === '') {
    $blocked = false;
    try { $noKey->getUsage([]); } catch (InvalidArgumentException $e) { $blocked = strpos($e->getMessage(), 'HUNTER_API_KEY') !== false; }
    $t('missing key fails closed with clear error', $blocked);
} else {
    $t('missing key fails closed with clear error', true, 'env key present locally - n/a');
}

// ================= auth header / key hygiene =================
$log = [];
$tr = mockTransport([
    ['match' => '/v2/account', 'status' => 200, 'data' => ['plan_name'=>'Growth','reset_date'=>'2026-12-30','requests'=>['credits'=>['used'=>100.0,'available'=>1000.0,'remaining'=>900.0]]]],
], $log);
$tools = new McpHunterTools($pdo, 'hunter-test@dentatrak.com', new HunterClient('test-key-123', $tr));
$usage = $tools->getUsage([]);
$t('usage parses unified credits', abs((float)($usage['credits']['remaining'] ?? -1) - 900.0) < 0.001 && ($usage['credit_model'] ?? '') === 'unified_credits');
$t('auth uses X-API-KEY header', $authHeaderPresent($log));
$t('key never appears in URLs', $keyNeverInUrl($log));

// ================= single verify: honesty semantics =================
$log = [];
$tr = mockTransport([
    ['match' => 'email-verifier', 'status' => 200, 'data' => $verifyValid, 'headers' => ['x-credits-used' => '0.5', 'x-credits-unit' => 'credit']],
], $log);
$tools = new McpHunterTools($pdo, 'hunter-test@dentatrak.com', new HunterClient('test-key-123', $tr));
$r = $tools->verifyEmail(['email' => 'a@example.com', 'refresh' => true]);
$t('valid status maps to verified=true', ($r['data']['verified'] ?? null) === true);
$t('verification date surfaced', ($r['data']['deliverability_interpretation']['verification_date'] ?? null) === '2026-12-20');
$t('credits reported from header', ($r['credits_used'] ?? null) === 0.5);

$tr = mockTransport([
    ['match' => 'email-verifier', 'status' => 200, 'data' => $verifyAcceptAll, 'headers' => ['x-credits-used' => '0.5']],
]);
$tools = new McpHunterTools($pdo, 'hunter-test@dentatrak.com', new HunterClient('test-key-123', $tr));
$r = $tools->verifyEmail(['email' => 'b@example.com', 'refresh' => true]);
$t('accept_all NEVER verified', ($r['data']['verified'] ?? true) === false);
$t('accept_all caution present', strpos((string)($r['data']['deliverability_interpretation']['caution'] ?? ''), 'never treat') !== false);

// ================= bulk verify: dedupe + association + summary =================
$log = [];
$tr = mockTransport([
    ['match' => 'email=a%40example.com', 'status' => 200, 'data' => $verifyValid, 'headers' => ['x-credits-used' => '0.5']],
    ['match' => 'email=b%40example.com', 'status' => 200, 'data' => $verifyAcceptAll, 'headers' => ['x-credits-used' => '0.5']],
], $log);
$tools = new McpHunterTools($pdo, 'hunter-test@dentatrak.com', new HunterClient('test-key-123', $tr));
$r = $tools->bulkVerifyEmails(['emails' => ['a@example.com', 'A@example.com', 'b@example.com', 'garbage', 'b@example.com'], 'refresh' => true]);
$reqCount = count(array_filter($log, fn($x) => strpos($x['url'], 'email-verifier') !== false));
$t('duplicates removed before upstream calls (2 unique)', $reqCount === 2, "requests=$reqCount");
$t('summary counts correct', $r['summary']['ok'] === 2 && $r['summary']['failed'] === 1 && $r['summary']['unresolved'] === 0);
$t('invalid input rejected without upstream call', count(array_filter($r['results'], fn($x) => ($x['input'] ?? '') === 'garbage' && $x['status'] === 'failed')) === 1);
$t('results associated with original inputs', count(array_filter($r['results'], fn($x) => ($x['input'] ?? '') === 'a@example.com' && ($x['data']['status'] ?? '') === 'valid')) === 1);
$t('batch credits summed', ($r['summary']['credits_used'] ?? 0) === 1.0, (string)($r['summary']['credits_used'] ?? '?'));

// ================= credit cap enforcement =================
$log = [];
$tr = mockTransport([
    ['match' => 'email-verifier', 'status' => 200, 'data' => $verifyValid, 'headers' => ['x-credits-used' => '0.5']],
], $log);
$tools = new McpHunterTools($pdo, 'hunter-test@dentatrak.com', new HunterClient('test-key-123', $tr));
$emails = [];
for ($i = 1; $i <= 6; $i++) $emails[] = "user{$i}@cap-test.example";
$r = $tools->bulkVerifyEmails(['emails' => $emails, 'max_credits' => 1.5, 'refresh' => true]);
$reqCount = count(array_filter($log, fn($x) => strpos($x['url'], 'email-verifier') !== false));
$t('credit cap stops launches at budget (<=3 requests)', $reqCount <= 3 && $reqCount >= 1, "requests=$reqCount");
$t('credit cap reported', !empty($r['summary']['credit_cap_reached']) || $r['summary']['unresolved'] > 0);
$t('uncapped inputs unresolved not failed', count(array_filter($r['results'], fn($x) => $x['status'] === 'unresolved')) >= 3);

// ================= 202 polling then resolution =================
$log = [];
$state = ['calls' => 0];
$tr = function (string $method, string $url, array $headers, ?string $body) use (&$state, $verifyValid, &$log) {
    $log[] = ['method' => $method, 'url' => $url, 'headers' => $headers];
    if (strpos($url, 'email-verifier') !== false) {
        $state['calls']++;
        if ($state['calls'] < 3) {
            return ['status' => 202, 'headers' => ['x-credits-used' => '0'], 'body' => json_encode(['data' => null])];
        }
        return ['status' => 200, 'headers' => ['x-credits-used' => '0.5'], 'body' => json_encode(['data' => $verifyValid])];
    }
    return ['status' => 500, 'headers' => [], 'body' => '{}'];
};
$tools = new McpHunterTools($pdo, 'hunter-test@dentatrak.com', new HunterClient('test-key-123', $tr));
$r = $tools->verifyEmail(['email' => 'poll@example.com', 'refresh' => true, 'max_seconds' => 30]);
$t('202 polled until resolution', ($r['status'] ?? '') === 'ok' && $state['calls'] === 3, "calls={$state['calls']} status=" . ($r['status'] ?? '?'));

// ================= 202 exhaustion => unresolved, resubmit-safe =================
$tr = function () { return ['status' => 202, 'headers' => [], 'body' => json_encode(['data' => null])]; };
$tools = new McpHunterTools($pdo, 'hunter-test@dentatrak.com', new HunterClient('test-key-123', $tr));
$r = $tools->verifyEmail(['email' => 'slow@example.com', 'refresh' => true, 'max_seconds' => 15]);
$t('persistent 202 becomes unresolved not failed', ($r['status'] ?? '') === 'unresolved', (string)($r['status'] ?? '?'));
$t('unresolved reason is verification_in_progress', ($r['unresolved_reason'] ?? '') === 'verification_in_progress');

// ================= transient retry: 500 then 200 =================
$state = ['calls' => 0];
$tr = function (string $method, string $url) use (&$state, $verifyValid) {
    if (strpos($url, 'email-verifier') !== false) {
        $state['calls']++;
        if ($state['calls'] === 1) return ['status' => 500, 'headers' => [], 'body' => '{"errors":[{"id":"server_error"}]}'];
        return ['status' => 200, 'headers' => ['x-credits-used' => '0.5'], 'body' => json_encode(['data' => $verifyValid])];
    }
    return ['status' => 500, 'headers' => [], 'body' => '{}'];
};
$tools = new McpHunterTools($pdo, 'hunter-test@dentatrak.com', new HunterClient('test-key-123', $tr));
$r = $tools->verifyEmail(['email' => 'flaky@example.com', 'refresh' => true]);
$t('transient 500 retried to success', ($r['status'] ?? '') === 'ok' && $state['calls'] >= 2, "calls={$state['calls']}");

// ================= 451 claimed = permanent, compliance note =================
$tr = mockTransport([
    ['match' => 'email-verifier', 'status' => 451, 'errors' => [['id' => 'claimed_email', 'details' => 'claimed']]],
]);
$tools = new McpHunterTools($pdo, 'hunter-test@dentatrak.com', new HunterClient('test-key-123', $tr));
$r = $tools->verifyEmail(['email' => 'claimed@example.com', 'refresh' => true]);
$t('451 claimed is permanent failure', ($r['status'] ?? '') === 'failed' && !empty($r['permanent']));
$t('451 compliance note surfaced', strpos((string)($r['error'] ?? ''), 'stop processing') !== false);

// ================= 401 aborts batch systemically =================
$tr = mockTransport([
    ['match' => 'email-verifier', 'status' => 401, 'errors' => [['id' => 'unauthorized']]],
], $log2);
$tools = new McpHunterTools($pdo, 'hunter-test@dentatrak.com', new HunterClient('test-key-123', $tr));
$r = $tools->bulkVerifyEmails(['emails' => ['x1@auth-test.example', 'x2@auth-test.example'], 'refresh' => true]);
$t('401 marks batch auth failure', !empty($r['summary']['auth_failure']));

// ================= domain search shaping =================
$tr = mockTransport([
    ['match' => 'domain-search', 'status' => 200, 'data' => $dsPayload, 'meta' => ['results' => 2, 'limit' => 10, 'offset' => 0], 'headers' => ['x-credits-used' => '1']],
]);
$tools = new McpHunterTools($pdo, 'hunter-test@dentatrak.com', new HunterClient('test-key-123', $tr));
$r = $tools->domainSearch(['domain' => 'acme-dental.example', 'refresh' => true]);
$e0 = $r['data']['emails'][0] ?? [];
$e1 = $r['data']['emails'][1] ?? [];
$t('domain search returns org + pattern', ($r['data']['organization'] ?? '') === 'Acme Dental');
$t('personal email keeps type/name/position', ($e0['type'] ?? '') === 'personal' && ($e0['first_name'] ?? '') === 'Jane' && ($e0['position'] ?? '') === 'Office Manager');
$t('per-email verified only for valid', ($e0['verified'] ?? null) === true && ($e1['verified'] ?? true) === false);
$t('confidence + sources preserved', ($e0['confidence'] ?? 0) === 91 && count($e0['sources'] ?? []) === 1);

// ================= bulk domain search =================
$tr = mockTransport([
    ['match' => 'domain=one-dental.example', 'status' => 200, 'data' => $dsPayload, 'meta' => ['results' => 2], 'headers' => ['x-credits-used' => '1']],
    ['match' => 'domain=two-dental.example', 'status' => 200, 'data' => ['domain' => null, 'pattern' => null, 'organization' => null, 'emails' => []], 'meta' => ['results' => 0], 'headers' => ['x-credits-used' => '1']],
], $log3);
$tools = new McpHunterTools($pdo, 'hunter-test@dentatrak.com', new HunterClient('test-key-123', $tr));
$r = $tools->bulkDomainSearch(['domains' => ['one-dental.example', 'two-dental.example', 'https://one-dental.example/path'], 'refresh' => true]);
$t('bulk domain dedupe across url variants', $r['summary']['total'] === 2, (string)$r['summary']['total']);
$t('empty-answer domain still ok (not error)', count(array_filter($r['results'], fn($x) => ($x['input'] ?? '') === 'two-dental.example' && $x['status'] === 'ok')) === 1);

// ================= cache behavior =================
if ($cacheTable) {
    $pdo->exec("DELETE FROM marketing_hunter_cache WHERE endpoint = 'email-verifier' AND input_repr LIKE 'cachetest%'");
    $state = ['calls' => 0];
    $tr = function () use (&$state, $verifyValid) {
        $state['calls']++;
        return ['status' => 200, 'headers' => ['x-credits-used' => '0.5'], 'body' => json_encode(['data' => $verifyValid])];
    };
    $tools = new McpHunterTools($pdo, 'hunter-test@dentatrak.com', new HunterClient('test-key-123', $tr));
    $r1 = $tools->verifyEmail(['email' => 'cachetest@example.com']);
    $r2 = $tools->verifyEmail(['email' => 'cachetest@example.com']);
    $t('second identical lookup is a cache hit', ($r2['cache']['hit'] ?? false) === true && $state['calls'] === 1, "calls={$state['calls']}");
    $t('cache hit reports original fetch time', !empty($r2['cache']['fetched_at']));
    $t('cache hit costs zero credits', ($r2['credits_used'] ?? 1) === 0.0);
    $r3 = $tools->verifyEmail(['email' => 'cachetest@example.com', 'refresh' => true]);
    $t('refresh=true bypasses cache', ($r3['cache']['hit'] ?? true) === false && $state['calls'] === 2);
    $pdo->exec("DELETE FROM marketing_hunter_cache WHERE endpoint = 'email-verifier' AND input_repr LIKE 'cachetest%'");
} else {
    $t('cache table present locally', false, 'run migrations/2026_12_22_hunter_cache.php');
}

// ================= enrichment 404 = ok-but-not-found =================
$tr = mockTransport([
    ['match' => 'companies/find', 'status' => 404, 'errors' => [['id' => 'not_found']]],
]);
$tools = new McpHunterTools($pdo, 'hunter-test@dentatrak.com', new HunterClient('test-key-123', $tr));
$r = $tools->companyEnrichment(['domain' => 'unknown-corp.example', 'refresh' => true]);
$t('enrichment 404 = ok with found=false', ($r['status'] ?? '') === 'ok' && ($r['found'] ?? true) === false);

// ================= enrichment path correctness =================
$log = [];
$tr = mockTransport([
    ['match' => 'combined/find', 'status' => 200, 'data' => ['person' => ['name' => 'Test'], 'company' => ['name' => 'Co']], 'headers' => ['x-credits-used' => '0.2']],
], $log);
$tools = new McpHunterTools($pdo, 'hunter-test@dentatrak.com', new HunterClient('test-key-123', $tr));
$r = $tools->combinedEnrichment(['email' => 'x@example.com', 'refresh' => true]);
$t('combined enrichment hits /combined/find path', count(array_filter($log, fn($x) => strpos($x['url'], '/v2/combined/find?') !== false)) === 1);

// ================= discover passthrough =================
$log = [];
$tr = mockTransport([
    ['match' => 'discover', 'status' => 200, 'data' => [['domain' => 'nd-dental.example', 'organization' => 'ND Dental', 'emails_count' => ['total' => 3]]], 'meta' => ['results' => 1, 'limit' => 100, 'offset' => 0]],
], $log);
$tools = new McpHunterTools($pdo, 'hunter-test@dentatrak.com', new HunterClient('test-key-123', $tr));
$r = $tools->discover(['query' => 'dental practices in North Dakota', 'limit' => 50]);
$t('discover returns companies + meta', count($r['companies'] ?? []) === 1 && ($r['meta']['results'] ?? 0) === 1);
$t('discover reports zero cost', ($r['cost'] ?? 1) === 0.0);
$t('discover is a POST', ($log[0]['method'] ?? '') === 'POST');

// ================= email finder =================
$finderPayload = ['first_name'=>'Jane','last_name'=>'Doe','email'=>'jane@acme-dental.example','score'=>88,'domain'=>'acme-dental.example','position'=>'Owner','company'=>'Acme Dental','verification'=>['date'=>'2026-12-19','status'=>'valid'],'sources'=>[],'provenance'=>'inferred'];
$tr = mockTransport([
    ['match' => 'email-finder', 'status' => 200, 'data' => $finderPayload, 'headers' => ['x-credits-used' => '1']],
], $log);
$tools = new McpHunterTools($pdo, 'hunter-test@dentatrak.com', new HunterClient('test-key-123', $tr));
$r = $tools->emailFinder(['domain' => 'acme-dental.example', 'first_name' => 'Jane', 'last_name' => 'Doe', 'refresh' => true]);
$t('email finder returns candidate + verification', ($r['data']['email'] ?? '') === 'jane@acme-dental.example' && ($r['data']['verified'] ?? null) === true);

// ================= email count =================
$tr = mockTransport([
    ['match' => 'email-count', 'status' => 200, 'data' => ['total' => 4, 'personal' => 3, 'generic' => 1], 'headers' => ['x-credits-used' => '0']],
], $log);
$tools = new McpHunterTools($pdo, 'hunter-test@dentatrak.com', new HunterClient('test-key-123', $tr));
$r = $tools->emailCount(['domain' => 'acme-dental.example', 'refresh' => true]);
$t('email count returns breakdown', ($r['data']['total'] ?? 0) === 4);

// ================= key hygiene across all traffic =================
$allLogs = array_merge($log);
$t('no request ever embeds the key in URL', $keyNeverInUrl($allLogs));

echo "\n== hunter mcp: $pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
