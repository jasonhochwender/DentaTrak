<?php
/**
 * config_json concurrency regression tests (Dec 2026 lost-update fix).
 *
 * The 8ab1443 deploy exposed a config_json lost-update race: writers did a
 * PHP read-modify-write of the WHOLE object, so any interleaved write
 * between the read and the write was silently clobbered (an internal
 * connection's subscription block was destroyed during internal-channel
 * designation).
 *
 * Covers:
 *  - patchConfigFields: single-statement JSON_SET - sibling keys/blocks
 *    survive an interleaved write issued from a second PDO session
 *  - updateConfigBlock / updateSubscriptionConfig / updateBackfillConfig /
 *    updateOutboundConfig delegate to the atomic helper
 *  - null-value deletes via $removeKeys (scan_poll savePollState semantics)
 *  - health_check writes (IntegrationHealth) cannot clobber notifications
 *  - recordToolbarLaunch: atomic first-write-only stamp (conditional
 *    UPDATE) - concurrent stamps keep the earliest timestamp
 *  - non-object / empty / NULL config_json seeds '{}' correctly
 *
 * Requires the local development database on port 3308; fixtures are
 * self-cleaning. SKIPs gracefully when the dev DB is unavailable.
 */

if (PHP_SAPI !== 'cli') {
    exit;
}

require_once __DIR__ . '/../api/appConfig.php';
require_once __DIR__ . '/../api/integrations/IntegrationManager.php';
require_once __DIR__ . '/../api/integrations/IntegrationEvents.php';
require_once __DIR__ . '/../api/integrations/IntegrationOutbound.php';
require_once __DIR__ . '/../api/integrations/OdPatientLaunch.php';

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

$practiceId = (int)$pdo->query('SELECT id FROM practices ORDER BY id LIMIT 1')->fetchColumn();
if ($practiceId <= 0) {
    skip('DB-backed suite', 'no practices in dev database');
    echo "\n{$passed} passed, {$failed} failed, {$skipped} skipped\n";
    exit($failed > 0 ? 1 : 0);
}

$fixtureIds = [];

