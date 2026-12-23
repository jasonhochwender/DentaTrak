<?php
/**
 * Integration notification-policy + deletion-reconciliation tests
 * (Dec 2026 investigation follow-up).
 *
 * Covers:
 *  - notification channel parsing (internal suppression, malformed fails
 *    open to external - never silently suppresses customer alerts)
 *  - enriched, PHI-free alert markers on both channels
 *  - severity semantics (customer check-fail = critical, internal =
 *    warning) and recovery notifications
 *  - strict upstream existence classification (404 vs malformed 200 vs
 *    transient categories vs rate limit)
 *  - multi-confirmation deletion marking (transient 404 resets, spaced
 *    confirmations required, idempotent marking)
 *  - transient abort with bounded backoff + per-connection isolation
 *  - bounded batching, cursor resume, interval gating, lock contention
 *  - preservation of DentaTrak-owned data (case row, mapping row survive)
 *
 * Pure sections run with no database. DB sections use the local dev
 * database on 3308 with self-cleaning fixtures; they SKIP gracefully
 * when unavailable.
 */

if (PHP_SAPI !== 'cli') {
    exit;
}

require_once __DIR__ . '/../api/appConfig.php';
require_once __DIR__ . '/../api/integrations/IntegrationManager.php';
require_once __DIR__ . '/../api/integrations/IntegrationEvents.php';
require_once __DIR__ . '/../api/integrations/IntegrationHealth.php';
require_once __DIR__ . '/../api/integrations/IntegrationAlerts.php';
require_once __DIR__ . '/../api/integrations/IntegrationDeleteReconcile.php';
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

// error_log capture: redirect markers to a temp file we can assert on.
$logFile = tempnam(sys_get_temp_dir(), 'dtk_alert_');
ini_set('error_log', $logFile);
function markerLines(string $file): array {
    return file_exists($file) ? file($file, FILE_IGNORE_NEW_LINES) : [];
}
function markerReset(string $file): void { file_put_contents($file, ''); }

// =====================================================================
// PART A - pure unit tests (no database)
// =====================================================================

// --- A1: notification channel parsing ---
ok('missing config -> external (default preserves customer coverage)',
    IntegrationAlerts::notificationChannel(['config_json' => '{}']) === 'external');
ok('internal channel honored',
    IntegrationAlerts::notificationChannel(['config_json' => '{"notifications":{"channel":"internal"}}']) === 'internal');
ok('malformed channel fails OPEN to external',
    IntegrationAlerts::notificationChannel(['config_json' => '{"notifications":{"channel":"none"}}']) === 'external');
ok('broken json fails OPEN to external',
    IntegrationAlerts::notificationChannel(['config_json' => '{bad']) === 'external');

// --- A2: strict existence classification via the real adapter ---
$mkAdapter = function (int $code, string $body, array $headers = []) {
    return new OpenDentalAdapter(function ($m, $u, $h, $b) use ($code, $body, $headers) {
        return ['code' => $code, 'body' => $body, 'headers' => $headers];
    });
};
ok('existing LabCase verifies true',
    $mkAdapter(200, json_encode(['LabCaseNum' => 42]))->verifyLabCaseExists(['customer_key' => 'x'], 42) === true);
try {
    $mkAdapter(404, '')->verifyLabCaseExists(['customer_key' => 'x'], 42);
    ok('404 -> not_found', false);
} catch (OpenDentalApiException $e) {
    ok('404 -> not_found', $e->category === 'not_found');
}
try {
    // 2xx payload that is NOT a LabCase row (bare JSON string) must NOT
    // read as "missing" - incomplete response is inconclusive.
    $mkAdapter(200, json_encode('some upstream string'))->verifyLabCaseExists(['customer_key' => 'x'], 42);
    ok('malformed 200 -> unexpected_response', false);
} catch (OpenDentalApiException $e) {
    ok('malformed 200 -> unexpected_response', $e->category === 'unexpected_response');
}
try {
    $mkAdapter(429, '', ['retry-after' => '30'])->verifyLabCaseExists(['customer_key' => 'x'], 42);
    ok('429 -> rate_limited', false);
} catch (OpenDentalApiException $e) {
    ok('429 -> rate_limited + Retry-After', $e->category === 'rate_limited' && $e->retryAfterSeconds === 30);
}
try {
    $mkAdapter(401, '')->verifyLabCaseExists(['customer_key' => 'x'], 42);
    ok('401 -> auth', false);
} catch (OpenDentalApiException $e) {
    ok('401 -> auth', $e->category === 'auth');
}
try {
    $mkAdapter(500, '')->verifyLabCaseExists(['customer_key' => 'x'], 42);
    ok('500 -> server_error', false);
} catch (OpenDentalApiException $e) {
    ok('500 -> server_error', $e->category === 'server_error');
}
ok('not_found is NOT a transient category',
    !in_array('not_found', IntegrationDeleteReconcile::TRANSIENT_CATEGORIES, true));

// =====================================================================
// PART B - DB-backed tests (skip when dev DB unavailable)
// =====================================================================

/** @var PDO|null $pdo */
$haveDb = isset($pdo) && $pdo instanceof PDO;
if ($haveDb) {
    try { $pdo->query('SELECT 1 FROM integration_connections LIMIT 1'); }
    catch (Throwable $e) { $haveDb = false; }
}
if (!$haveDb) {
    skip('DB-backed suite', 'local development database not available (3308)');
    echo "\n{$passed} passed, {$failed} failed, {$skipped} skipped\n";
    exit($failed > 0 ? 1 : 0);
}

// New mapping columns must exist; run the migration when absent.
try { $pdo->query('SELECT upstream_missing_count FROM integration_entity_mappings LIMIT 1'); }
catch (Throwable $e) { require __DIR__ . '/../migrations/2026_12_10_delete_reconcile.php'; }

