<?php
/**
 * Practice signup end-to-end (real php -S, real endpoints, no browser):
 *   - a US practice can be registered in EVERY supported state/territory
 *   - Canada and Mexico register under their own agreement; Quebec does not
 *   - countries without an agreement get the sample-data demo, and every
 *     active sample case lands in a column the case board actually renders
 *   - demo isolation, the real-case write block, and switching between the
 *     demo and a real practice
 * The region dropdown's client behaviour: tests/signup-region-test.js.
 * Self-provisioned fixtures, removed on exit. No email leaves the process.
 *
 * Usage: php tests/practice-signup-test.php
 */
if (PHP_SAPI !== 'cli') { exit; }
foreach ([
    'EMAIL_OUTBOUND_DISABLED' => 'true',
    // Deterministic agreement configuration, whatever .env says.
    'AGREEMENT_CA_ID' => 'ca_package', 'AGREEMENT_CA_VERSION' => 'v-test', 'AGREEMENT_CA_PARTIAL' => 'ca-package',
    'AGREEMENT_MX_ID' => 'mx_package', 'AGREEMENT_MX_VERSION' => 'v-test', 'AGREEMENT_MX_PARTIAL' => 'mx-package',
] as $k => $v) { putenv("$k=$v"); $_ENV[$k] = $v; }

require_once __DIR__ . '/../api/appConfig.php';
require_once __DIR__ . '/../api/country-onboarding.php';
require_once __DIR__ . '/../api/workflow-stages.php';
require_once __DIR__ . '/test-server-helper.php';

$pass = 0; $fail = 0;
$check = function (string $name, bool $ok, string $detail = '') use (&$pass, &$fail) {
    if ($ok) { $pass++; } else { $fail++; echo "FAIL $name" . ($detail !== '' ? "  [$detail]" : '') . "\n"; }
};

$userIds = [];
register_shutdown_function(function () use ($pdo, &$userIds) {
    if (!$userIds) return;
    $in = implode(',', array_map('intval', $userIds));
    $practiceIds = $pdo->query("SELECT id FROM practices WHERE created_by IN ($in)")->fetchAll(PDO::FETCH_COLUMN);
    $practices = $practiceIds ? implode(',', array_map('intval', $practiceIds)) : '0';
    foreach ([
        "DELETE FROM cases_cache WHERE practice_id IN ($practices)",
        "DELETE FROM demo_generation_runs WHERE practice_id IN ($practices)",
        "DELETE FROM agreement_acceptances WHERE practice_id IN ($practices)",
        "DELETE FROM early_access_requests WHERE user_id IN ($in)",
        "DELETE FROM practice_users WHERE practice_id IN ($practices)",
        "DELETE FROM practices WHERE id IN ($practices)",
        "DELETE FROM users WHERE id IN ($in)",
    ] as $sql) {
        try { $pdo->exec($sql); } catch (Throwable $e) { /* optional table */ }
    }
});

// --- server ---------------------------------------------------------------
$port = allocateTestPort();
$pipes = [];
$log = tempnam(sys_get_temp_dir(), 'signup');
$proc = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", '-t', realpath(__DIR__ . '/..')], [0 => ['pipe', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']], $pipes);
if (!is_resource($proc)) { testFatal("could not start php -S\n"); }
register_shutdown_function(function () use ($proc, $log) { proc_terminate($proc); proc_close($proc); @unlink($log); });
for ($i = 0; $i < 60; $i++) {
    $fp = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.3);
    if (is_resource($fp)) { fclose($fp); break; }
    usleep(200000);
}

