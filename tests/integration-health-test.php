<?php
/**
 * Integration reliability tests (Dec 2026 OD subscription-outage hardening).
 *
 * Covers:
 *  - remote subscription classification (stopped / degraded / healthy /
 *    stale FailureReason history)
 *  - aggregate health model (primary vs secondary watch masking,
 *    unavailable threshold, disconnected/disabled/unknown)
 *  - adapter classification of transient OD HTTP 400s vs terminal 400s
 *  - alert dedup/cooldown/recovery lifecycle
 *  - authorized repair (remote verify, no duplicate subscriptions,
 *    callback preserved, verify-before-success, cooldown)
 *  - manual-case reconciliation holds (confident match, ambiguous match,
 *    different-patient disqualification, practice isolation)
 *  - monitoring read-only contract (health checks only ever GET)
 *
 * Pure sections run with no database. DB sections follow the established
 * convention: local development database on port 3308 with self-cleaning
 * fixtures under a synthetic provider; they SKIP gracefully when the dev
 * DB is unavailable.
 */

if (PHP_SAPI !== 'cli') {
    exit;
}

require_once __DIR__ . '/../api/appConfig.php';
require_once __DIR__ . '/../api/integrations/IntegrationManager.php';
require_once __DIR__ . '/../api/integrations/IntegrationEvents.php';
require_once __DIR__ . '/../api/integrations/IntegrationHealth.php';
require_once __DIR__ . '/../api/integrations/IntegrationAlerts.php';
require_once __DIR__ . '/../api/integrations/SyncEngine.php';
require_once __DIR__ . '/../api/integrations/CanonicalCase.php';
require_once __DIR__ . '/../api/integrations/adapters/OpenDentalAdapter.php';

$passed = 0;
$failed = 0;
$skipped = 0;

function ok(string $name, bool $cond, ?string $detail = null): void {
    global $passed, $failed;
    if ($cond) { $passed++; echo "PASS: {$name}\n"; }
    else { $failed++; echo "FAIL: {$name}" . ($detail ? " ({$detail})" : "") . "\n"; }
}
function skip(string $name, string $reason): void {
    global $skipped;
    $skipped++;
    echo "SKIP: {$name} ({$reason})\n";
}

// =====================================================================
// PART A - pure unit tests (no database, no network)
// =====================================================================

// --- A1: remote subscription classification ---

$healthyRemote = [
    'SubscriptionNum' => 1, 'WatchTable' => 'LabCase',
    'DateTimeStart' => '2026-12-08 10:00:00', 'DateTimeStop' => '0001-01-01 00:00:00',
    'FailureReason' => '', 'SubsequentFailures' => 0,
];
$ev = IntegrationHealth::evaluateRemoteSubscription($healthyRemote);
ok('active subscription evaluates healthy', $ev['status'] === 'healthy' && $ev['stopped'] === false);

$staleRemote = $healthyRemote;
$staleRemote['FailureReason'] = 'Subscription Stopped Automatically: HTTP Response: Forbidden - Forbidden. Stopping subscription.';
$ev = IntegrationHealth::evaluateRemoteSubscription($staleRemote);
ok('stale FailureReason on active subscription is NOT a failure',
    $ev['status'] === 'healthy' && $ev['current_failure'] === null,
    'stale historical message must not report a current failure');

$stoppedRemote = $healthyRemote;
$stoppedRemote['DateTimeStop'] = '2026-12-04 13:35:13';
$stoppedRemote['FailureReason'] = 'Subscription Stopped Automatically: HTTP Response: Forbidden';
$ev = IntegrationHealth::evaluateRemoteSubscription($stoppedRemote);
ok('remotely stopped subscription evaluates stopped',
    $ev['status'] === 'stopped' && $ev['stopped'] === true && $ev['current_failure'] !== null);

$degradedRemote = $healthyRemote;
$degradedRemote['SubsequentFailures'] = 2;
$ev = IntegrationHealth::evaluateRemoteSubscription($degradedRemote);
ok('consecutive failures evaluate degraded (not stopped)',
    $ev['status'] === 'degraded' && $ev['stopped'] === false);

$emptyStop = $healthyRemote;
$emptyStop['DateTimeStop'] = '';
$ev = IntegrationHealth::evaluateRemoteSubscription($emptyStop);
ok('empty DateTimeStop is not stopped', $ev['status'] === 'healthy');

// --- A2: aggregate status model ---

$conn = ['status' => 'active', 'sync_enabled' => 1];
$sub  = ['enabled' => true, 'subscription_num' => 1, 'watch_table' => 'LabCase',
         'deleted_subscription_num' => 2];

$s = IntegrationHealth::aggregateStatus($conn, $sub, [
    ['subscription_num' => 1, 'watch_table' => 'LabCase', 'status' => 'healthy'],
    ['subscription_num' => 2, 'watch_table' => 'LabCaseDeleted', 'status' => 'healthy'],
], []);
ok('all watches healthy -> healthy', $s === IntegrationHealth::STATUS_HEALTHY);

// The Dec 2026 masking bug: a healthy delete-watch must NOT hide a stopped
// primary watch.
$s = IntegrationHealth::aggregateStatus($conn, $sub, [
    ['subscription_num' => 1, 'watch_table' => 'LabCase', 'status' => 'stopped'],
    ['subscription_num' => 2, 'watch_table' => 'LabCaseDeleted', 'status' => 'healthy'],
], []);
ok('stopped primary + healthy secondary -> stopped (no masking)',
    $s === IntegrationHealth::STATUS_STOPPED);

$s = IntegrationHealth::aggregateStatus($conn, $sub, [
    ['subscription_num' => 1, 'watch_table' => 'LabCase', 'status' => 'healthy'],
    ['subscription_num' => 2, 'watch_table' => 'LabCaseDeleted', 'status' => 'stopped'],
], []);
ok('healthy primary + stopped secondary -> degraded',
    $s === IntegrationHealth::STATUS_DEGRADED);

$s = IntegrationHealth::aggregateStatus($conn, $sub, [
    ['subscription_num' => 1, 'watch_table' => 'LabCase', 'status' => 'degraded'],
], []);
ok('degraded watch -> degraded', $s === IntegrationHealth::STATUS_DEGRADED);

$s = IntegrationHealth::aggregateStatus($conn, $sub, [
    ['subscription_num' => 1, 'watch_table' => 'LabCase', 'status' => 'healthy'],
], ['consecutive_failures' => IntegrationHealth::UNAVAILABLE_THRESHOLD]);
ok('repeated check failures -> unavailable',
    $s === IntegrationHealth::STATUS_UNAVAILABLE);

$s = IntegrationHealth::aggregateStatus($conn, $sub, [
    ['subscription_num' => 1, 'watch_table' => 'LabCase', 'status' => 'stopped'],
], ['consecutive_failures' => IntegrationHealth::UNAVAILABLE_THRESHOLD]);
ok('unavailable check wins over stored stopped (state unknowable)',
    $s === IntegrationHealth::STATUS_UNAVAILABLE);

$s = IntegrationHealth::aggregateStatus($conn, $sub, [], []);
ok('never checked -> unknown', $s === IntegrationHealth::STATUS_UNKNOWN);