// Self-provisioned fixtures: never borrow "the first practice" - in scratch
// databases that row belongs to a concurrently running test whose cleanup
// deletes it mid-run (practices -> integration_connections is CASCADE).
$suffix = bin2hex(random_bytes(5));
$pdo->prepare("INSERT INTO users (email, role, is_active, created_at) VALUES (:e, 'user', 1, NOW())")
    ->execute(['e' => "fxrecon-{$suffix}@test.invalid"]);
$fxUserId = (int)$pdo->lastInsertId();
$pdo->prepare("INSERT INTO practices (practice_id, practice_name, created_by, is_active, created_at)
               VALUES (:ext, 'Reconcile Fixture', :u, 1, NOW())")
    ->execute(['ext' => "fx-recon-{$suffix}", 'u' => $fxUserId]);
$practiceId = (int)$pdo->lastInsertId();

$fx = ['connections' => [], 'cases' => [], 'alerts_conn' => [], 'practices' => [$practiceId], 'users' => [$fxUserId]];

function fxConnection(PDO $pdo, int $practiceId, string $provider, array $config): int {
    $pdo->prepare("
        INSERT INTO integration_connections
            (practice_id, provider, status, sync_enabled, config_json, created_at, updated_at)
        VALUES (:p, :prov, 'active', 1, :cfg, NOW(), NOW())
    ")->execute([':p' => $practiceId, ':prov' => $provider, ':cfg' => json_encode($config)]);
    return (int)$pdo->lastInsertId();
}
function fxMapping(PDO $pdo, int $connectionId, string $externalId, string $caseId): void {
    $pdo->prepare("
        INSERT INTO integration_entity_mappings
            (connection_id, entity_type, external_id, internal_type, internal_id)
        VALUES (:c, 'case', :e, 'case', :iid)
    ")->execute([':c' => $connectionId, ':e' => $externalId, ':iid' => $caseId]);
}
function fxCase(PDO $pdo, int $practiceId, string $caseId): void {
    $pdo->prepare("
        INSERT INTO cases_cache (case_id, practice_id, patient_first_name, patient_last_name,
            status, case_type, created_by_user_id, created_at, updated_at)
        VALUES (:id, :p, 'Recon', 'Fixture', 'Originated', 'Crown', 99999, NOW(), NOW())
    ")->execute([':id' => $caseId, ':p' => $practiceId]);
}
function mappingRow(PDO $pdo, int $connectionId, string $externalId): ?array {
    $s = $pdo->prepare("SELECT * FROM integration_entity_mappings WHERE connection_id=:c AND external_id=:e");
    $s->execute([':c' => $connectionId, ':e' => $externalId]);
    $r = $s->fetch(PDO::FETCH_ASSOC);
    return $r ?: null;
}

// Stub adapter: per-external-id canned verdicts; records every call.
class ReconcileStubAdapter {
    public $verdicts = []; // external_id(int) => 'exists'|'missing'|category
    public $calls = [];
    /** Positive-control verdict: 'ok' or an OpenDentalApiException category. */
    public $control = 'ok';
    public $controlCalls = 0;
    public $controlSleepMs = 0;
    public function verifyApiReadable(array $credentials): bool {
        $this->controlCalls++;
        if ($this->controlSleepMs > 0) { usleep($this->controlSleepMs * 1000); }
        if ($this->control === 'ok') { return true; }
        throw new OpenDentalApiException($this->control, 500, '/labcases');
    }
    public function verifyLabCaseExists(array $credentials, int $num): bool {
        $this->calls[] = $num;
        $v = $this->verdicts[$num] ?? 'exists';
        // Sequenced verdicts (array) are consumed one per call so tests can
        // script transient-then-recover behavior for inline-retry coverage.
        if (is_array($v)) {
            $v = count($v) > 1 ? array_shift($this->verdicts[$num]) : $v[0];
        }
        if ($v === 'exists') { return true; }
        $e = new OpenDentalApiException($v === 'missing' ? 'not_found' : $v, 500, "/labcases/{$num}");
        if ($v === 'rate_limited') { $e->retryAfterSeconds = 60; }
        throw $e;
    }
}

// Fast knobs for the DB suite (restored implicitly when the process ends).
putenv('OD_DELETE_RECONCILE_DELAY_MS=0');
putenv('OD_DELETE_RECONCILE_TIME_BUDGET=60');
putenv('OD_DELETE_RECONCILE_INTERVAL_SEC=0');
putenv('OD_DELETE_RECONCILE_BATCH=20');
putenv('OD_DELETE_RECONCILE_RECONFIRM_GAP=43200');
putenv('OD_DELETE_RECONCILE_CONFIRMATIONS=2');
putenv('OD_DELETE_RECONCILE_RETRY_DELAY_MS=1');
putenv('OD_DELETE_RECONCILE_CONTINUE_SEC=900');

try {
    // --- B1: internal-channel suppression + enrichment ---
    $cid = fxConnection($pdo, $practiceId, 'test_notify_provider',
        ['notifications' => ['channel' => 'internal'], 'secret_field' => 'SUPERSECRETVALUE']);
    $fx['connections'][] = $cid;

    markerReset($logFile);
    IntegrationAlerts::raise($pdo, $cid, $practiceId, 'test_type', 'warning',
        'Test alert', 'Body', null, ['category' => 'network', 'consecutive' => 5, 'duration_s' => 900]);
    $lines = markerLines($logFile);
    $joined = implode("\n", $lines);
    ok('internal channel emits suppressed marker', strpos($joined, '[IntegrationSuppressedAlert]') !== false);
    ok('suppressed marker lacks the external tag literal',
        strpos($joined, '[IntegrationAlert] type=') === false, 'GCP policy literal must not match');
    ok('marker enriched with provider/category/count/duration',
        strpos($joined, 'provider=test_notify_provider') !== false
        && strpos($joined, 'category=network') !== false
        && strpos($joined, 'consecutive=5') !== false
        && strpos($joined, 'duration_s=900') !== false
        && strpos($joined, 'practice_name=') !== false);
    ok('marker is credential-free', strpos($joined, 'SUPERSECRETVALUE') === false);
    $row = $pdo->query("SELECT * FROM integration_admin_alerts WHERE connection_id={$cid} AND alert_type='test_type'")->fetch(PDO::FETCH_ASSOC);
    ok('suppressed connection still records the alert row', (bool)$row);
    $fx['alerts_conn'][] = $cid;

    // External (default) channel emits the real marker.
    $cid2 = fxConnection($pdo, $practiceId, 'test_notify_provider2', []);
    $fx['connections'][] = $cid2;
    markerReset($logFile);
    IntegrationAlerts::raise($pdo, $cid2, $practiceId, 'test_type2', 'critical', 'Cust alert', 'Body');
    $joined = implode("\n", markerLines($logFile));
    ok('external channel emits [IntegrationAlert] marker',
        strpos($joined, '[IntegrationAlert] type=test_type2') !== false);
    $fx['alerts_conn'][] = $cid2;

    // Dedup: second raise bumps occurrence_count, one row only.
    IntegrationAlerts::raise($pdo, $cid2, $practiceId, 'test_type2', 'critical', 'Cust alert', 'Body2');
    $n = $pdo->query("SELECT COUNT(*) FROM integration_admin_alerts WHERE connection_id={$cid2} AND alert_type='test_type2'")->fetchColumn();
    $occ = $pdo->query("SELECT occurrence_count FROM integration_admin_alerts WHERE connection_id={$cid2} AND alert_type='test_type2'")->fetchColumn();
    ok('repeated raise dedups to one row', (int)$n === 1 && (int)$occ === 2);

    // Notification materiality: an unchanged recurrence never re-emits,
    // even after the cooldown expires; material changes do re-emit.
    $hasMarker = function (string $file): bool {
        foreach (markerLines($file) as $l) {
            if (strpos($l, '[IntegrationAlert]') !== false) return true;
        }
        return false;
    };
    // Force cooldown expiry, then re-raise the IDENTICAL condition.
    $pdo->exec("UPDATE integration_admin_alerts SET cooldown_until = NULL WHERE connection_id={$cid2}");
    markerReset($logFile);
    IntegrationAlerts::raise($pdo, $cid2, $practiceId, 'test_type2', 'critical', 'Cust alert', 'Body2');
    ok('unchanged recurrence stays silent after cooldown expiry', !$hasMarker($logFile));

    // Material change: a different message (e.g. count grew) re-emits.
    IntegrationAlerts::raise($pdo, $cid2, $practiceId, 'test_type2', 'critical', 'Cust alert', 'Body2 - now 3 item(s)');
    ok('changed recurrence content re-emits', $hasMarker($logFile));

    // After that emission the cooldown is re-armed; clearing it and
    // re-raising identical content must stay silent again.
    $pdo->exec("UPDATE integration_admin_alerts SET cooldown_until = NULL WHERE connection_id={$cid2}");
    markerReset($logFile);
    IntegrationAlerts::raise($pdo, $cid2, $practiceId, 'test_type2', 'critical', 'Cust alert', 'Body2 - now 3 item(s)');
    ok('steady worsened state does not keep re-emitting', !$hasMarker($logFile));

    // Severity escalation with unchanged message is material.
    IntegrationAlerts::raise($pdo, $cid2, $practiceId, 'test_type2', 'info', 'Cust alert', 'Body2 - now 3 item(s)');
    markerReset($logFile);
    IntegrationAlerts::raise($pdo, $cid2, $practiceId, 'test_type2', 'warning', 'Cust alert', 'Body2 - now 3 item(s)');
    ok('severity escalation re-emits even with unchanged message', $hasMarker($logFile));

    // Acknowledged alerts follow the same rule: silent while unchanged,
    // still notified when the condition materially changes.
    $pdo->exec("UPDATE integration_admin_alerts SET status = 'acknowledged', cooldown_until = NULL WHERE connection_id={$cid2}");
    markerReset($logFile);
    IntegrationAlerts::raise($pdo, $cid2, $practiceId, 'test_type2', 'warning', 'Cust alert', 'Body2 - now 3 item(s)');
    ok('acknowledged unchanged condition stays silent', !$hasMarker($logFile));
    IntegrationAlerts::raise($pdo, $cid2, $practiceId, 'test_type2', 'warning', 'Cust alert', 'Body2 - now 4 item(s)');
    ok('acknowledged material change still notifies', $hasMarker($logFile));
    $n2 = $pdo->query("SELECT COUNT(*) FROM integration_admin_alerts WHERE connection_id={$cid2} AND alert_type='test_type2'")->fetchColumn();
    ok('acknowledged recurrence still dedups to one row', (int)$n2 === 1);
    // restore open status for any later use
    $pdo->exec("UPDATE integration_admin_alerts SET status = 'open' WHERE connection_id={$cid2}");

    // --- B2: deletion reconciliation ---
    $cidR = fxConnection($pdo, $practiceId, 'open_dental', []);
    $fx['connections'][] = $cidR;
    $connR = IntegrationManager::findConnection($pdo, $cidR);
    $adapter = new ReconcileStubAdapter();

    $mk = function (int $num) use ($pdo, $practiceId, $cidR, &$fx) {
        $caseId = 'rcon' . $num . substr(bin2hex(random_bytes(4)), 0, 6);
        fxCase($pdo, $practiceId, $caseId);
        $fx['cases'][] = $caseId;
        fxMapping($pdo, $cidR, (string)$num, $caseId);
        return $caseId;
    };

    // exists -> nothing changes
    $mk(71001);
    $adapter->verdicts[71001] = 'exists';
    $r = IntegrationDeleteReconcile::reconcileConnection($pdo, $connR, $adapter, []);
    $m = mappingRow($pdo, $cidR, '71001');
    ok('existing case: verified, no missing count',
        $r['verified'] === 1 && (int)$m['upstream_missing_count'] === 0 && $m['source_deleted_at'] === null);

    // first 404 -> count 1, not marked
    $caseKeep = $mk(71002);
    $adapter->verdicts[71002] = 'missing';
    $r = IntegrationDeleteReconcile::reconcileConnection($pdo, $connR, $adapter, []);
    $m = mappingRow($pdo, $cidR, '71002');
    ok('first missing observation increments, does not mark',
        $r['missing'] === 1 && (int)$m['upstream_missing_count'] === 1 && $m['source_deleted_at'] === null);

    // same-gap re-observation does not stack (idempotent within gap)
    $r = IntegrationDeleteReconcile::reconcileConnection($pdo, $connR, $adapter, []);
    $m = mappingRow($pdo, $cidR, '71002');
    ok('re-observation inside reconfirm gap does not stack',
        (int)$m['upstream_missing_count'] === 1);

    // spaced second observation -> confirmed -> source_deleted_at set
    $pdo->exec("UPDATE integration_entity_mappings SET upstream_missing_checked_at = DATE_SUB(NOW(), INTERVAL 13 HOUR) WHERE connection_id={$cidR} AND external_id='71002'");
    // cursor reset so the same mapping is revisited
    $connR['config_json'] = json_encode(['delete_reconcile' => ['cursor' => 0]]);
    $r = IntegrationDeleteReconcile::reconcileConnection($pdo, $connR, $adapter, []);
    $m = mappingRow($pdo, $cidR, '71002');
    ok('spaced second missing -> confirmed + source_deleted_at',
        $r['confirmed'] >= 1 && $m['source_deleted_at'] !== null);
    ok('mapping row is PRESERVED after marking', $m !== false);
    $caseRow = $pdo->query("SELECT status FROM cases_cache WHERE case_id='{$caseKeep}'")->fetch(PDO::FETCH_ASSOC);
    ok('DentaTrak case row untouched (status preserved)',
        $caseRow && $caseRow['status'] === 'Originated');
    $al = $pdo->query("SELECT * FROM integration_admin_alerts WHERE connection_id={$cidR} AND alert_type='" . IntegrationDeleteReconcile::ALERT_CONFIRMED . "'")->fetch(PDO::FETCH_ASSOC);
    ok('confirmation emits resolved info alert', $al && $al['status'] === 'resolved' && $al['severity'] === 'info');

    // reappearing case resets the counter (transient 404)
    $mk(71003);
    $adapter->verdicts[71003] = 'missing';
    $connR['config_json'] = json_encode(['delete_reconcile' => ['cursor' => 0]]);
    IntegrationDeleteReconcile::reconcileConnection($pdo, $connR, $adapter, []);
    $pdo->exec("UPDATE integration_entity_mappings SET upstream_missing_checked_at = DATE_SUB(NOW(), INTERVAL 13 HOUR) WHERE connection_id={$cidR} AND external_id='71003'");
    $adapter->verdicts[71003] = 'exists';
    $connR['config_json'] = json_encode(['delete_reconcile' => ['cursor' => 0]]);
    IntegrationDeleteReconcile::reconcileConnection($pdo, $connR, $adapter, []);
    $m = mappingRow($pdo, $cidR, '71003');
    ok('transient 404 resets counter when record reappears',
        (int)$m['upstream_missing_count'] === 0 && $m['source_deleted_at'] === null);

    // --- B3: transient abort + isolation + backoff ---
    // Second fixture uses a distinct provider (one connection per
    // practice/provider); reconcileConnection is provider-agnostic.
    $cidB = fxConnection($pdo, $practiceId, 'test_reconcile_b', []);
    $fx['connections'][] = $cidB;
    $connB = IntegrationManager::findConnection($pdo, $cidB);
    $mkB = function (int $num) use ($pdo, $practiceId, $cidB, &$fx) {
        $caseId = 'rcon' . $num . substr(bin2hex(random_bytes(4)), 0, 6);
        fxCase($pdo, $practiceId, $caseId);
        $fx['cases'][] = $caseId;
        fxMapping($pdo, $cidB, (string)$num, $caseId);
    };
    $mkB(72001); $mkB(72002); $mkB(72003);
    $adapterB = new ReconcileStubAdapter();
    $adapterB->verdicts = [72001 => 'exists', 72002 => 'network', 72003 => 'exists'];
    $r = IntegrationDeleteReconcile::reconcileConnection($pdo, $connB, $adapterB, []);
    $cfgB = IntegrationDeleteReconcile::reconcileConfig(IntegrationManager::findConnection($pdo, $cidB));
    ok('persistent network failure aborts pass with backoff',
        $r['aborted'] === true && !empty($cfgB['resume_at']) && !empty($cfgB['last_error']));
    ok('abort did not verify the third mapping',
        !in_array(72003, $adapterB->calls, true));
    $attempts72002 = count(array_filter($adapterB->calls, fn($n) => $n === 72002));
    ok('failing request was retried inline before aborting', $attempts72002 === 2, (string)$attempts72002);
    $al = $pdo->query("SELECT * FROM integration_admin_alerts WHERE connection_id={$cidB} AND alert_type='" . IntegrationDeleteReconcile::ALERT_FAILING . "'")->fetch(PDO::FETCH_ASSOC);
    ok('individual aborted pass raises NO alert (transient noise tolerated)', !$al);
    ok('abort increments consecutive_aborts bookkeeping', (int)($cfgB['consecutive_aborts'] ?? 0) === 1);

    // A sporadic single failure recovers inline: the pass continues
    // without aborting and the mapping verifies on the second attempt.
    $connB = IntegrationManager::findConnection($pdo, $cidB);
    $connB['config_json'] = json_encode(['delete_reconcile' => ['cursor' => 0]]);
    $adapterB->verdicts = [72001 => ['network', 'exists'], 72002 => 'exists', 72003 => 'exists'];
    $adapterB->calls = [];
    $r = IntegrationDeleteReconcile::reconcileConnection($pdo, $connB, $adapterB, []);
    ok('sporadic transient recovers inline - pass not aborted',
        $r['aborted'] === false && $r['verified'] === 3, json_encode($r));
    $attempts72001 = count(array_filter($adapterB->calls, fn($n) => $n === 72001));
    ok('recovery used exactly one inline retry', $attempts72001 === 2, (string)$attempts72001);
    $cfgB = IntegrationDeleteReconcile::reconcileConfig(IntegrationManager::findConnection($pdo, $cidB));
    ok('successful pass resets consecutive_aborts', (int)($cfgB['consecutive_aborts'] ?? -1) === 0);

    // rate_limited honors Retry-After in resume_at (persistent: inline
    // retry is also rate-limited, then the pass aborts)
    $connB = IntegrationManager::findConnection($pdo, $cidB);
    $connB['config_json'] = json_encode(['delete_reconcile' => ['cursor' => 0]]);
    $adapterB->verdicts = [72001 => 'rate_limited'];
    IntegrationDeleteReconcile::reconcileConnection($pdo, $connB, $adapterB, []);
    $cfgB = IntegrationDeleteReconcile::reconcileConfig(IntegrationManager::findConnection($pdo, $cidB));
    $delta = strtotime((string)$cfgB['resume_at']) - time();
    ok('rate limit resume_at honors Retry-After (~60s)', $delta > 30 && $delta < 120);

    // sweep completion resolves the stall/failure alert (seeded below)
    $connB = IntegrationManager::findConnection($pdo, $cidB);
    $connB['config_json'] = json_encode(['delete_reconcile' => ['cursor' => 0, 'resume_at' => null]]);
    $adapterB->verdicts = [72001 => 'exists', 72002 => 'exists', 72003 => 'exists'];
    IntegrationDeleteReconcile::reconcileConnection($pdo, $connB, $adapterB, []);
    $al = $pdo->query("SELECT status FROM integration_admin_alerts WHERE connection_id={$cidB} AND alert_type='" . IntegrationDeleteReconcile::ALERT_FAILING . "' AND status='open'")->fetchColumn();
    ok('clean completing sweep leaves no failing alert', !$al);

    // --- B4: bounded batch + cursor resume ---
    putenv('OD_DELETE_RECONCILE_BATCH=2');
    $mkB(72010); $mkB(72011);
    $connB['config_json'] = json_encode(['delete_reconcile' => ['cursor' => 0]]);
    $adapterB->verdicts = [];
    $adapterB->calls = [];
    $r = IntegrationDeleteReconcile::reconcileConnection($pdo, $connB, $adapterB, []);
    ok('batch bound caps per-pass verification', $r['verified'] === 2 && $r['sweep_complete'] === false);
    $cfgB = IntegrationDeleteReconcile::reconcileConfig(IntegrationManager::findConnection($pdo, $cidB));
    ok('cursor persisted for resume', (int)$cfgB['cursor'] > 0);
    $connB = IntegrationManager::findConnection($pdo, $cidB);
    $r = IntegrationDeleteReconcile::reconcileConnection($pdo, $connB, $adapterB, []);
    $connB = IntegrationManager::findConnection($pdo, $cidB);
    $r2 = IntegrationDeleteReconcile::reconcileConnection($pdo, $connB, $adapterB, []);
    ok('resumed passes finish the sweep (bounded batching is resumable)',
        $r['sweep_complete'] === true || $r2['sweep_complete'] === true);
    putenv('OD_DELETE_RECONCILE_BATCH=20');

    // --- B5: processDue gating (completion-keyed scheduling) ---
    // A COMPLETED sweep waits out the daily interval...
    IntegrationManager::updateConfigBlock($pdo, $cidR, 'delete_reconcile',
        ['cursor' => 0, 'sweep_active' => 0, 'sweep_started_at' => null, 'resume_at' => null,
         'last_run_at' => gmdate('Y-m-d H:i:s', time() - 90000),
         'last_completed_at' => gmdate('Y-m-d H:i:s', time() - 3600)]);
    putenv('OD_DELETE_RECONCILE_INTERVAL_SEC=86400');
    $s = IntegrationDeleteReconcile::processDue($pdo, fn($c) => $adapter, fn($c) => []);
    ok('completed sweep inside the daily interval is skipped', $s['skipped_fresh'] >= 1);

    // ...but an INCOMPLETE sweep continues at the continuation cadence,
    // never the daily interval - the completion guarantee. A pass 16
    // minutes ago with a mid-sweep cursor must run now even though the
    // daily interval is nowhere near elapsed.
    IntegrationManager::updateConfigBlock($pdo, $cidR, 'delete_reconcile',
        ['cursor' => 5, 'sweep_active' => 1, 'resume_at' => null,
         'last_run_at' => gmdate('Y-m-d H:i:s', time() - 960),
         'last_completed_at' => gmdate('Y-m-d H:i:s', time() - 90000)]);
    $s = IntegrationDeleteReconcile::processDue($pdo, fn($c) => $adapter, fn($c) => []);
    ok('incomplete sweep continues at continuation cadence (completion guarantee)',
        $s['checked'] >= 1, json_encode($s));

    // An incomplete sweep whose last pass is inside the continuation
    // cadence still waits.
    IntegrationManager::updateConfigBlock($pdo, $cidR, 'delete_reconcile',
        ['cursor' => 5, 'sweep_active' => 1, 'resume_at' => null,
         'last_run_at' => gmdate('Y-m-d H:i:s', time() - 120),
         'last_completed_at' => gmdate('Y-m-d H:i:s', time() - 90000)]);
    $s = IntegrationDeleteReconcile::processDue($pdo, fn($c) => $adapter, fn($c) => []);
    ok('incomplete sweep inside continuation cadence is skipped', $s['skipped_fresh'] >= 1);

    // A completed sweep past the daily interval starts a fresh sweep.
    IntegrationManager::updateConfigBlock($pdo, $cidR, 'delete_reconcile',
        ['cursor' => 0, 'sweep_active' => 0, 'sweep_started_at' => null, 'resume_at' => null,
         'last_run_at' => gmdate('Y-m-d H:i:s', time() - 90000),
         'last_completed_at' => gmdate('Y-m-d H:i:s', time() - 90000)]);
    $s = IntegrationDeleteReconcile::processDue($pdo, fn($c) => $adapter, fn($c) => []);
    ok('completed sweep past the daily interval runs again', $s['checked'] >= 1, json_encode($s));
    putenv('OD_DELETE_RECONCILE_INTERVAL_SEC=0');

    // deferred resume_at -> deferred
    IntegrationManager::updateConfigBlock($pdo, $cidR, 'delete_reconcile',
        ['last_run_at' => gmdate('Y-m-d H:i:s', time() - 90000), 'resume_at' => gmdate('Y-m-d H:i:s', time() + 600)]);
    $s = IntegrationDeleteReconcile::processDue($pdo, fn($c) => $adapter, fn($c) => []);
    ok('resume_at defers the connection', $s['deferred'] >= 1);

    // concurrent worker: second PDO holds the lock -> 'locked'
    IntegrationManager::updateConfigBlock($pdo, $cidR, 'delete_reconcile',
        ['last_run_at' => gmdate('Y-m-d H:i:s', time() - 90000), 'resume_at' => null]);
    $pdo2 = null;
    try {
        global $appConfig;
        $pdo2 = new PDO(
            "mysql:host={$appConfig['db_host']};port={$appConfig['db_port']};dbname={$appConfig['db_name']};charset=utf8mb4",
            $appConfig['db_user'], $appConfig['db_password'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo2->prepare("SELECT GET_LOCK(:n, 0)")->execute([':n' => 'od_delete_reconcile_' . $cidR]);
        $s = IntegrationDeleteReconcile::processDue($pdo, fn($c) => $adapter, fn($c) => []);
        ok('concurrent worker sees lock contention', $s['locked'] >= 1);
    } catch (Throwable $e) {
        skip('concurrent worker lock test', 'second DB connection unavailable: ' . $e->getMessage());
    } finally {
        if ($pdo2 instanceof PDO) {
            $pdo2->exec("SELECT RELEASE_LOCK('od_delete_reconcile_{$cidR}')");
        }
    }

    // --- B6: positive control ---
    // A connection whose reads are broken (auth/permission/API change)
    // must not trust ANY 404: the pass aborts before checking a single
    // mapping, so deletion counters can never accumulate during an outage.
    $cidC = fxConnection($pdo, $practiceId, 'test_reconcile_c', []);
    $fx['connections'][] = $cidC;
    $connC = IntegrationManager::findConnection($pdo, $cidC);
    fxCase($pdo, $practiceId, $caseC = 'rconC1' . substr(bin2hex(random_bytes(4)), 0, 6));
    $fx['cases'][] = $caseC;
    fxMapping($pdo, $cidC, '73001', $caseC);
    $adapterC = new ReconcileStubAdapter();
    $adapterC->verdicts[73001] = 'missing'; // everything would 404 anyway
    $adapterC->control = 'auth';
    $r = IntegrationDeleteReconcile::reconcileConnection($pdo, $connC, $adapterC, []);
    $m = mappingRow($pdo, $cidC, '73001');
    ok('failed positive control aborts before any record check',
        $r['aborted'] === true && $adapterC->calls === [] && (int)$m['upstream_missing_count'] === 0);
    $al = $pdo->query("SELECT * FROM integration_admin_alerts WHERE connection_id={$cidC} AND alert_type='" . IntegrationDeleteReconcile::ALERT_FAILING . "'")->fetch(PDO::FETCH_ASSOC);
    ok('control failure raises NO alert (transient noise tolerated)', !$al);

    // List endpoint itself gone (API rework) -> no_positive_control.
    $connC = IntegrationManager::findConnection($pdo, $cidC);
    $connC['config_json'] = json_encode(['delete_reconcile' => ['cursor' => 0, 'resume_at' => null]]);
    $adapterC->control = 'not_found';
    $r = IntegrationDeleteReconcile::reconcileConnection($pdo, $connC, $adapterC, []);
    $cfgC = IntegrationDeleteReconcile::reconcileConfig(IntegrationManager::findConnection($pdo, $cidC));
    ok('list-endpoint 404 aborts as no_positive_control with long backoff',
        $r['aborted'] === true && strpos((string)$cfgC['last_error'], 'no_positive_control') !== false
        && strtotime((string)$cfgC['resume_at']) - time() > 3600);

    // Healthy control + genuine deletion -> normal counting resumes.
    $connC = IntegrationManager::findConnection($pdo, $cidC);
    $connC['config_json'] = json_encode(['delete_reconcile' => ['cursor' => 0, 'resume_at' => null]]);
    $adapterC->control = 'ok';
    $r = IntegrationDeleteReconcile::reconcileConnection($pdo, $connC, $adapterC, []);
    $m = mappingRow($pdo, $cidC, '73001');
    ok('healthy control lets missing observations count normally',
        $r['aborted'] === false && (int)$m['upstream_missing_count'] === 1);

    // --- B6b: stall-aware alerting lifecycle ---
    // Excessive reconciliation age with no recent verified progress is the
    // only failing-alert condition; transient aborts alone never raise.
    $cidS = fxConnection($pdo, $practiceId, 'test_reconcile_s', []);
    $fx['connections'][] = $cidS;
    fxCase($pdo, $practiceId, $caseS = 'rconS1' . substr(bin2hex(random_bytes(4)), 0, 6));
    $fx['cases'][] = $caseS;
    fxMapping($pdo, $cidS, '75001', $caseS);
    $adapterS = new ReconcileStubAdapter();
    $adapterS->verdicts = [75001 => 'network'];

    // Aged completion + stale progress + aborting pass -> stall warning.
    IntegrationManager::updateConfigBlock($pdo, $cidS, 'delete_reconcile', [
        'cursor' => 0, 'sweep_active' => 1, 'resume_at' => null,
        'last_completed_at' => gmdate('Y-m-d H:i:s', time() - 180000), // 50h
        'last_progress_at'  => gmdate('Y-m-d H:i:s', time() - 90000),  // 25h
        'sweep_started_at'  => gmdate('Y-m-d H:i:s', time() - 20000),
    ]);
    $connS = IntegrationManager::findConnection($pdo, $cidS);
    $r = IntegrationDeleteReconcile::reconcileConnection($pdo, $connS, $adapterS, []);
    $al = $pdo->query("SELECT * FROM integration_admin_alerts WHERE connection_id={$cidS} AND alert_type='" . IntegrationDeleteReconcile::ALERT_FAILING . "'")->fetch(PDO::FETCH_ASSOC);
    ok('aged completion + no recent progress raises stall warning',
        $r['aborted'] === true && $al && $al['status'] === 'open' && $al['severity'] === 'warning');
    ok('stall alert title is the stable stalled label',
        $al && $al['title'] === 'Deletion reconciliation stalled', (string)($al['title'] ?? ''));
    ok('stall message carries no volatile error excerpts',
        $al && strpos((string)$al['message'], 'network') === false
            && strpos((string)$al['message'], 'stopped early') === false);

    // Recurrence dedups to one row even though passes keep failing.
    IntegrationManager::updateConfigBlock($pdo, $cidS, 'delete_reconcile', ['resume_at' => null]);
    $connS = IntegrationManager::findConnection($pdo, $cidS);
    IntegrationDeleteReconcile::reconcileConnection($pdo, $connS, $adapterS, []);
    $n = $pdo->query("SELECT COUNT(*) FROM integration_admin_alerts WHERE connection_id={$cidS} AND alert_type='" . IntegrationDeleteReconcile::ALERT_FAILING . "'")->fetchColumn();
    $occ = $pdo->query("SELECT occurrence_count FROM integration_admin_alerts WHERE connection_id={$cidS} AND alert_type='" . IntegrationDeleteReconcile::ALERT_FAILING . "'")->fetchColumn();
    ok('repeated stall evaluation dedups to one row', (int)$n === 1 && (int)$occ >= 2);

    // Recent verified progress suppresses the raise even when completion
    // is aged - the sweep is completing late, not stalled.
    $pdo->exec("DELETE FROM integration_admin_alerts WHERE connection_id={$cidS}");
    IntegrationManager::updateConfigBlock($pdo, $cidS, 'delete_reconcile', [
        'resume_at' => null,
        'last_progress_at' => gmdate('Y-m-d H:i:s', time() - 3600), // 1h - recent
    ]);
    $connS = IntegrationManager::findConnection($pdo, $cidS);
    IntegrationDeleteReconcile::reconcileConnection($pdo, $connS, $adapterS, []);
    $al = $pdo->query("SELECT * FROM integration_admin_alerts WHERE connection_id={$cidS} AND alert_type='" . IntegrationDeleteReconcile::ALERT_FAILING . "'")->fetch(PDO::FETCH_ASSOC);
    ok('recent progress suppresses the stall alert', !$al);

    // Fresh completion age never alerts even with zero progress.
    IntegrationManager::updateConfigBlock($pdo, $cidS, 'delete_reconcile', [
        'resume_at' => null,
        'last_completed_at' => gmdate('Y-m-d H:i:s', time() - 3600),
        'last_progress_at' => null,
    ]);
    $connS = IntegrationManager::findConnection($pdo, $cidS);
    IntegrationDeleteReconcile::reconcileConnection($pdo, $connS, $adapterS, []);
    $al = $pdo->query("SELECT * FROM integration_admin_alerts WHERE connection_id={$cidS} AND alert_type='" . IntegrationDeleteReconcile::ALERT_FAILING . "'")->fetch(PDO::FETCH_ASSOC);
    ok('fresh completion age never alerts', !$al);

    // Sweep completion resolves a standing stall alert + recovery record.
    IntegrationManager::updateConfigBlock($pdo, $cidS, 'delete_reconcile', [
        'cursor' => 0, 'sweep_active' => 1, 'resume_at' => null,
        'last_completed_at' => gmdate('Y-m-d H:i:s', time() - 180000),
        'last_progress_at' => gmdate('Y-m-d H:i:s', time() - 90000),
    ]);
    $connS = IntegrationManager::findConnection($pdo, $cidS);
    IntegrationDeleteReconcile::reconcileConnection($pdo, $connS, $adapterS, []);
    $openBefore = $pdo->query("SELECT COUNT(*) FROM integration_admin_alerts WHERE connection_id={$cidS} AND alert_type='" . IntegrationDeleteReconcile::ALERT_FAILING . "' AND status='open'")->fetchColumn();
    $adapterS->verdicts = [75001 => 'exists'];
    IntegrationManager::updateConfigBlock($pdo, $cidS, 'delete_reconcile', ['cursor' => 0, 'resume_at' => null]);
    $connS = IntegrationManager::findConnection($pdo, $cidS);
    $r = IntegrationDeleteReconcile::reconcileConnection($pdo, $connS, $adapterS, []);
    $openAfter = $pdo->query("SELECT COUNT(*) FROM integration_admin_alerts WHERE connection_id={$cidS} AND alert_type='" . IntegrationDeleteReconcile::ALERT_FAILING . "' AND status='open'")->fetchColumn();
    ok('sweep completion resolves the stall alert',
        (int)$openBefore === 1 && $r['sweep_complete'] === true && (int)$openAfter === 0,
        "before={$openBefore} after={$openAfter} complete=" . var_export($r['sweep_complete'], true));
    $rec = $pdo->query("SELECT COUNT(*) FROM integration_admin_alerts WHERE connection_id={$cidS} AND alert_type='deletion_reconcile_recovered'")->fetchColumn();
    ok('sweep completion emits a recovery record', (int)$rec >= 1);

    // --- B7: mass-missing cap ---
    // More than MAX_MISSING missing records in one pass aborts instead of
    // marking - an unexpectedly large missing set goes to a human.
    $cidD = fxConnection($pdo, $practiceId, 'test_reconcile_d', []);
    $fx['connections'][] = $cidD;
    $connD = IntegrationManager::findConnection($pdo, $cidD);
    foreach ([74001, 74002, 74003, 74004] as $num) {
        $c = 'rcon' . $num . substr(bin2hex(random_bytes(4)), 0, 6);
        fxCase($pdo, $practiceId, $c);
        $fx['cases'][] = $c;
        fxMapping($pdo, $cidD, (string)$num, $c);
    }
    $adapterD = new ReconcileStubAdapter();
    $adapterD->verdicts = [74001 => 'missing', 74002 => 'missing', 74003 => 'missing', 74004 => 'missing'];
    putenv('OD_DELETE_RECONCILE_MAX_MISSING=2');
    $r = IntegrationDeleteReconcile::reconcileConnection($pdo, $connD, $adapterD, []);
    $cfgD = IntegrationDeleteReconcile::reconcileConfig(IntegrationManager::findConnection($pdo, $cidD));
    $marked = (int)$pdo->query("SELECT COUNT(*) FROM integration_entity_mappings WHERE connection_id={$cidD} AND source_deleted_at IS NOT NULL")->fetchColumn();
    ok('mass-missing pass aborts and marks nothing',
        $r['aborted'] === true && strpos((string)$cfgD['last_error'], 'mass_missing') !== false && $marked === 0);
    ok('mass-missing abort did not check the remaining mapping',
        !in_array(74004, $adapterD->calls, true));
    putenv('OD_DELETE_RECONCILE_MAX_MISSING=5');

    // --- B8: stale-evidence invalidation on inbound activity ---
    // A proven live record clears BOTH the marker and the reconcile
    // counters - evidence can never stack across a retrieval.
    $pdo->exec("UPDATE integration_entity_mappings SET upstream_missing_count=1, upstream_missing_checked_at=NOW(), source_deleted_at=NOW()
                WHERE connection_id={$cidD} AND external_id='74001'");
    IntegrationEvents::clearDeletionEvidence($pdo, (int)$pdo->query(
        "SELECT id FROM integration_entity_mappings WHERE connection_id={$cidD} AND external_id='74001'")->fetchColumn());
    $m = mappingRow($pdo, $cidD, '74001');
    ok('inbound evidence clears marker + missing counters',
        (int)$m['upstream_missing_count'] === 0 && $m['upstream_missing_checked_at'] === null && $m['source_deleted_at'] === null);

    // --- B9: global worker budget ---
    // A slow first connection defers later ones to the next tick so the
    // sweep can never crowd out event drains. processDue only sweeps
    // provider='open_dental', so a second OD connection needs its own
    // fixture practice (one connection per practice/provider).
    $pid2 = null;
    try {
        $ownerId = (int)$pdo->query("SELECT created_by FROM practices WHERE id={$practiceId}")->fetchColumn();
        $pdo->prepare("INSERT INTO practices (practice_id, practice_name, created_by, created_at, updated_at)
                       VALUES (:pid, :pn, :cb, NOW(), NOW())")
            ->execute([':pid' => 'fx-recon-' . bin2hex(random_bytes(6)),
                       ':pn' => 'ReconcileBudgetFixture', ':cb' => $ownerId ?: 1]);
        $pid2 = (int)$pdo->lastInsertId();
        $fx['practices'][] = $pid2;
    } catch (Throwable $e) {
        $pid2 = 0;
    }
    if ($pid2 > 0) {
        putenv('OD_DELETE_RECONCILE_GLOBAL_BUDGET=1');
        $cidE = fxConnection($pdo, $pid2, 'open_dental', []);
        $fx['connections'][] = $cidE;
        $adapterB->controlSleepMs = 1200; // first (lower id) OD conn runs > 1s
        IntegrationManager::updateConfigBlock($pdo, $cidR, 'delete_reconcile',
            ['last_run_at' => null, 'resume_at' => null, 'cursor' => 0]);
        IntegrationManager::updateConfigBlock($pdo, $cidE, 'delete_reconcile',
            ['last_run_at' => null, 'resume_at' => null, 'cursor' => 0]);
        $byConn = function ($c) use ($cidR, $cidE, $adapterB, $adapterC) {
            return (int)$c['id'] === $cidE ? $adapterC : $adapterB;
        };
        $s = IntegrationDeleteReconcile::processDue($pdo, $byConn, fn($c) => []);
        ok('global budget defers later connections',
            $s['checked'] >= 1 && $s['budget_deferred'] >= 1);
        $adapterB->controlSleepMs = 0;
        putenv('OD_DELETE_RECONCILE_GLOBAL_BUDGET=240');
    } else {
        skip('global worker budget', 'could not create fixture practice');
    }

    // --- B10: projection visibility ---
    $proj = IntegrationDeleteReconcile::statusProjection(IntegrationManager::findConnection($pdo, $cidR));
    ok('statusProjection exposes run state', $proj === null || array_key_exists('last_run_at', $proj));

} finally {
    // ---- cleanup ----
    foreach ($fx['connections'] as $cid) {
        foreach (['integration_entity_mappings', 'integration_admin_alerts',
                  'integration_external_events', 'integration_subscription_health'] as $t) {
            try { $pdo->exec("DELETE FROM {$t} WHERE connection_id = {$cid}"); } catch (Throwable $e) {}
        }
        $pdo->exec("DELETE FROM integration_connections WHERE id = {$cid}");
    }
    foreach ($fx['cases'] as $c) {
        try {
            $pdo->prepare('DELETE FROM case_activity_log WHERE case_id = :id')->execute([':id' => $c]);
            $pdo->prepare('DELETE FROM case_updates WHERE case_id = :id')->execute([':id' => $c]);
            $pdo->prepare('DELETE FROM cases_cache WHERE case_id = :id')->execute([':id' => $c]);
        } catch (Throwable $e) {}
    }
    foreach ($fx['practices'] ?? [] as $pid) {
        try { $pdo->exec("DELETE FROM practices WHERE id = {$pid}"); } catch (Throwable $e) {}
    }
    foreach ($fx['users'] ?? [] as $uid) {
        try { $pdo->exec("DELETE FROM users WHERE id = {$uid}"); } catch (Throwable $e) {}
    }
    IntegrationManager::clearAdapterFactories();
    if (isset($logFile) && file_exists($logFile)) { @unlink($logFile); }
}

echo "\n{$passed} passed, {$failed} failed, {$skipped} skipped\n";
exit($failed > 0 ? 1 : 0);