$connSeq = 0;
function newConn(PDO $pdo, int $practiceId, array $config): int {
    global $connSeq;
    $stmt = $pdo->prepare("
        INSERT INTO integration_connections
            (practice_id, provider, status, sync_enabled, config_json, created_at, updated_at)
        VALUES (:p, :prov, 'active', 1, :cfg, NOW(), NOW())
    ");
    $stmt->execute([':p' => $practiceId, ':prov' => 'test_concurrency_' . (++$connSeq), ':cfg' => json_encode($config)]);
    return (int)$pdo->lastInsertId();
}
function newRawConn(PDO $pdo, int $practiceId, ?string $rawConfig): int {
    global $connSeq;
    $stmt = $pdo->prepare("
        INSERT INTO integration_connections
            (practice_id, provider, status, sync_enabled, config_json, created_at, updated_at)
        VALUES (:p, :prov, 'active', 1, :cfg, NOW(), NOW())
    ");
    $stmt->execute([':p' => $practiceId, ':prov' => 'test_concurrency_' . (++$connSeq), ':cfg' => $rawConfig]);
    return (int)$pdo->lastInsertId();
}
function readCfg(PDO $pdo, int $cid): array {
    $raw = $pdo->query("SELECT config_json FROM integration_connections WHERE id = {$cid}")->fetchColumn();
    $cfg = json_decode((string)$raw, true);
    return is_array($cfg) ? $cfg : [];
}

// Second PDO session for true interleaved-write simulation - opened by
// re-running appConfig's dev-DSN construction on a fresh handle.
$pdo2 = null;
try {
    $dsn2 = sprintf(
        'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
        $appConfig['db_host'], (int)$appConfig['db_port'], $appConfig['db_name']
    );
    $pdo2 = new PDO($dsn2, $appConfig['db_user'], $appConfig['db_password'], [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);
    $pdo2->query('SELECT 1');
} catch (Throwable $e) {
    $pdo2 = null;
}

$baseCfg = [
    'subscription' => [
        'enabled' => true, 'subscription_num' => 3, 'deleted_subscription_num' => 4,
        'callback_key_hash' => 'hash_abc', 'workstation' => 'All Workstations',
        'polling_seconds' => 60,
    ],
    'notifications' => ['channel' => 'internal'],
    'scan_poll' => ['cursor' => 'abc', 'seen' => 5],
];

try {
    // === 1: sibling keys survive an interleaved second-session write ===
    // The lost-update mechanism: session B reads the object, session A
    // JSON_SETs a field, session B's stale whole-object write destroys A's
    // field. With single-statement JSON_SET on BOTH sides there is no
    // stale whole-object write to lose.
    $cid = newConn($pdo, $practiceId, $baseCfg);
    $fixtureIds[] = $cid;

    IntegrationManager::patchConfigFields($pdo, $cid, 'subscription',
        ['polling_seconds' => 120]);
    if ($pdo2) {
        // Simulate the health worker's per-minute write from a second
        // connection - it must not drop 'notifications' or the hash.
        IntegrationManager::patchConfigFields($pdo2, $cid, 'health_check',
            ['last_check_at' => '2026-12-11 00:00:01']);
    }
    $cfg = readCfg($pdo, $cid);
    ok('JSON_SET write preserves notifications block',
        ($cfg['notifications']['channel'] ?? null) === 'internal');
    ok('JSON_SET write preserves subscription block',
        ($cfg['subscription']['callback_key_hash'] ?? null) === 'hash_abc'
        && (int)($cfg['subscription']['subscription_num'] ?? 0) === 3
        && (int)($cfg['subscription']['polling_seconds'] ?? 0) === 120);
    ok('interleaved second-session write lands alongside',
        ($cfg['health_check']['last_check_at'] ?? null) === '2026-12-11 00:00:01'
        || !$pdo2);

    // === 2: the internal designation survives a health-sweep write ===
    // Exact deploy scenario: channel='internal' set, then the health
    // worker's bookkeeping write lands - channel must persist.
    IntegrationManager::updateConfigBlock($pdo, $cid, 'notifications', ['channel' => 'internal']);
    if ($pdo2) {
        IntegrationManager::patchConfigFields($pdo2, $cid, 'subscription.health_check', [
            'last_check_at' => '2026-12-11 00:00:02',
            'consecutive_failures' => 0,
        ]);
        IntegrationManager::patchConfigFields($pdo2, $cid, 'health_check', [
            'last_check_at' => '2026-12-11 00:00:02',
        ]);
    }
    $cfg = readCfg($pdo, $cid);
    ok('internal notification designation persists across health sweep',
        ($cfg['notifications']['channel'] ?? null) === 'internal');
    ok('health sweep fields written',
        ($cfg['subscription']['health_check']['last_check_at'] ?? null) === '2026-12-11 00:00:02'
        && ($cfg['health_check']['last_check_at'] ?? null) === '2026-12-11 00:00:02'
        || !$pdo2);

    // === 3: updateSubscriptionConfig delegates to atomic helper ===
    IntegrationEvents::updateSubscriptionConfig($pdo, $cid, ['last_repair_at' => '2026-12-11 01:00:00']);
    $cfg = readCfg($pdo, $cid);
    ok('updateSubscriptionConfig writes field',
        ($cfg['subscription']['last_repair_at'] ?? null) === '2026-12-11 01:00:00');
    ok('updateSubscriptionConfig preserves siblings',
        ($cfg['subscription']['callback_key_hash'] ?? null) === 'hash_abc'
        && ($cfg['notifications']['channel'] ?? null) === 'internal');

    // === 4: updateBackfillConfig + updateOutboundConfig ===
    IntegrationEvents::updateBackfillConfig($pdo, $cid, ['phase' => 'backfill', 'cursor' => 'x1']);
    IntegrationOutbound::updateOutboundConfig($pdo, $cid, ['last_send_at' => '2026-12-11 02:00:00']);
    $cfg = readCfg($pdo, $cid);
    ok('updateBackfillConfig writes block field',
        ($cfg['backfill']['phase'] ?? null) === 'backfill'
        && ($cfg['backfill']['cursor'] ?? null) === 'x1');
    ok('updateOutboundConfig writes block field',
        ($cfg['outbound']['last_send_at'] ?? null) === '2026-12-11 02:00:00');
    ok('block writes preserve all siblings',
        ($cfg['subscription']['callback_key_hash'] ?? null) === 'hash_abc'
        && ($cfg['notifications']['channel'] ?? null) === 'internal'
        && ($cfg['scan_poll']['cursor'] ?? null) === 'abc');

    // === 5: scan_poll remove semantics (savePollState delete) ===
    IntegrationManager::patchConfigFields($pdo, $cid, 'scan_poll', [], ['cursor']);
    $cfg = readCfg($pdo, $cid);
    ok('JSON_REMOVE deletes a scan_poll key',
        !isset($cfg['scan_poll']['cursor']) && (int)($cfg['scan_poll']['seen'] ?? 0) === 5);

    // === 6: nested path writes (subscription.health_check) ===
    IntegrationManager::patchConfigFields($pdo, $cid, 'subscription.health_check',
        ['consecutive_failures' => 3, 'last_check_error' => 'unreachable']);
    $cfg = readCfg($pdo, $cid);
    ok('nested path writes land',
        (int)($cfg['subscription']['health_check']['consecutive_failures'] ?? -1) === 3
        && ($cfg['subscription']['health_check']['last_check_error'] ?? null) === 'unreachable');
    ok('nested write preserves sibling subscription fields',
        ($cfg['subscription']['callback_key_hash'] ?? null) === 'hash_abc');

    // === 7: non-object / empty / scalar config_json seeds '{}' ===
    $cidNull = newRawConn($pdo, $practiceId, null);
    $fixtureIds[] = $cidNull;
    IntegrationManager::patchConfigFields($pdo, $cidNull, 'notifications', ['channel' => 'internal']);
    ok('NULL config_json seeds object',
        (readCfg($pdo, $cidNull)['notifications']['channel'] ?? null) === 'internal');

    $cidScalar = newRawConn($pdo, $practiceId, '"just_a_string"');
    $fixtureIds[] = $cidScalar;
    IntegrationManager::patchConfigFields($pdo, $cidScalar, 'notifications', ['channel' => 'internal']);
    ok('scalar JSON config_json seeds object',
        (readCfg($pdo, $cidScalar)['notifications']['channel'] ?? null) === 'internal');

    $cidEmpty = newRawConn($pdo, $practiceId, '');
    $fixtureIds[] = $cidEmpty;
    IntegrationManager::patchConfigFields($pdo, $cidEmpty, 'notifications', ['channel' => 'internal']);
    ok('empty config_json seeds object',
        (readCfg($pdo, $cidEmpty)['notifications']['channel'] ?? null) === 'internal');

    // === 8: recordToolbarLaunch - atomic first-write-only ===
    $cidTb = newConn($pdo, $practiceId, $baseCfg);
    $fixtureIds[] = $cidTb;

    OdPatientLaunch::recordToolbarLaunch($pdo, $cidTb);
    $first = readCfg($pdo, $cidTb)['toolbar_first_launch_at'] ?? null;
    ok('toolbar launch stamps first timestamp', $first !== null);

    // A second stamp (even via a second session) must not overwrite.
    if ($pdo2) {
        OdPatientLaunch::recordToolbarLaunch($pdo2, $cidTb);
    } else {
        OdPatientLaunch::recordToolbarLaunch($pdo, $cidTb);
    }
    $second = readCfg($pdo, $cidTb)['toolbar_first_launch_at'] ?? null;
    ok('toolbar stamp is first-write-only under concurrency',
        $second === $first, "first={$first} second={$second}");
    ok('toolbar stamp preserves all siblings',
        (readCfg($pdo, $cidTb)['subscription']['callback_key_hash'] ?? null) === 'hash_abc');

    // === 9: unsafe path segments rejected ===
    $threw = false;
    try {
        IntegrationManager::patchConfigFields($pdo, $cid, 'bad;path', ['x' => 1]);
    } catch (InvalidArgumentException $e) {
        $threw = true;
    }
    ok('unsafe path segment rejected', $threw);

    $threw = false;
    try {
        IntegrationManager::patchConfigFields($pdo, $cid, 'notifications', ['evil"key' => 1]);
    } catch (InvalidArgumentException $e) {
        $threw = true;
    }
    ok('unsafe field key rejected', $threw);

    // === 10: empty write is a no-op ===
    $before = readCfg($pdo, $cid);
    IntegrationManager::patchConfigFields($pdo, $cid, 'subscription', []);
    ok('empty patch is a no-op', readCfg($pdo, $cid) === $before);

} finally {
    foreach ($fixtureIds as $cid) {
        try {
            $pdo->exec("DELETE FROM integration_connections WHERE id = " . (int)$cid);
        } catch (Throwable $e) { /* ignore */ }
    }
}

echo "\n{$passed} passed, {$failed} failed, {$skipped} skipped\n";
exit($failed > 0 ? 1 : 0);