/** One signed-in browser-like client with its own cookie jar. */
class SignupClient {
    private $ch; private string $base; public string $csrf = ''; public int $status = 0; public int $userId;
    public function __construct(string $base, array $user) {
        $this->base = $base;
        $this->userId = $user['id'];
        $this->ch = curl_init();
        curl_setopt_array($this->ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEFILE => '', CURLOPT_TIMEOUT => 60]);
        $this->post('/api/auth-email.php', ['action' => 'login', 'email' => $user['email'], 'password' => $user['password']]);
    }
    private function send(string $path): string {
        curl_setopt($this->ch, CURLOPT_URL, $this->base . $path);
        $body = (string)curl_exec($this->ch);
        $this->status = (int)curl_getinfo($this->ch, CURLINFO_RESPONSE_CODE);
        return $body;
    }
    public function get(string $path): string {
        curl_setopt_array($this->ch, [CURLOPT_HTTPGET => true, CURLOPT_HTTPHEADER => []]);
        $html = $this->send($path);
        if (preg_match('/<meta name="csrf-token" content="([^"]+)"/', $html, $m)) { $this->csrf = $m[1]; }
        return $html;
    }
    public function post(string $path, array $data): array {
        curl_setopt_array($this->ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($data),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json', 'X-CSRF-Token: ' . $this->csrf]]);
        return json_decode($this->send($path), true) ?: [];
    }
}
$base = "http://127.0.0.1:$port";
$client = function () use ($pdo, $base, &$userIds): SignupClient {
    $user = createLoginFixtureUser($pdo, 'signup');
    $userIds[] = $user['id'];
    $c = new SignupClient($base, $user);
    $c->get('/baa-acceptance.php');
    return $c;
};
$form = fn(string $country, string $region, string $postal, string $tz, string $locale, array $extra = []): array => $extra + [
    'legalName' => "DentaTrakTest $country $region", 'practiceAddress' => '1 Test Street', 'signerName' => 'Test Signer',
    'signerTitle' => 'Owner', 'authorizedToBind' => true, 'new' => true, 'organizationType' => 'dental_practice',
    'countryCode' => $country, 'stateProvince' => $region, 'postalCode' => $postal, 'timezone' => $tz, 'preferredLocale' => $locale,
];
$practice = function (int $id) use ($pdo): array {
    $s = $pdo->prepare('SELECT * FROM practices WHERE id = ?');
    $s->execute([$id]);
    return $s->fetch(PDO::FETCH_ASSOC) ?: [];
};

// --- every US state and territory -------------------------------------------
$states = array_keys(onboardingRegions('US')['options']);
$check('US region list covers all 50 states', count($states) >= 50, (string)count($states));
$c = $client();
foreach ($states as $state) {
    $r = $c->post('/api/accept-baa.php', $form('US', $state, '30301', 'America/New_York', 'en-US'));
    $row = $practice((int)($r['practice_id'] ?? 0));
    $check("US/$state registers", !empty($r['success']) && ($row['state_province'] ?? '') === $state && ($row['country_code'] ?? '') === 'US'
        && (int)($row['baa_accepted'] ?? 0) === 1, $c->status . ' ' . ($r['message'] ?? ''));
    // One owner registers them all; removing each frees the plan's practice slot.
    foreach (['agreement_acceptances WHERE practice_id', 'practice_users WHERE practice_id', 'practices WHERE id'] as $target) {
        try { $pdo->prepare("DELETE FROM $target = ?")->execute([(int)($row['id'] ?? 0)]); } catch (Throwable $e) { /* optional table */ }
    }
}
$c = $client();
$r = $c->post('/api/accept-baa.php', $form('US', 'AB', '30301', 'America/New_York', 'en-US'));
$check('US still rejects a Canadian province', empty($r['success']) && $c->status === 400, (string)$c->status);

// --- Canada, Mexico ----------------------------------------------------------
$consent = ['consentFlags' => ['privacy_acknowledged' => true]];
foreach ([
    ['CA', 'ON', 'M5V 3L9', 'America/Toronto', 'en-CA', $consent],
    ['MX', 'JAL', '44100', 'America/Mexico_City', 'es-MX', ['consentFlags' => ['privacy_acknowledged' => true, 'sensitive_declared' => true]]],
] as [$country, $region, $postal, $tz, $locale, $extra]) {
    $c = $client();
    $r = $c->post('/api/accept-baa.php', $form($country, $region, $postal, $tz, $locale, $extra));
    $row = $practice((int)($r['practice_id'] ?? 0));
    $check("$country/$region registers under its own agreement", !empty($r['success']) && ($row['country_code'] ?? '') === $country
        && ($row['state_province'] ?? '') === $region && ($row['agreement_type'] ?? '') !== 'us_baa', $c->status . ' ' . ($r['message'] ?? ''));
    $c = $client();
    $r = $c->post('/api/accept-baa.php', $form($country, $region, $postal, $tz, $locale));
    $check("$country registration without consent is refused", empty($r['success']), (string)$c->status);
}
$c = $client();
$r = $c->post('/api/accept-baa.php', $form('CA', 'QC', 'H2X 1Y4', 'America/Toronto', 'en-CA', $consent));
$check('Quebec stays unavailable for self-service', empty($r['success']) && $c->status === 409, (string)$c->status);