$s = IntegrationHealth::aggregateStatus($conn, ['enabled' => false], [], []);
ok('locally disabled subscription -> disabled', $s === IntegrationHealth::STATUS_DISABLED);

$s = IntegrationHealth::aggregateStatus(['status' => 'disabled'], $sub, [], []);
ok('disabled connection -> disabled', $s === IntegrationHealth::STATUS_DISABLED);

$s = IntegrationHealth::aggregateStatus(['status' => 'error'], $sub, [], []);
ok('error connection -> disconnected', $s === IntegrationHealth::STATUS_DISCONNECTED);

$s = IntegrationHealth::aggregateStatus($conn, null, [], []);
ok('no subscription config -> unknown', $s === IntegrationHealth::STATUS_UNKNOWN);

// --- A3: adapter transient-400 classification ---

$calls = [];
$makeAdapter = function (int $code, string $body) use (&$calls) {
    $transport = function ($method, $url, $headers, $bodyOut) use (&$calls, $code, $body) {
        $calls[] = ['method' => $method, 'url' => $url];
        return ['code' => $code, 'body' => $body, 'headers' => []];
    };
    return new OpenDentalAdapter($transport);
};

// The incident's transient upstream failure: generic "unexpected error"
// masked as HTTP 400 must be retryable (server_error category).
$adapter = $makeAdapter(400, json_encode('An unexpected error occurred while processing your request.'));
try {
    $ref = new ReflectionClass($adapter);
    $m = $ref->getMethod('request');
    $m->setAccessible(true);
    $m->invoke($adapter, 'GET', '/labcases/1', ['customer_key' => 'x'], []);
    ok('generic upstream 400 throws', false, 'no exception');
} catch (OpenDentalApiException $e) {
    ok('generic upstream 400 -> server_error (retryable)', $e->category === 'server_error');
}

// Real validation 400 stays terminal.
$adapter = $makeAdapter(400, json_encode('LabCaseNum must be a positive integer.'));
try {
    $ref = new ReflectionClass($adapter);
    $m = $ref->getMethod('request');
    $m->setAccessible(true);
    $m->invoke($adapter, 'GET', '/labcases/1', ['customer_key' => 'x'], []);
    ok('validation 400 throws', false, 'no exception');
} catch (OpenDentalApiException $e) {
    ok('validation 400 -> bad_request (terminal)', $e->category === 'bad_request');
}

// =====================================================================
// PART B - DB-backed tests (skip when dev DB unavailable)
// =====================================================================

/** @var PDO|null $pdo */
$haveDb = isset($pdo) && $pdo instanceof PDO;
if ($haveDb) {
    try {
        $pdo->query('SELECT 1 FROM integration_connections LIMIT 1');
    } catch (Throwable $e) {
        $haveDb = false;
    }
}
if (!$haveDb) {
    skip('DB-backed suite', 'local development database not available (3308)');
    echo "\n{$passed} passed, {$failed} failed, {$skipped} skipped\n";
    exit($failed > 0 ? 1 : 0);
}

// Migration tables must exist for the DB suite; run it if missing.
try {
    $pdo->query('SELECT 1 FROM integration_subscription_health LIMIT 1');
} catch (Throwable $e) {
    require __DIR__ . '/../migrations/2026_12_08_integration_reliability.php';
}

// ---- Fixture scaffolding (self-cleaning) ----

$TEST_PROVIDER = 'test_health_provider';
$fixtureIds = ['connection' => null, 'practice' => null, 'cases' => [], 'events' => []];

// Stub adapter: canned remote state, records every request for the
// read-only contract assertion.
$GLOBALS['__test_remote_subs'] = [];
$GLOBALS['__test_transport_log'] = [];

class TestHealthAdapter implements PmsAdapterInterface {
    public $putCalls = [];
    public function getProvider(): string { return 'test_health_provider'; }
    public function testConnection(array $credentials, array $config): array {
        return ['success' => true, 'message' => 'ok', 'external_account_id' => null];
    }
    public function fetchCases(array $credentials, array $config, ?string $cursor, int $limit): array {
        return ['cases' => [], 'next_cursor' => null, 'has_more' => false];
    }
    public function normalizeCase(array $rawRecord): CanonicalCase {
        return new CanonicalCase($rawRecord);
    }
    public function listSubscriptions(array $credentials) {
        $GLOBALS['__test_transport_log'][] = 'GET /subscriptions';
        return $GLOBALS['__test_remote_subs'];
    }
    public function updateSubscription(array $credentials, int $num, array $fields) {
        $GLOBALS['__test_transport_log'][] = 'PUT /subscriptions/' . $num;
        $this->putCalls[] = $fields;
        // Apply the write to the canned remote state like OD would.
        foreach ($GLOBALS['__test_remote_subs'] as &$s) {
            if ((int)($s['SubscriptionNum'] ?? 0) === $num) {
                foreach ($fields as $k => $v) { $s[$k] = $v; }
            }
        }
        return [];
    }
}
$GLOBALS['__test_adapter'] = new TestHealthAdapter();
IntegrationManager::registerAdapterFactory($TEST_PROVIDER, function () {
    return $GLOBALS['__test_adapter'];
});

function makeSub(int $num, string $watch, bool $stopped = false, int $fails = 0): array {
    return [
        'SubscriptionNum' => $num,
        'EndPointUrl' => 'https://example.invalid/cb?c=1&k=test',
        'Workstation' => '', 'CustomerKey' => 'x', 'WatchTable' => $watch,
        'PollingSeconds' => 60,
        'DateTimeStart' => '2026-12-01 00:00:00',
        'DateTimeStop' => $stopped ? '2026-12-04 13:35:13' : '0001-01-01 00:00:00',
        'SubsequentFailures' => $fails,
        'FailureReason' => $stopped ? 'Subscription Stopped Automatically: HTTP Response: Forbidden' : '',
        'DateTimeLastDelivery' => '0001-01-01 00:00:00',
    ];
}

// Find any real practice to host fixtures (mirrors foundation tests).
$practiceId = (int)$pdo->query('SELECT id FROM practices ORDER BY id LIMIT 1')->fetchColumn();
if ($practiceId <= 0) {
    skip('DB-backed suite', 'no practices in dev database');
    echo "\n{$passed} passed, {$failed} failed, {$skipped} skipped\n";
    exit($failed > 0 ? 1 : 0);
}
$fixtureIds['practice'] = $practiceId;