// --- sample-data demo -------------------------------------------------------
$demo = $client();
$r = $demo->post('/api/early-access.php', $form('FR', 'Paris', '75001', 'Europe/Paris', 'en-US', ['wantDemo' => true]));
$demoId = (int)($r['demo_practice_id'] ?? 0);
$check('demo is created', !empty($r['demo_created']) && $demoId > 0, $demo->status . ' ' . ($r['message'] ?? ''));
$row = $practice($demoId);
$check('demo is flagged and has no agreement', (int)($row['is_demo'] ?? 0) === 1 && (int)($row['baa_accepted'] ?? 1) === 0);

$board = $demo->get('/main.php');
preg_match_all('/class="kanban-column[^"]*"[^>]*data-status="([^"]+)"/', $board, $m);
$columns = array_map('html_entity_decode', $m[1]);
$check('board renders its workflow columns', count($columns) === count(getWorkflowStageOrder()), implode('|', $columns));
$cases = json_decode($demo->get('/api/list-cases.php'), true)['cases'] ?? [];
$statuses = array_column($cases, 'status');
$check('demo lists its 8 active cases', count($cases) === 8, (string)count($cases));
$check('every active sample case has a board column', $statuses && !array_diff($statuses, $columns), implode('|', array_unique($statuses)));
$check('sample cases span every stage before the last', count(array_unique($statuses)) === count($columns) - 1, implode('|', array_unique($statuses)));
$archived = $pdo->prepare('SELECT status, COUNT(*) n FROM cases_cache WHERE practice_id = ? AND archived = 1 GROUP BY status');
$archived->execute([$demoId]);
$check('archived sample cases are in the final stage', $archived->fetchAll(PDO::FETCH_KEY_PAIR) == [array_key_last(getWorkflowStageOrder()) => 4]);

$demo->post('/api/create-case.php', ['patientFirstName' => 'Real', 'patientLastName' => 'Patient']);
$check('demo refuses real case creation', $demo->status === 403, (string)$demo->status);

// --- isolation and switching ------------------------------------------------
$other = $client();
$other->post('/api/accept-baa.php', $form('US', 'GA', '30301', 'America/New_York', 'en-US'));
$other->get('/practice-setup.php');
$r = $other->post('/api/select-practice.php', ['practice_id' => $demoId, 'remember_preference' => false]);
$check('another user cannot enter the demo', $other->status === 403 && empty($r['success']), (string)$other->status);
$check('another practice sees no demo cases', (json_decode($other->get('/api/list-cases.php'), true)['cases'] ?? null) === []);

$real = (int)$pdo->query("SELECT id FROM practices WHERE created_by = {$other->userId} ORDER BY id DESC LIMIT 1")->fetchColumn();
$pdo->prepare("INSERT INTO practice_users (practice_id, user_id, role, is_owner) VALUES (?, ?, 'user', 0)")->execute([$real, $demo->userId]);
$chooser = $demo->get('/practice-setup.php');
$check('chooser offers both practices', strpos($chooser, 'value="' . $demoId . '"') !== false && strpos($chooser, 'value="' . $real . '"') !== false);
$demo->post('/api/select-practice.php', ['practice_id' => $real, 'remember_preference' => false]);
$check('switching to the real practice leaves the demo cases behind', $demo->status === 200 && (json_decode($demo->get('/api/list-cases.php'), true)['cases'] ?? null) === [], (string)$demo->status);
$demo->get('/practice-setup.php');
$demo->post('/api/select-practice.php', ['practice_id' => $demoId, 'remember_preference' => false]);
$check('switching back restores the 8 demo cases', count(json_decode($demo->get('/api/list-cases.php'), true)['cases'] ?? []) === 8);

echo "$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