function newConnection(PDO $pdo, int $practiceId, string $provider, array $config): int {
    $stmt = $pdo->prepare("
        INSERT INTO integration_connections
            (practice_id, provider, status, sync_enabled, config_json, created_at, updated_at)
        VALUES (:p, :prov, 'active', 1, :cfg, NOW(), NOW())
    ");
    $stmt->execute([':p' => $practiceId, ':prov' => $provider, ':cfg' => json_encode($config)]);
    return (int)$pdo->lastInsertId();
}

$baseConfig = ['subscription' => [
    'enabled' => true, 'subscription_num' => 1, 'watch_table' => 'LabCase',
    'deleted_subscription_num' => 2, 'polling_seconds' => 60,
]];

try {
    // --- B1: health check on stopped subscription -> status + alert ---
    $cid = newConnection($pdo, $practiceId, $TEST_PROVIDER, $baseConfig);
    $fixtureIds['connection'] = $cid;
    $conn = IntegrationManager::findConnection($pdo, $cid);

    $GLOBALS['__test_remote_subs'] = [
        makeSub(1, 'LabCase', true),
        makeSub(2, 'LabCaseDeleted'),
    ];
    IntegrationHealth::checkConnection($pdo, $conn);

    $rows = $pdo->prepare('SELECT * FROM integration_subscription_health WHERE connection_id = ?');
    $rows->execute([$cid]);
    $rows = $rows->fetchAll(PDO::FETCH_ASSOC);
    ok('health rows upserted per subscription', count($rows) === 2);
    $byWatch = [];
    foreach ($rows as $r) { $byWatch[$r['watch_table']] = $r; }
    ok('primary watch row reports stopped',
        ($byWatch['LabCase']['status'] ?? '') === 'stopped' && (int)$byWatch['LabCase']['remote_active'] === 0);
    ok('delete-watch row reports healthy independently',
        ($byWatch['LabCaseDeleted']['status'] ?? '') === 'healthy');

    $hp = IntegrationHealth::healthProjection($pdo, IntegrationManager::findConnection($pdo, $cid));
    ok('aggregate reports stopped (healthy sibling cannot mask)',
        ($hp['status'] ?? '') === IntegrationHealth::STATUS_STOPPED);
    $alerts = IntegrationAlerts::openForConnection($pdo, $cid);
    ok('subscription_stopped alert raised',
        count(array_filter($alerts, fn($a) => $a['alert_type'] === 'subscription_stopped')) === 1);

    // Read-only contract: only GET calls were made.
    ok('health check performs only GET requests (read-only)',
        $GLOBALS['__test_transport_log'] === ['GET /subscriptions'],
        json_encode($GLOBALS['__test_transport_log']));

    // --- B2: alert dedup + recovery ---
    $firstCount = count($alerts);
    IntegrationHealth::checkConnection($pdo, IntegrationManager::findConnection($pdo, $cid));
    $alerts2 = IntegrationAlerts::openForConnection($pdo, $cid);
    $stoppedAlerts = array_filter($alerts2, fn($a) => $a['alert_type'] === 'subscription_stopped');
    ok('re-check dedups the same alert', count($stoppedAlerts) === 1);
    $alert = reset($stoppedAlerts);
    ok('dedup bumps occurrence_count', (int)$alert['occurrence_count'] >= 2);

    // Recover: remote clears the stop -> check -> alert resolved + recovery record.
    $GLOBALS['__test_remote_subs'] = [
        makeSub(1, 'LabCase', false),
        makeSub(2, 'LabCaseDeleted'),
    ];
    IntegrationHealth::checkConnection($pdo, IntegrationManager::findConnection($pdo, $cid));
    $alerts3 = IntegrationAlerts::openForConnection($pdo, $cid);
    ok('recovery resolves the stopped alert',
        count(array_filter($alerts3, fn($a) => $a['alert_type'] === 'subscription_stopped')) === 0);
    $resolved = $pdo->prepare("SELECT COUNT(*) FROM integration_admin_alerts WHERE connection_id = ? AND alert_type = 'subscription_recovered' AND status = 'resolved'");
    $resolved->execute([$cid]);
    ok('recovery notification recorded', (int)$resolved->fetchColumn() >= 1);

    // --- B3: authorized repair ---
    $GLOBALS['__test_transport_log'] = [];
    $GLOBALS['__test_remote_subs'] = [makeSub(1, 'LabCase', true), makeSub(2, 'LabCaseDeleted')];
    $res = IntegrationHealth::repairSubscription($pdo, IntegrationManager::findConnection($pdo, $cid), 7);
    ok('repair succeeds on stopped sub', $res['success'] === true && $res['code'] === 'repaired',
        json_encode($res));
    ok('repair used PUT (no new subscription created)',
        in_array('PUT /subscriptions/1', $GLOBALS['__test_transport_log'], true)
        && !in_array('POST /subscriptions', $GLOBALS['__test_transport_log'], true));

    // Cooldown blocks immediate re-repair loops.
    $res = IntegrationHealth::repairSubscription($pdo, IntegrationManager::findConnection($pdo, $cid), 7);
    ok('repair cooldown prevents loops', $res['success'] === false && $res['code'] === 'repair_cooldown');

    // Already-active remote -> no-op success, no writes.
    $pdo->exec("UPDATE integration_connections SET config_json = JSON_SET(config_json, '$.subscription.last_repair_at', '2020-01-01 00:00:00') WHERE id = " . $cid);
    $GLOBALS['__test_remote_subs'] = [makeSub(1, 'LabCase', false)];
    $GLOBALS['__test_transport_log'] = [];
    $res = IntegrationHealth::repairSubscription($pdo, IntegrationManager::findConnection($pdo, $cid), 7);
    ok('repair on active sub is verified no-op', $res['success'] === true && $res['code'] === 'already_active'
        && !in_array('PUT /subscriptions/1', $GLOBALS['__test_transport_log'], true));

    // Missing remote sub -> refuses to create (duplicate prevention).
    $pdo->exec("UPDATE integration_connections SET config_json = JSON_SET(config_json, '$.subscription.last_repair_at', '2020-01-01 00:00:00') WHERE id = " . $cid);
    $GLOBALS['__test_remote_subs'] = [makeSub(2, 'LabCaseDeleted')]; // no LabCase sub remotely
    $res = IntegrationHealth::repairSubscription($pdo, IntegrationManager::findConnection($pdo, $cid), 7);
    ok('missing remote sub -> refuses (no auto-create)',
        $res['success'] === false && $res['code'] === 'remote_missing');

    // Multiple remote subs for the watch -> refuses.
    $GLOBALS['__test_remote_subs'] = [makeSub(1, 'LabCase', true), makeSub(9, 'LabCase')];
    $res = IntegrationHealth::repairSubscription($pdo, IntegrationManager::findConnection($pdo, $cid), 7);
    ok('duplicate remote subs -> refuses', $res['success'] === false && $res['code'] === 'duplicate_remote');

    // A STOPPED orphan on the same watch does not block repair - only an
    // active conflicting watch does.
    $pdo->exec("UPDATE integration_connections SET config_json = JSON_SET(config_json, '$.subscription.last_repair_at', '2020-01-01 00:00:00') WHERE id = " . $cid);
    $GLOBALS['__test_remote_subs'] = [makeSub(1, 'LabCase', true), makeSub(9, 'LabCase', true)];
    $res = IntegrationHealth::repairSubscription($pdo, IntegrationManager::findConnection($pdo, $cid), 7);
    ok('stopped orphan same-watch does not block repair', $res['success'] === true, json_encode($res));

    // --- B3b: orphaned remote subscriptions (prod conn-2 scenario) ---
    // Registered subs 9/10 active; older registrations 7/8 left stopped
    // remotely. Orphans must not drive operational health or the critical
    // alert - they surface as an administrative notice instead.
    $pdo->exec("UPDATE integration_connections SET config_json = JSON_SET(config_json,
        '$.subscription.subscription_num', 9, '$.subscription.deleted_subscription_num', 10)
        WHERE id = " . $cid);
    $GLOBALS['__test_remote_subs'] = [
        makeSub(7, 'LabCase', true), makeSub(8, 'LabCaseDeleted', true),
        makeSub(9, 'LabCase'), makeSub(10, 'LabCaseDeleted'),
    ];
    IntegrationHealth::checkConnection($pdo, IntegrationManager::findConnection($pdo, $cid));

    $hp = IntegrationHealth::healthProjection($pdo, IntegrationManager::findConnection($pdo, $cid));
    ok('orphan-stopped subs do not degrade aggregate status',
        ($hp['status'] ?? '') === IntegrationHealth::STATUS_HEALTHY, $hp['status'] ?? 'null');
    $alts = IntegrationAlerts::openForConnection($pdo, $cid);
    ok('no critical sub-stopped alert for stopped orphans',
        count(array_filter($alts, fn($a) => $a['alert_type'] === 'subscription_stopped')) === 0);
    $orphanAlerts = array_filter($alts, fn($a) => $a['alert_type'] === 'subscription_orphaned');
    ok('orphan subscriptions surface as administrative notice', count($orphanAlerts) === 1);
    $oa = reset($orphanAlerts);
    ok('stopped-only orphans are info severity', $oa['severity'] === IntegrationAlerts::SEVERITY_INFO,
        $oa['severity'] ?? 'null');
    ok('health rows still recorded for orphan subs', count($hp['watches']) >= 4
        && count(array_filter($hp['watches'], fn($w) => !$w['registered'])) >= 2);

    // An ACTIVE unregistered subscription is potentially conflicting -
    // it must raise a warning, never be silently ignored.
    $GLOBALS['__test_remote_subs'] = [
        makeSub(7, 'LabCase'), // orphan now active
        makeSub(9, 'LabCase'), makeSub(10, 'LabCaseDeleted'),
    ];
    IntegrationHealth::checkConnection($pdo, IntegrationManager::findConnection($pdo, $cid));
    $alts = IntegrationAlerts::openForConnection($pdo, $cid);
    $orphanAlerts = array_filter($alts, fn($a) => $a['alert_type'] === 'subscription_orphaned');
    ok('active orphan surfaces as warning (conflict risk)', count($orphanAlerts) === 1
        && reset($orphanAlerts)['severity'] === IntegrationAlerts::SEVERITY_WARNING);
    ok('active orphan still does not raise critical sub-stopped',
        count(array_filter($alts, fn($a) => $a['alert_type'] === 'subscription_stopped')) === 0);

    // A stopped REGISTERED sub still alerts critically even with orphans
    // present - registration state, not remote enumeration, drives it.
    $GLOBALS['__test_remote_subs'] = [
        makeSub(7, 'LabCase', true),
        makeSub(9, 'LabCase', true), makeSub(10, 'LabCaseDeleted'),
    ];
    IntegrationHealth::checkConnection($pdo, IntegrationManager::findConnection($pdo, $cid));
    $hp = IntegrationHealth::healthProjection($pdo, IntegrationManager::findConnection($pdo, $cid));
    $alts = IntegrationAlerts::openForConnection($pdo, $cid);
    ok('registered stopped sub still critical + aggregate stopped',
        count(array_filter($alts, fn($a) => $a['alert_type'] === 'subscription_stopped')) === 1
        && ($hp['status'] ?? '') === IntegrationHealth::STATUS_STOPPED);

    // Orphans gone remotely -> orphan notice resolves.
    $GLOBALS['__test_remote_subs'] = [makeSub(9, 'LabCase'), makeSub(10, 'LabCaseDeleted')];
    IntegrationHealth::checkConnection($pdo, IntegrationManager::findConnection($pdo, $cid));
    $alts = IntegrationAlerts::openForConnection($pdo, $cid);
    ok('orphan notice resolves when remote orphans disappear',
        count(array_filter($alts, fn($a) => $a['alert_type'] === 'subscription_orphaned')) === 0
        && count(array_filter($alts, fn($a) => $a['alert_type'] === 'subscription_stopped')) === 0);

    // Restore the fixture registration + remote state for downstream sections.
    $pdo->exec("UPDATE integration_connections SET config_json = JSON_SET(config_json,
        '$.subscription.subscription_num', 1, '$.subscription.deleted_subscription_num', 2)
        WHERE id = " . $cid);
    $GLOBALS['__test_remote_subs'] = [makeSub(1, 'LabCase'), makeSub(2, 'LabCaseDeleted')];
    IntegrationHealth::checkConnection($pdo, IntegrationManager::findConnection($pdo, $cid));

    // --- B4: reconciliation candidates ---
    // Manual case matching the incoming patient (same name + dob).
    $caseId = 'recontest' . substr(bin2hex(random_bytes(8)), 0, 12);
    $pdo->prepare("
        INSERT INTO cases_cache (case_id, practice_id, patient_first_name, patient_last_name,
            patient_dob, status, case_type, created_by_user_id, created_at, updated_at)
        VALUES (:id, :p, 'Test', 'Patient', '1980-01-15', 'Originated', 'Crown', 99999, NOW(), NOW())
    ")->execute([':id' => $caseId, ':p' => $practiceId]);
    $fixtureIds['cases'][] = $caseId;

    // A different practice's identical case must NOT be visible (isolation).
    $otherPractice = (int)$pdo->query('SELECT id FROM practices WHERE id <> ' . $practiceId . ' ORDER BY id LIMIT 1')->fetchColumn();
    $otherCaseId = null;
    if ($otherPractice > 0) {
        $otherCaseId = 'reconother' . substr(bin2hex(random_bytes(6)), 0, 10);
        $pdo->prepare("
            INSERT INTO cases_cache (case_id, practice_id, patient_first_name, patient_last_name,
                patient_dob, status, case_type, created_by_user_id, created_at, updated_at)
            VALUES (:id, :p, 'Test', 'Patient', '1980-01-15', 'Originated', 'Crown', 99999, NOW(), NOW())
        ")->execute([':id' => $otherCaseId, ':p' => $otherPractice]);
        $fixtureIds['cases'][] = $otherCaseId;
    }

    $canonical = new CanonicalCase([
        'externalCaseId' => '90001',
        'patientFirstName' => 'Test', 'patientLastName' => 'Patient',
        'patientDob' => '1980-01-15',
    ]);
    $conn = IntegrationManager::findConnection($pdo, $cid);
    $cands = IntegrationHealth::findCandidateCases($pdo, $cid, $practiceId, $canonical);
    ok('manual case detected as candidate (strong: name+dob)',
        count($cands) === 1 && $cands[0]['case_id'] === $caseId && $cands[0]['confidence'] === 'strong',
        json_encode($cands));
    if ($otherPractice > 0) {
        ok('practice isolation: other practice\'s case excluded',
            count($cands) === 1);
    }

    // DOB mismatch -> disqualified (same name, different person).
    $canonicalWrongDob = new CanonicalCase([
        'externalCaseId' => '90002',
        'patientFirstName' => 'Test', 'patientLastName' => 'Patient',
        'patientDob' => '1975-05-05',
    ]);
    $cands = IntegrationHealth::findCandidateCases($pdo, $cid, $practiceId, $canonicalWrongDob);
    ok('DOB mismatch disqualifies candidate', count($cands) === 0);

    // System-created cases (created_by NULL) are never candidates.
    $sysCaseId = 'reconsys' . substr(bin2hex(random_bytes(8)), 0, 12);
    $pdo->prepare("
        INSERT INTO cases_cache (case_id, practice_id, patient_first_name, patient_last_name,
            patient_dob, status, case_type, created_by_user_id, created_at, updated_at)
        VALUES (:id, :p, 'Test', 'Patient', '1980-01-15', 'Originated', 'Crown', NULL, NOW(), NOW())
    ")->execute([':id' => $sysCaseId, ':p' => $practiceId]);
    $fixtureIds['cases'][] = $sysCaseId;
    $cands = IntegrationHealth::findCandidateCases($pdo, $cid, $practiceId, $canonical);
    ok('system-created cases are never candidates',
        count(array_filter($cands, fn($c) => $c['case_id'] === $sysCaseId)) === 0);

    // --- B5: hold -> resolve link -> resync queued ---
    $conn = IntegrationManager::findConnection($pdo, $cid);
    $holds = IntegrationHealth::findPendingHolds($pdo, $conn, $canonical, 0);
    ok('pending hold created for confident match', count($holds) === 1 && $holds[0]['case_id'] === $caseId);

    $candId = (int)$pdo->query("SELECT id FROM integration_reconciliation_candidates WHERE connection_id={$cid} AND status='pending' LIMIT 1")->fetchColumn();
    $res = IntegrationHealth::resolveReconciliation($pdo, $conn, $candId, 'link', 7);
    ok('link resolution succeeds', $res['success'] === true, json_encode($res));
    $map = SyncEngine::findMapping($pdo, $cid, SyncEngine::ENTITY_CASE, '90001');
    ok('link attaches mapping to the manual case',
        $map && $map['internal_id'] === $caseId);
    $evCount = (int)$pdo->query("SELECT COUNT(*) FROM integration_external_events WHERE connection_id={$cid} AND provider_event_id='reconlink:{$candId}'")->fetchColumn();
    ok('link queues a resync event', $evCount === 1);

    // A mapped external id no longer produces holds.
    $holds = IntegrationHealth::findPendingHolds($pdo, $conn, $canonical, 0);
    ok('resolved candidate produces no hold', count($holds) === 0);

    // --- B6: dismiss -> import proceeds ---
    // Second unmapped manual case (the first was linked in B5 and is now
    // correctly excluded from candidacy).
    $caseId2 = 'recontest2' . substr(bin2hex(random_bytes(8)), 0, 10);
    $pdo->prepare("
        INSERT INTO cases_cache (case_id, practice_id, patient_first_name, patient_last_name,
            patient_dob, status, case_type, created_by_user_id, created_at, updated_at)
        VALUES (:id, :p, 'Test', 'Patient', '1980-01-15', 'Originated', 'Crown', 99999, NOW(), NOW())
    ")->execute([':id' => $caseId2, ':p' => $practiceId]);
    $fixtureIds['cases'][] = $caseId2;

    $canonical2 = new CanonicalCase([
        'externalCaseId' => '90003',
        'patientFirstName' => 'Test', 'patientLastName' => 'Patient',
        'patientDob' => '1980-01-15',
    ]);
    $holds = IntegrationHealth::findPendingHolds($pdo, $conn, $canonical2, 0);
    $candId2 = (int)$pdo->query("SELECT id FROM integration_reconciliation_candidates WHERE connection_id={$cid} AND external_id='90003' AND status='pending' LIMIT 1")->fetchColumn();
    ok('second candidate held for review', $candId2 > 0);
    $res = IntegrationHealth::resolveReconciliation($pdo, $conn, $candId2, 'dismiss', 7);
    ok('dismiss resolution succeeds', $res['success'] === true);
    $evCount = (int)$pdo->query("SELECT COUNT(*) FROM integration_external_events WHERE connection_id={$cid} AND provider_event_id LIKE 'recondismiss:%'")->fetchColumn();
    ok('dismiss releases the held import', $evCount >= 1);
    // The released resync event must NOT re-hold on the same case - a
    // resolved candidate is a settled decision, not a fresh match.
    $holds = IntegrationHealth::findPendingHolds($pdo, $conn, $canonical2, 0);
    ok('dismissed candidate does not re-hold the resync', count($holds) === 0);

    // --- B6b: link to an ARCHIVED case succeeds and preserves archiving ---
    // A manually-created case the office completed and archived before the
    // integration activated is exactly the historical record a sparse
    // upstream shell corresponds to. Refusing the link stranded such
    // candidates permanently; linking binds the records without ever
    // unarchiving the case.
    $archCaseId = 'reconarch' . substr(bin2hex(random_bytes(8)), 0, 10);
    $pdo->prepare("
        INSERT INTO cases_cache (case_id, practice_id, patient_first_name, patient_last_name,
            patient_dob, status, case_type, created_by_user_id, archived, created_at, updated_at)
        VALUES (:id, :p, 'Archived', 'Person', '1971-03-17', 'In Progress', 'Crown', 99999, 0, NOW(), NOW())
    ")->execute([':id' => $archCaseId, ':p' => $practiceId]);
    $fixtureIds['cases'][] = $archCaseId;
    $canonical3 = new CanonicalCase([
        'externalCaseId' => '90004',
        'patientFirstName' => 'Archived', 'patientLastName' => 'Person',
        'patientDob' => '1971-03-17',
    ]);
    IntegrationHealth::findPendingHolds($pdo, $conn, $canonical3, 0);
    $candId3 = (int)$pdo->query("SELECT id FROM integration_reconciliation_candidates WHERE connection_id={$cid} AND external_id='90004' AND status='pending' LIMIT 1")->fetchColumn();
    ok('archived-case candidate held for review', $candId3 > 0);
    // The office completes and archives the case before the candidate is
    // resolved - the exact production deadlock shape (a historical record
    // is still the correct link target).
    $pdo->prepare("UPDATE cases_cache SET archived = 1, status = 'Delivered' WHERE case_id = :id")
        ->execute([':id' => $archCaseId]);
    $res = IntegrationHealth::resolveReconciliation($pdo, $conn, $candId3, 'link', 7);
    ok('link to archived case succeeds', $res['success'] === true, json_encode($res));
    $map = SyncEngine::findMapping($pdo, $cid, SyncEngine::ENTITY_CASE, '90004');
    ok('archived link attaches the mapping', $map && $map['internal_id'] === $archCaseId);
    $archRow = $pdo->query("SELECT archived, status FROM cases_cache WHERE case_id='{$archCaseId}'")->fetch(PDO::FETCH_ASSOC);
    ok('linking never unarchives the case',
        $archRow && (int)$archRow['archived'] === 1 && $archRow['status'] === 'Delivered');

    // --- B7: retry_failed_events ---
    $pdo->prepare("
        INSERT INTO integration_external_events
            (connection_id, provider_event_id, external_entity_type, external_entity_id, status, attempts, last_error, processed_at)
        VALUES (:c, 'failedtest1', 'labcase', '1', 'failed', 10, 'test failure', NOW())
    ")->execute([':c' => $cid]);
    $fid = (int)$pdo->lastInsertId();
    $fixtureIds['events'][] = $fid;
    $out = IntegrationHealth::retryFailedEvents($pdo, $cid);
    ok('failed event requeued', $out['requeued'] === 1);
    $st = $pdo->query("SELECT status, attempts FROM integration_external_events WHERE id={$fid}")->fetch(PDO::FETCH_ASSOC);
    ok('requeued event reset to received/0', $st && $st['status'] === 'received' && (int)$st['attempts'] === 0);

    // --- B7b: bounded automatic recovery caps ---
    // Six transient failures are eligible in principle, but one pass may
    // resurrect at most five. Permanent/auth failures and rows already at
    // the per-event cap are never automatically resurrected.
    $autoIds = [];
    for ($i = 1; $i <= 6; $i++) {
        $pdo->prepare("INSERT INTO integration_external_events
            (connection_id, provider_event_id, external_entity_type, external_entity_id, status, attempts, last_error, failure_category, auto_recovery_count, processed_at)
            VALUES (:c, :pe, 'labcase', :ee, 'failed', 10, 'transient test', 'server_error', 0, NOW())")
            ->execute([':c' => $cid, ':pe' => 'autorecover' . $i . ':' . bin2hex(random_bytes(4)), ':ee' => (string)(91000 + $i)]);
        $autoIds[] = (int)$pdo->lastInsertId();
    }
    $pdo->prepare("INSERT INTO integration_external_events
        (connection_id, provider_event_id, external_entity_type, external_entity_id, status, attempts, last_error, failure_category, auto_recovery_count, processed_at)
        VALUES (:c, :pe, 'labcase', '91099', 'failed', 10, 'auth test', 'auth', 0, NOW())")
        ->execute([':c' => $cid, ':pe' => 'autorecoverauth:' . bin2hex(random_bytes(4))]);
    $authFailId = (int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO integration_external_events
        (connection_id, provider_event_id, external_entity_type, external_entity_id, status, attempts, last_error, failure_category, auto_recovery_count, processed_at)
        VALUES (:c, :pe, 'labcase', '91100', 'failed', 10, 'capped test', 'server_error', 2, NOW())")
        ->execute([':c' => $cid, ':pe' => 'autorecovercap:' . bin2hex(random_bytes(4))]);
    $cappedId = (int)$pdo->lastInsertId();
    $autoOut = IntegrationHealth::autoRecoverEligibleEvents($pdo, $cid, $practiceId);
    ok('automatic recovery pass bounded to five', ($autoOut['requeued'] ?? 0) === 5);
    $receivedCount = (int)$pdo->query("SELECT COUNT(*) FROM integration_external_events WHERE id IN (" . implode(',', $autoIds) . ") AND status='received' AND auto_recovery_count=1")->fetchColumn();
    ok('automatic recovery resurrects transient rows once', $receivedCount === 5);
    $authRow = $pdo->query("SELECT status, auto_recovery_count FROM integration_external_events WHERE id={$authFailId}")->fetch(PDO::FETCH_ASSOC);
    ok('automatic recovery never retries auth failures', $authRow && $authRow['status'] === 'failed' && (int)$authRow['auto_recovery_count'] === 0);
    $capRow = $pdo->query("SELECT status, auto_recovery_count FROM integration_external_events WHERE id={$cappedId}")->fetch(PDO::FETCH_ASSOC);
    ok('automatic recovery per-event cap enforced', $capRow && $capRow['status'] === 'failed' && (int)$capRow['auto_recovery_count'] === 2);

    // Exhaustion is operationally visible and deduplicated. Evaluating the
    // pipeline twice keeps one open alert while occurrence_count advances.
    $eval = new ReflectionMethod('IntegrationHealth', 'evaluateEventPipeline');
    $eval->setAccessible(true);
    $eval->invokeArgs(null, [$pdo, $cid, $practiceId]);
    $eval->invokeArgs(null, [$pdo, $cid, $practiceId]);
    $exAlert = $pdo->query("SELECT status, occurrence_count FROM integration_admin_alerts WHERE connection_id={$cid} AND alert_type='automatic_recovery_exhausted' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    ok('recovery exhaustion alert raised', ($exAlert['status'] ?? '') === 'open');
    ok('recovery exhaustion alert deduplicated', (int)($exAlert['occurrence_count'] ?? 0) >= 2);
    $alertRows = (int)$pdo->query("SELECT COUNT(*) FROM integration_admin_alerts WHERE connection_id={$cid} AND alert_type='automatic_recovery_exhausted' AND status IN ('open','acknowledged')")->fetchColumn();
    ok('recovery exhaustion remains one open alert row', $alertRows === 1);
    $pdo->exec("DELETE FROM integration_external_events WHERE connection_id={$cid} AND provider_event_id LIKE 'autorecover%'");

    // --- B8b: appointment-date keep-on-absent policy ---
    // updateCaseFromCanonical is private; drive it via reflection with real
    // case/mapping/event fixtures. Fixture helper creates all three rows.
    $ucfc = new ReflectionMethod('IntegrationEvents', 'updateCaseFromCanonical');
    $ucfc->setAccessible(true);
    $makeSyncFixture = function (?string $priorMeta, string $caseId, ?int $creatorUserId = null) use ($pdo, $cid, $practiceId, &$fixtureIds) {
        // $creatorUserId NULL = integration-imported/system case (the normal
        // shape for upstream-owned appointment data). A non-null creator
        // simulates a manually created case whose stored date was typed by
        // the office at creation time.
        $pdo->prepare("
            INSERT INTO cases_cache (case_id, practice_id, patient_appointment_date,
                status, case_type, created_by_user_id, created_at, updated_at)
            VALUES (:id, :p, '2026-12-20 09:00', 'Originated', 'Crown', :creator, NOW(), NOW())
        ")->execute([':id' => $caseId, ':p' => $practiceId, ':creator' => $creatorUserId]);
        $fixtureIds['cases'][] = $caseId;
        $pdo->prepare("
            INSERT INTO integration_entity_mappings
                (connection_id, entity_type, external_id, internal_type, internal_id, metadata_json)
            VALUES (:c, 'case', :e, 'case', :iid, :meta)
        ")->execute([':c' => $cid, ':e' => 'apttest:' . $caseId, ':iid' => $caseId, ':meta' => $priorMeta]);
        $pdo->prepare("
            INSERT INTO integration_external_events
                (connection_id, provider_event_id, external_entity_type, external_entity_id, status, attempts)
            VALUES (:c, :pe, 'labcase', :ee, 'processing', 1)
        ")->execute([':c' => $cid, ':pe' => 'aptev:' . $caseId, ':ee' => 'apttest:' . $caseId]);
        $evId = (int)$pdo->lastInsertId();
        $fixtureIds['events'][] = $evId;
        $mapping = SyncEngine::findMapping($pdo, $cid, SyncEngine::ENTITY_CASE, 'apttest:' . $caseId);
        return [$evId, $mapping];
    };
    $caseAppt = function (string $caseId) use ($pdo) {
        return $pdo->query("SELECT patient_appointment_date FROM cases_cache WHERE case_id='{$caseId}'")->fetchColumn();
    };
    $connRow = IntegrationManager::findConnection($pdo, $cid);

    // 1. Never linked upstream -> stored date preserved.
    $cidCase = 'apttest' . substr(bin2hex(random_bytes(6)), 0, 8);
    [$evId, $mapping] = $makeSyncFixture('{"pat_num":"1"}', $cidCase);
    $ucfc->invokeArgs(null, [$pdo, $evId, [], $connRow, new CanonicalCase([
        'externalCaseId' => 'apttest', 'appointmentDate' => null,
        'externalAppointmentId' => null]), $cidCase, $mapping]);
    ok('absent upstream appt date keeps stored value (never linked)',
        $caseAppt($cidCase) !== null);

    // 2. N -> 0 link transition (metadata had apt_num, now none) -> clears.
    $cidCase2 = 'apttest' . substr(bin2hex(random_bytes(6)), 0, 8);
    [$evId, $mapping] = $makeSyncFixture('{"apt_num":"55","pat_num":"1"}', $cidCase2);
    $ucfc->invokeArgs(null, [$pdo, $evId, [], $connRow, new CanonicalCase([
        'externalCaseId' => 'apttest', 'appointmentDate' => null,
        'externalAppointmentId' => null]), $cidCase2, $mapping]);
    ok('N->0 apt link transition clears stored date (explicit removal)',
        $caseAppt($cidCase2) === null);

    // 3. Live link, record gone upstream (dangling FK) -> clears.
    $cidCase3 = 'apttest' . substr(bin2hex(random_bytes(6)), 0, 8);
    [$evId, $mapping] = $makeSyncFixture('{"pat_num":"1"}', $cidCase3);
    $ucfc->invokeArgs(null, [$pdo, $evId, [], $connRow, new CanonicalCase([
        'externalCaseId' => 'apttest', 'appointmentDate' => null,
        'externalAppointmentId' => '55']), $cidCase3, $mapping]);
    ok('dangling appt link clears stored date (record deleted upstream)',
        $caseAppt($cidCase3) === null);

    // 4. Valid upstream date still syncs.
    $cidCase4 = 'apttest' . substr(bin2hex(random_bytes(6)), 0, 8);
    [$evId, $mapping] = $makeSyncFixture('{"pat_num":"1"}', $cidCase4);
    $ucfc->invokeArgs(null, [$pdo, $evId, [], $connRow, new CanonicalCase([
        'externalCaseId' => 'apttest', 'appointmentDate' => '2027-01-05 14:00',
        'externalAppointmentId' => '77']), $cidCase4, $mapping]);
    ok('valid upstream appt date syncs',
        strpos((string)$caseAppt($cidCase4), '2027-01-05') === 0);

    // 5. Same N -> 0 transition on a MANUALLY created case: the stored date
    // is a creation-time user entry, never upstream-owned state. Explicit
    // upstream removal must not erase it silently - it becomes a reviewable
    // field conflict exactly like a later manual edit would.
    $cidCase5 = 'apttest' . substr(bin2hex(random_bytes(6)), 0, 8);
    $fixtureUser = (int)$pdo->query("SELECT id FROM users ORDER BY id LIMIT 1")->fetchColumn();
    [$evId, $mapping] = $makeSyncFixture('{"apt_num":"55","pat_num":"1"}', $cidCase5, $fixtureUser);
    $pdo->prepare("INSERT INTO case_activity_log (case_id, event_type, user_id, created_at) VALUES (:c, 'case_created', :u, NOW())")
        ->execute([':c' => $cidCase5, ':u' => $fixtureUser]);
    $ucfc->invokeArgs(null, [$pdo, $evId, [], $connRow, new CanonicalCase([
        'externalCaseId' => 'apttest', 'appointmentDate' => null,
        'externalAppointmentId' => null]), $cidCase5, $mapping]);
    ok('manual creation-time appt date survives N->0 removal',
        $caseAppt($cidCase5) !== null);
    $apptConflict = $pdo->query("SELECT status FROM integration_field_conflicts WHERE connection_id={$cid} AND case_id='{$cidCase5}' AND field_name='patient_appointment_date'")->fetch(PDO::FETCH_ASSOC);
    ok('manual creation-time appt divergence recorded as conflict',
        ($apptConflict['status'] ?? '') === 'open');

    // --- B8c: occurrence inflation cap (R5) + conflict alert policy (R1/R2) ---
    // Unchanged re-detection of the same divergence shape refreshes
    // freshness evidence without inflating occurrence_count - the count
    // means distinct divergence episodes, not scan passes.
    $ucfc->invokeArgs(null, [$pdo, $evId, [], $connRow, new CanonicalCase([
        'externalCaseId' => 'apttest', 'appointmentDate' => null,
        'externalAppointmentId' => null]), $cidCase5, $mapping]);
    $ucfc->invokeArgs(null, [$pdo, $evId, [], $connRow, new CanonicalCase([
        'externalCaseId' => 'apttest', 'appointmentDate' => null,
        'externalAppointmentId' => null]), $cidCase5, $mapping]);
    $apptConflict = $pdo->query("SELECT occurrence_count, status FROM integration_field_conflicts WHERE connection_id={$cid} AND case_id='{$cidCase5}' AND field_name='patient_appointment_date'")->fetch(PDO::FETCH_ASSOC);
    ok('unchanged re-detection does not inflate occurrence_count',
        (int)($apptConflict['occurrence_count'] ?? -1) === 1, (string)($apptConflict['occurrence_count'] ?? 'missing'));

    // A CHANGED divergence shape is a distinct episode and increments.
    $pdo->prepare("UPDATE cases_cache SET patient_appointment_date = '2027-01-10 09:00' WHERE case_id = :id")
        ->execute([':id' => $cidCase5]);
    $ucfc->invokeArgs(null, [$pdo, $evId, [], $connRow, new CanonicalCase([
        'externalCaseId' => 'apttest', 'appointmentDate' => null,
        'externalAppointmentId' => null]), $cidCase5, $mapping]);
    $apptConflict = $pdo->query("SELECT occurrence_count FROM integration_field_conflicts WHERE connection_id={$cid} AND case_id='{$cidCase5}' AND field_name='patient_appointment_date'")->fetch(PDO::FETCH_ASSOC);
    ok('changed divergence shape increments occurrence_count',
        (int)($apptConflict['occurrence_count'] ?? -1) === 2, (string)($apptConflict['occurrence_count'] ?? 'missing'));

    // R1: a routine (fresh, small) conflict queue raises the alert at INFO
    // severity - diagnostics/queue visibility without warning emission.
    $eval->invokeArgs(null, [$pdo, $cid, $practiceId]);
    $fcAlert = $pdo->query("SELECT severity, message FROM integration_admin_alerts WHERE connection_id={$cid} AND alert_type='field_conflicts_pending' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    ok('routine conflict queue raises info-severity alert',
        ($fcAlert['severity'] ?? '') === 'info', (string)($fcAlert['severity'] ?? 'missing'));

    // R2: the message is count-stable - queue-size flapping can never be
    // a "material change" that re-emits the notification marker.
    $firstMessage = (string)($fcAlert['message'] ?? '');
    ok('conflict alert message embeds no volatile count',
        preg_match('/^\d+/', $firstMessage) !== 1 && strpos($firstMessage, 'discrepancy(ies)') === false, $firstMessage);
    $cidCase6 = 'apttest' . substr(bin2hex(random_bytes(6)), 0, 8);
    [$evId6, $mapping6] = $makeSyncFixture('{"apt_num":"55","pat_num":"1"}', $cidCase6, $fixtureUser);
    $pdo->prepare("INSERT INTO case_activity_log (case_id, event_type, user_id, created_at) VALUES (:c, 'case_created', :u, NOW())")
        ->execute([':c' => $cidCase6, ':u' => $fixtureUser]);
    $ucfc->invokeArgs(null, [$pdo, $evId6, [], $connRow, new CanonicalCase([
        'externalCaseId' => 'apttest', 'appointmentDate' => null,
        'externalAppointmentId' => null]), $cidCase6, $mapping6]);
    $eval->invokeArgs(null, [$pdo, $cid, $practiceId]);
    $fcAlert2 = $pdo->query("SELECT severity, message FROM integration_admin_alerts WHERE connection_id={$cid} AND alert_type='field_conflicts_pending' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    ok('message unchanged when queue count grows (flap-proof)',
        ($fcAlert2['message'] ?? '') === $firstMessage, (string)($fcAlert2['message'] ?? 'missing'));

    // R1 escalation: an aged queue (beyond review expectations) escalates
    // to warning - the support-process signal worth acting on.
    $pdo->exec("UPDATE integration_field_conflicts SET first_seen_at = DATE_SUB(NOW(), INTERVAL 8 DAY) WHERE connection_id={$cid} AND status='open'");
    $eval->invokeArgs(null, [$pdo, $cid, $practiceId]);
    $fcAlert3 = $pdo->query("SELECT severity FROM integration_admin_alerts WHERE connection_id={$cid} AND alert_type='field_conflicts_pending' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    ok('aged conflict queue escalates to warning',
        ($fcAlert3['severity'] ?? '') === 'warning', (string)($fcAlert3['severity'] ?? 'missing'));

    // Resolving the queue resolves the alert regardless of severity.
    $pdo->exec("UPDATE integration_field_conflicts SET status='resolved', resolved_at=NOW(), resolution='reviewed', first_seen_at=NOW() WHERE connection_id={$cid} AND status='open'");
    $eval->invokeArgs(null, [$pdo, $cid, $practiceId]);
    $fcOpen = $pdo->query("SELECT COUNT(*) FROM integration_admin_alerts WHERE connection_id={$cid} AND alert_type='field_conflicts_pending' AND status IN ('open','acknowledged')")->fetchColumn();
    ok('cleared conflict queue resolves the alert', (int)$fcOpen === 0);

    // --- B8: health check failure escalation ---
    $GLOBALS['__test_remote_subs'] = null; // simulate unreadable remote
    // Force the adapter path to "fail": listSubscriptions returning null.
    for ($i = 0; $i < IntegrationHealth::UNAVAILABLE_THRESHOLD; $i++) {
        IntegrationHealth::checkConnection($pdo, IntegrationManager::findConnection($pdo, $cid));
    }
    $cfg = json_decode($pdo->query("SELECT config_json FROM integration_connections WHERE id={$cid}")->fetchColumn(), true);
    $fails = (int)($cfg['subscription']['health_check']['consecutive_failures'] ?? 0);
    ok('repeated check failures counted', $fails >= IntegrationHealth::UNAVAILABLE_THRESHOLD);
    $alerts = IntegrationAlerts::openForConnection($pdo, $cid);
    ok('health_check_failing alert raised after threshold',
        count(array_filter($alerts, fn($a) => $a['alert_type'] === 'health_check_failing')) === 1);
    $hp = IntegrationHealth::healthProjection($pdo, IntegrationManager::findConnection($pdo, $cid));
    ok('aggregate reports unavailable', ($hp['status'] ?? '') === IntegrationHealth::STATUS_UNAVAILABLE);

    // --- B9: unresolved reconciliation reminder + stale escalation ---
    $caseId3 = 'recontest3' . substr(bin2hex(random_bytes(8)), 0, 10);
    $pdo->prepare("
        INSERT INTO cases_cache (case_id, practice_id, patient_first_name, patient_last_name,
            patient_dob, status, case_type, created_by_user_id, created_at, updated_at)
        VALUES (:id, :p, 'Test', 'Patient', '1980-01-15', 'Originated', 'Crown', 99999, NOW(), NOW())
    ")->execute([':id' => $caseId3, ':p' => $practiceId]);
    $fixtureIds['cases'][] = $caseId3;
    IntegrationHealth::findPendingHolds($pdo, $conn, new CanonicalCase([
        'externalCaseId' => '90004', 'patientFirstName' => 'Test',
        'patientLastName' => 'Patient', 'patientDob' => '1980-01-15']), 0);

    $eval = new ReflectionMethod('IntegrationHealth', 'evaluateEventPipeline');
    $eval->setAccessible(true);
    $pdo->exec("UPDATE integration_reconciliation_candidates SET created_at = DATE_SUB(NOW(), INTERVAL 3 DAY)
                WHERE connection_id={$cid} AND status='pending'");
    $eval->invokeArgs(null, [$pdo, $cid, $practiceId]);
    $alerts = IntegrationAlerts::openForConnection($pdo, $cid);
    $recon = array_values(array_filter($alerts, fn($a) => $a['alert_type'] === 'reconciliation_pending'));
    ok('stale pending candidate escalates to warning',
        count($recon) === 1 && $recon[0]['severity'] === IntegrationAlerts::SEVERITY_WARNING);

    $pdo->exec("DELETE FROM integration_reconciliation_candidates WHERE connection_id={$cid}");
    $eval->invokeArgs(null, [$pdo, $cid, $practiceId]);
    $alerts = IntegrationAlerts::openForConnection($pdo, $cid);
    ok('cleared candidates resolve the alert',
        count(array_filter($alerts, fn($a) => $a['alert_type'] === 'reconciliation_pending')) === 0);

} finally {
    // ---- cleanup: fixtures are throwaway, nothing persists ----
    if (!empty($fixtureIds['connection'])) {
        $cid = (int)$fixtureIds['connection'];
        foreach (['integration_subscription_health', 'integration_admin_alerts',
                  'integration_reconciliation_candidates', 'integration_entity_mappings',
                  'integration_external_events', 'integration_credentials',
                  'integration_recovery_actions', 'integration_field_conflicts'] as $t) {
            try {
                $pdo->exec("DELETE FROM {$t} WHERE connection_id = {$cid}");
            } catch (Throwable $e) { /* table may not exist in older schema */ }
        }
        $pdo->exec("DELETE FROM integration_connections WHERE id = {$cid}");
    }
    foreach ($fixtureIds['cases'] as $c) {
        try {
            $pdo->prepare('DELETE FROM case_activity_log WHERE case_id = :id')->execute([':id' => $c]);
            $pdo->prepare('DELETE FROM case_updates WHERE case_id = :id')->execute([':id' => $c]);
            $pdo->prepare('DELETE FROM cases_cache WHERE case_id = :id')->execute([':id' => $c]);
        } catch (Throwable $e) { /* ignore */ }
    }
    IntegrationManager::clearAdapterFactories();
}

echo "\n{$passed} passed, {$failed} failed, {$skipped} skipped\n";
exit($failed > 0 ? 1 : 0);
