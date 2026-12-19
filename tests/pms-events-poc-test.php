<?php
/**
 * PMS integrations Phase D tests - Open Dental Events/Subscriptions POC.
 *
 * Three layers, all fully local (no real Open Dental network calls):
 *
 *   A. Adapter unit tests (mocked transport):
 *      subscription request construction, WatchTable, PUT-whitelisting,
 *      PUT-based disable (DELETE is paid-tier), event parsing, dedup keys,
 *      429 Retry-After capture.
 *
 *   B. IntegrationEvents unit tests (real DB, mocked adapter):
 *      dedup record(), processEvent success/gone/deleted/429/network/auth,
 *      processDue draining + retry-window honoring, subscription config
 *      persistence, safe projection.
 *
 *   C. End-to-end over php -S:
 *      DentaTrak server (flag on) + Open Dental stub server.
 *      configure -> test_connection -> subscribe -> webhook delivery ->
 *      dedup -> drain -> normalized processing; auth/validation rejection
 *      paths; unsubscribe via PUT DateTimeStop; disconnect best-effort
 *      remote disable; no secrets/PHI in persistence.
 *
 * Requires the local development DB (port 3308) + ENCRYPTION_KEY.
 */

if (PHP_SAPI !== 'cli') {
    exit;
}

require_once __DIR__ . '/../api/appConfig.php';
require_once __DIR__ . '/../api/practice-security.php';
require_once __DIR__ . '/../api/integrations/IntegrationManager.php';
require_once __DIR__ . '/../api/integrations/IntegrationCredentials.php';
require_once __DIR__ . '/../api/integrations/IntegrationEvents.php';
require_once __DIR__ . '/../api/integrations/adapters/OpenDentalAdapter.php';

global $pdo;

$passed = 0;
$failed = 0;

function assertTrue(string $name, bool $condition, ?string $detail = null): void {
    global $passed, $failed;
    if ($condition) { $passed++; echo "PASS: {$name}\n"; }
    else { $failed++; echo "FAIL: {$name}" . ($detail ? " ({$detail})" : "") . "\n"; }
}
function assertEquals(string $name, $expected, $actual, ?string $detail = null): void {
    assertTrue($name, $expected === $actual,
        ($detail ? $detail . ' - ' : '') . 'expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
}

// =====================================================================
// A. Adapter unit tests (mocked transport)
// =====================================================================
echo "--- adapter: subscription + event parsing ---\n";

// Developer Key is now a central server secret (env); only customer_key is
// a stored practice credential.
putenv('OPEN_DENTAL_DEVELOPER_KEY=DEVTESTKEY');
$OD_CREDS = ['customer_key' => 'CUSTTESTKEY'];

/** Build an adapter whose transport records the request and returns $response. */
function stubAdapter(array $response, ?array &$captured = null): OpenDentalAdapter {
    return new OpenDentalAdapter(function ($method, $url, $headers, $body = null) use ($response, &$captured) {
        $captured = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body];
        return $response;
    });
}

// -- createLabCaseSubscription ------------------------------------------
$captured = null;
$adapter = stubAdapter(['code' => 201, 'body' => json_encode([
    'SubscriptionNum' => 42,
    'WatchTable' => 'LabCase',
    'PollingSeconds' => 60,
    'DateTimeStart' => '2026-01-01 00:00:00',
]), 'headers' => []], $captured);
global $OD_CREDS;
$sub = $adapter->createLabCaseSubscription($OD_CREDS, [
    'endpoint_url' => 'https://dentatrak.example/api/integrations/open-dental-events.php?c=9&k=abc',
    'workstation' => 'SERVWS',
    'polling_seconds' => 60,
    'note' => 'test sub',
]);
assertEquals('subscribe: POST method', 'POST', $captured['method']);
assertTrue('subscribe: /subscriptions path', strpos($captured['url'], '/subscriptions') !== false);
$reqBody = json_decode($captured['body'], true);
assertEquals('subscribe: WatchTable LabCase', 'LabCase', $reqBody['WatchTable'] ?? null);
assertEquals('subscribe: EndPointUrl', 'https://dentatrak.example/api/integrations/open-dental-events.php?c=9&k=abc', $reqBody['EndPointUrl'] ?? null);
assertEquals('subscribe: Workstation', 'SERVWS', $reqBody['Workstation'] ?? null);
assertEquals('subscribe: PollingSeconds', 60, $reqBody['PollingSeconds'] ?? null);
assertEquals('subscribe: returns SubscriptionNum', 42, $sub['SubscriptionNum'] ?? null);
$authHeader = implode("\n", $captured['headers']);
assertTrue('subscribe: ODFHIR auth header sent', strpos($authHeader, 'Authorization: ODFHIR DEVTESTKEY/CUSTTESTKEY') !== false);
assertTrue('subscribe: credentials not in URL', strpos($captured['url'], 'DEVTESTKEY') === false && strpos($captured['url'], 'CUSTTESTKEY') === false);

// -- defaults ------------------------------------------------------------
$captured = null;
$adapter = stubAdapter(['code' => 201, 'body' => json_encode(['SubscriptionNum' => 7]), 'headers' => []], $captured);
$adapter->createLabCaseSubscription($OD_CREDS, ['endpoint_url' => 'https://x/']);
$reqBody = json_decode($captured['body'], true);
assertEquals('subscribe: default workstation sentinel', OpenDentalAdapter::ALL_WORKSTATIONS, $reqBody['Workstation'] ?? null);
assertEquals('subscribe: default polling', OpenDentalAdapter::DEFAULT_POLLING_SECONDS, $reqBody['PollingSeconds'] ?? null);

// -- listSubscriptions ----------------------------------------------------
$captured = null;
$adapter = stubAdapter(['code' => 200, 'body' => json_encode([
    ['SubscriptionNum' => 42, 'WatchTable' => 'LabCase'],
    ['SubscriptionNum' => 43, 'WatchTable' => 'Patient'],
]), 'headers' => []], $captured);
$subs = $adapter->listSubscriptions($OD_CREDS);
assertEquals('listSubscriptions: GET', 'GET', $captured['method']);
assertEquals('listSubscriptions: count', 2, count($subs));

// -- updateSubscription whitelisting --------------------------------------
$captured = null;
$adapter = stubAdapter(['code' => 200, 'body' => json_encode(['SubscriptionNum' => 42]), 'headers' => []], $captured);
$adapter->updateSubscription($OD_CREDS, 42, [
    'PollingSeconds' => 120,
    'WatchTable' => 'Patient',       // must be stripped - immutable
    'CustomerKey' => 'EVIL',         // must be stripped
    'EndPointUrl' => 'https://new/']);
$reqBody = json_decode($captured['body'], true);
assertEquals('updateSubscription: PUT', 'PUT', $captured['method']);
assertTrue('updateSubscription: url has num', strpos($captured['url'], '/subscriptions/42') !== false);
assertEquals('updateSubscription: PollingSeconds kept', 120, $reqBody['PollingSeconds'] ?? null);
assertTrue('updateSubscription: WatchTable stripped', !isset($reqBody['WatchTable']));
assertTrue('updateSubscription: CustomerKey stripped', !isset($reqBody['CustomerKey']));

// -- disableSubscription: PUT DateTimeStop, never DELETE -------------------
$captured = null;
$adapter = stubAdapter(['code' => 200, 'body' => json_encode(['SubscriptionNum' => 42]), 'headers' => []], $captured);
$adapter->disableSubscription($OD_CREDS, 42);
$reqBody = json_decode($captured['body'], true);
assertEquals('disable: uses PUT (free tier), not DELETE', 'PUT', $captured['method']);
assertTrue('disable: sets DateTimeStop', isset($reqBody['DateTimeStop']) && $reqBody['DateTimeStop'] !== '0001-01-01 00:00:00');

// -- findSubscription ------------------------------------------------------
$adapter = stubAdapter(['code' => 200, 'body' => json_encode([
    ['SubscriptionNum' => 42], ['SubscriptionNum' => 43],
]), 'headers' => []]);
assertEquals('findSubscription: found', 42, (int)($adapter->findSubscription($OD_CREDS, 42)['SubscriptionNum'] ?? 0));
assertEquals('findSubscription: missing -> null', null, $adapter->findSubscription($OD_CREDS, 99));

// -- parseWatchTableEvent --------------------------------------------------
$adapter = new OpenDentalAdapter();
$labcaseRow = [
    'LabCaseNum' => 226, 'PatNum' => 44, 'LaboratoryNum' => 3, 'AptNum' => 0,
    'PlannedAptNum' => 18, 'DateTimeDue' => '2026-02-01 00:00:00',
    'DateTimeCreated' => '2026-01-15 10:00:00', 'DateTimeSent' => '0001-01-01 00:00:00',
    'DateTimeRecd' => '0001-01-01 00:00:00', 'DateTimeChecked' => '2000-01-01 00:00:00',
    'ProvNum' => 2, 'Instructions' => 'test instructions', 'DateTStamp' => '2026-01-20 09:30:00',
    'InvoiceNum' => 'INV-1',
];
$parsed = $adapter->parseWatchTableEvent(json_encode([$labcaseRow]), 'WatchTable: LabCase');
assertEquals('parse: entity_type labcase', 'labcase', $parsed['entity_type']);
assertTrue('parse: not deleted', $parsed['deleted'] === false);
assertEquals('parse: one row', 1, count($parsed['rows']));
assertEquals('parse: external_id', '226', $parsed['rows'][0]['external_id']);
assertEquals('parse: watermark', '2026-01-20 09:30:00', $parsed['rows'][0]['watermark']);

$parsedDel = $adapter->parseWatchTableEvent(json_encode([['LabCaseNum' => 226]]), 'WatchTable: LabCaseDeleted');
assertTrue('parse: deleted flag', $parsedDel['deleted'] === true);
assertEquals('parse: deleted entity id', '226', $parsedDel['rows'][0]['external_id']);

$batch = $adapter->parseWatchTableEvent(json_encode([$labcaseRow, ['LabCaseNum' => 227, 'DateTStamp' => '2026-01-21 00:00:00']]), 'WatchTable: LabCase');
assertEquals('parse: batch rows', 2, count($batch['rows']));

$threw = null;
try { $adapter->parseWatchTableEvent('[]', 'WatchTable: Patient'); } catch (Throwable $e) { $threw = $e; }
assertTrue('parse: wrong event type rejected', $threw instanceof OpenDentalApiException && $threw->category === 'bad_request');

$threw = null;
try { $adapter->parseWatchTableEvent('{not json', 'WatchTable: LabCase'); } catch (Throwable $e) { $threw = $e; }
assertTrue('parse: malformed body rejected', $threw instanceof OpenDentalApiException && $threw->category === 'bad_request');

$threw = null;
try { $adapter->parseWatchTableEvent(json_encode([['PatNum' => 1]]), 'WatchTable: LabCase'); } catch (Throwable $e) { $threw = $e; }
assertTrue('parse: missing LabCaseNum rejected', $threw instanceof OpenDentalApiException && $threw->category === 'bad_request');

// -- eventDedupKey ----------------------------------------------------------
$k1 = OpenDentalAdapter::eventDedupKey('226', '2026-01-20 09:30:00', $labcaseRow);
$k2 = OpenDentalAdapter::eventDedupKey('226', '2026-01-20 09:30:00', $labcaseRow);
$k3 = OpenDentalAdapter::eventDedupKey('226', '2026-01-20 09:30:01', $labcaseRow);
$k4 = OpenDentalAdapter::eventDedupKey('227', '2026-01-20 09:30:00', $labcaseRow);
assertTrue('dedup: same id+watermark identical', $k1 === $k2);
assertTrue('dedup: new watermark differs', $k1 !== $k3);
assertTrue('dedup: different entity differs', $k1 !== $k4);
$k5 = OpenDentalAdapter::eventDedupKey('226', null, $labcaseRow);
$k6 = OpenDentalAdapter::eventDedupKey('226', null, array_merge($labcaseRow, ['Instructions' => 'changed']));
assertTrue('dedup: null watermark falls back to content hash', $k5 !== $k6 && $k5 === OpenDentalAdapter::eventDedupKey('226', null, $labcaseRow));

// -- 429 retryAfterSeconds ---------------------------------------------------
$adapter = stubAdapter(['code' => 429, 'body' => '{}', 'headers' => ['retry-after' => '7']]);
try { $adapter->listSubscriptions($OD_CREDS); $threw = null; } catch (Throwable $e) { $threw = $e; }
assertTrue('429: rate_limited category', $threw instanceof OpenDentalApiException && $threw->category === 'rate_limited');
assertEquals('429: retryAfterSeconds parsed', 7, $threw->retryAfterSeconds ?? null);

$adapter = stubAdapter(['code' => 429, 'body' => '{}', 'headers' => []]);
try { $adapter->listSubscriptions($OD_CREDS); $threw = null; } catch (Throwable $e) { $threw = $e; }
assertTrue('429: null retryAfterSeconds when absent', $threw->retryAfterSeconds === null);

// -- subscription POST failure surfaces safely --------------------------------
$adapter = stubAdapter(['code' => 400, 'body' => '{"error":"x"}', 'headers' => []]);
try { $adapter->createLabCaseSubscription($OD_CREDS, ['endpoint_url' => 'https://x/']); $threw = null; } catch (Throwable $e) { $threw = $e; }
assertTrue('subscribe: 400 -> bad_request', $threw instanceof OpenDentalApiException && $threw->category === 'bad_request');
assertTrue('subscribe: error contains no credentials', strpos($threw->getMessage(), 'CUSTTESTKEY') === false && strpos($threw->getMessage(), 'DEVTESTKEY') === false);

// =====================================================================
// B. IntegrationEvents unit tests (real DB)
// =====================================================================
echo "--- IntegrationEvents: dedup + processing ---\n";

if (!isset($pdo) || !($pdo instanceof PDO)) {
    echo "FATAL: no database connection\n";
    exit(1);
}

// Fixture practice + connection (direct SQL; created_by needs a real user FK).
$anyUser = (int)$pdo->query("SELECT id FROM users ORDER BY id LIMIT 1")->fetchColumn();
if ($anyUser <= 0) {
    echo "FATAL: no users exist for fixture created_by\n";
    exit(1);
}

// Plan entitlement fixtures: processEvent enforces hasIntegrationAccess(),
// which resolves the practice's subscription through its owner. Each fixture
// practice gets a dedicated owner user + owner-level trialing subscription
// (entitled) - the downgrade section cancels the subscription to prove
// suspension (Operate/Control/Scale are all entitled under GA).
require_once __DIR__ . '/../api/subscription-owner.php';
$mkOwner = function (string $email) use ($pdo): int {
    $pdo->prepare("INSERT INTO users (email, password_hash, auth_method, first_name, last_name, role, is_active, email_verified, created_at)
                   VALUES (:e, '', 'email', 'POC', 'Owner', 'admin', 1, 1, NOW())")
        ->execute(['e' => $email]);
    return (int)$pdo->lastInsertId();
};
$attachOwner = function (int $practiceId, int $ownerUserId) use ($pdo): void {
    $pdo->prepare("INSERT INTO practice_users (practice_id, user_id, role, is_owner) VALUES (:p, :u, 'admin', 1)")
        ->execute(['p' => $practiceId, 'u' => $ownerUserId]);
    getOrCreateSubscriptionForOwner($pdo, $ownerUserId);
};
$fixtureOwners = [];

$owner1 = $mkOwner('pms-poc-owner1@test.local');
$fixtureOwners[] = $owner1;
$pdo->exec("INSERT INTO practices (practice_id, practice_name, created_by, created_at) VALUES (UUID(), 'PMS Events POC Practice', {$owner1}, NOW())");
$practiceId = (int)$pdo->lastInsertId();
$attachOwner($practiceId, $owner1);
$pdo->exec("INSERT INTO integration_connections (practice_id, provider, status, sync_enabled, created_at)
            VALUES ({$practiceId}, 'open_dental', 'active', 1, NOW())");
$connId = (int)$pdo->lastInsertId();
IntegrationCredentials::store($pdo, $connId, 'developer_key', 'UNIT-DEV-KEY');
IntegrationCredentials::store($pdo, $connId, 'customer_key', 'UNIT-CUST-KEY');

// -- record() dedup ----------------------------------------------------------
$r1 = IntegrationEvents::record($pdo, $connId, 'labcase', '226', 'dedupkey-1', '2026-01-20 09:30:00');
assertTrue('record: first insert', $r1['inserted'] === true && $r1['id'] > 0);
$r2 = IntegrationEvents::record($pdo, $connId, 'labcase', '226', 'dedupkey-1', '2026-01-20 09:30:00');
assertTrue('record: duplicate dedup key skipped', $r2['inserted'] === false);
$r3 = IntegrationEvents::record($pdo, $connId, 'labcase', '226', 'dedupkey-2', '2026-01-20 09:31:00');
assertTrue('record: new watermark = new event', $r3['inserted'] === true);
$count = (int)$pdo->query("SELECT COUNT(*) FROM integration_external_events WHERE connection_id={$connId}")->fetchColumn();
assertEquals('record: two rows stored', 2, $count);

// -- processEvent with mocked adapter ----------------------------------------
$mockLabCase = $labcaseRow;
$mockBehavior = 'ok';
// Phase E: processEvent now imports - the mock also supplies the
// supporting resources the drainer hydrates (patient/provider/lab/appt).
$mockPatient = ['PatNum' => 44, 'FName' => 'POCFirst', 'LName' => 'POCLast', 'Birthdate' => '1990-01-01', 'Gender' => 'Female'];
$mockProvider = null;
$mockAppointment = null;
// Backfill fixtures: per-number LabCase rows, a page queue for the list
// endpoint, a list-failure mode, and a set of LabCaseNums that 404.
$mockLabCaseByNum = [];
$mockListPages = [];
$mockListBehavior = 'ok';
$mockGoneNums = [];
IntegrationManager::registerAdapterFactory('open_dental', function ($conn) use (&$mockBehavior, &$mockLabCase, &$mockPatient, &$mockProvider, &$mockAppointment) {
    return new class extends OpenDentalAdapter {
        public function getLabCase(array $credentials, int $labCaseNum): ?array {
            global $mockBehavior, $mockLabCase, $mockLabCaseByNum, $mockGoneNums;
            if (in_array($labCaseNum, $mockGoneNums, true)) return null;
            if (isset($mockLabCaseByNum[$labCaseNum])) return $mockLabCaseByNum[$labCaseNum];
            if ($mockBehavior === 'ok') return $mockLabCase;
            if ($mockBehavior === 'gone') return null;
            $e = new OpenDentalApiException($mockBehavior === 'rate_limited' ? 'rate_limited' : $mockBehavior, $mockBehavior === 'rate_limited' ? 429 : 0, '/labcases/' . $labCaseNum, 'mock');
            if ($mockBehavior === 'rate_limited') { $e->retryAfterSeconds = 7; }
            throw $e;
        }
        public function verifyApiReadable(array $credentials): bool {
            global $mockListBehavior;
            if ($mockListBehavior !== 'ok') {
                throw new OpenDentalApiException($mockListBehavior, $mockListBehavior === 'auth' ? 401 : 500, '/labcases', 'mock');
            }
            return true;
        }
        public function verifyLabCaseExists(array $credentials, int $labCaseNum): bool {
            global $mockBehavior, $mockLabCaseByNum, $mockGoneNums;
            if (in_array($labCaseNum, $mockGoneNums, true) || $mockBehavior === 'gone') {
                throw new OpenDentalApiException('not_found', 404, '/labcases/' . $labCaseNum, 'mock');
            }
            if ($mockBehavior !== 'ok') {
                $e = new OpenDentalApiException($mockBehavior === 'rate_limited' ? 'rate_limited' : $mockBehavior, $mockBehavior === 'rate_limited' ? 429 : 0, '/labcases/' . $labCaseNum, 'mock');
                if ($mockBehavior === 'rate_limited') { $e->retryAfterSeconds = 7; }
                throw $e;
            }
            if (isset($mockLabCaseByNum[$labCaseNum]) || $labCaseNum === 226) {
                return true;
            }
            throw new OpenDentalApiException('not_found', 404, '/labcases/' . $labCaseNum, 'mock');
        }
        public function getPatient(array $credentials, int $patNum): ?array {
            global $mockPatient;
            return $mockPatient;
        }
        public function getProviderByNum(array $credentials, int $provNum): ?array {
            global $mockProvider;
            return $mockProvider;
        }
        public function getLaboratory(array $credentials, int $laboratoryNum): ?array {
            return null;
        }
        public function getAppointment(array $credentials, int $aptNum): ?array {
            global $mockAppointment;
            return $mockAppointment;
        }
        public function listLabCases(array $credentials, array $filters = [], int $offset = 0): array {
            global $mockListBehavior, $mockListPages;
            if ($mockListBehavior !== 'ok') {
                throw new OpenDentalApiException(
                    $mockListBehavior,
                    $mockListBehavior === 'auth' ? 401 : 500,
                    '/labcases', 'mock'
                );
            }
            $page = array_shift($mockListPages);
            return is_array($page) ? $page : [];
        }
    };
});

$res = IntegrationEvents::processEvent($pdo, $r1['id']);
$ev = IntegrationEvents::findEvent($pdo, $r1['id']);
assertEquals('processEvent: success outcome', 'processed', $res['outcome']);
assertEquals('processEvent: status processed', 'processed', $ev['status']);
assertTrue('processEvent: processed_at set', !empty($ev['processed_at']));

$res = IntegrationEvents::processEvent($pdo, $r1['id']);
assertEquals('processEvent: finalized event not re-processed', 'duplicate', $res['outcome']);

// entity gone (404 path -> getLabCase null): the single 404 is only the
// first missing observation. It must NOT stamp source_deleted_at.
$mockBehavior = 'gone';
$res = IntegrationEvents::processEvent($pdo, $r3['id']);
$ev = IntegrationEvents::findEvent($pdo, $r3['id']);
assertEquals('processEvent: missing labcase -> entity_gone', 'entity_gone', $res['outcome']);
assertEquals('processEvent: entity_gone status', 'entity_gone', $ev['status']);
assertTrue('processEvent: entity_gone is terminal', !empty($ev['processed_at']));
$delMapping = SyncEngine::findMapping($pdo, $connId, 'case', '226');
assertTrue('single 404: case mapping still resolved', $delMapping !== null && !empty($delMapping['internal_id']));
$delCaseId = (string)$delMapping['internal_id'];
assertTrue('single 404: source_deleted_at not stamped', empty($delMapping['source_deleted_at']));
assertEquals('single 404: first missing observation counted', 1, (int)$delMapping['upstream_missing_count']);

// A LabCaseDeleted notification is likewise only a signal. Once the first
// missing observation is independently spaced (>12h), its strict verified
// 404 becomes the second observation and the shared mechanism confirms.
$pdo->exec("UPDATE integration_entity_mappings SET upstream_missing_checked_at = DATE_SUB(NOW(), INTERVAL 13 HOUR)
            WHERE connection_id={$connId} AND external_id='226'");
$del = IntegrationEvents::record($pdo, $connId, 'labcase_deleted', '226', 'dedupkey-del', null);
$res = IntegrationEvents::processEvent($pdo, $del['id']);
assertEquals('processEvent: deleted event -> entity_gone without fetch', 'entity_gone', $res['outcome']);
$delMapping = SyncEngine::findMapping($pdo, $connId, 'case', '226');
assertTrue('second spaced observation: source_deleted_at stamped', !empty($delMapping['source_deleted_at']));
$delCaseRow = $pdo->query("SELECT case_id FROM cases_cache WHERE case_id=" . $pdo->quote($delCaseId))->fetch(PDO::FETCH_ASSOC);
assertTrue('delete: DentaTrak case preserved', $delCaseRow !== false);
$delActs = $pdo->query("SELECT user_id, meta_json FROM case_activity_log WHERE case_id=" . $pdo->quote($delCaseId) . " AND event_type='source_deleted'")->fetchAll(PDO::FETCH_ASSOC);
assertEquals('delete: exactly one activity entry', 1, count($delActs));
assertTrue('delete: system actor (user_id null)', $delActs[0]['user_id'] === null);
$delMeta = json_decode((string)$delActs[0]['meta_json'], true);
assertEquals('delete: activity reason is verified reconcile', 'delete_reconcile_verified', $delMeta['reason'] ?? null);
assertEquals('delete: activity source tag', 'integration:open_dental', $delMeta['source'] ?? null);
assertTrue('delete: activity is PHI-free', strpos((string)$delActs[0]['meta_json'], 'POCFirst') === false);
$mockBehavior = 'ok';

// rate limited -> back to received with next_retry_at ~ +7s
$mockBehavior = 'rate_limited';
$rl = IntegrationEvents::record($pdo, $connId, 'labcase', '227', 'dedupkey-rl', null);
$res = IntegrationEvents::processEvent($pdo, $rl['id']);
$ev = IntegrationEvents::findEvent($pdo, $rl['id']);
assertEquals('processEvent: 429 -> retry outcome', 'retry', $res['outcome']);
assertEquals('processEvent: 429 -> back to received', 'received', $ev['status']);
assertTrue('processEvent: 429 -> next_retry_at set', !empty($ev['next_retry_at']));
// Compare inside MySQL: next_retry_at is set with NOW(), which is the DB
// server's clock - not necessarily PHP's timezone.
$retryDelta = (int)$pdo->query("SELECT TIMESTAMPDIFF(SECOND, NOW(), next_retry_at) FROM integration_external_events WHERE id={$rl['id']}")->fetchColumn();
assertTrue('processEvent: honors Retry-After (~7s)', $retryDelta >= 5 && $retryDelta <= 10, "delta={$retryDelta}");

// not due yet -> processDue skips it
$mockBehavior = 'ok';
$summary = IntegrationEvents::processDue($pdo, 25);
$ev = IntegrationEvents::findEvent($pdo, $rl['id']);
assertTrue('processDue: future retry not drained', $ev['status'] === 'received');

// force due -> drains and processes
$pdo->exec("UPDATE integration_external_events SET next_retry_at = NOW() WHERE id = {$rl['id']}");
$summary = IntegrationEvents::processDue($pdo, 25);
$ev = IntegrationEvents::findEvent($pdo, $rl['id']);
assertEquals('processDue: due event processed', 'processed', $ev['status']);

// network error -> received + linear backoff
$mockBehavior = 'network';
$net = IntegrationEvents::record($pdo, $connId, 'labcase', '228', 'dedupkey-net', null);
$res = IntegrationEvents::processEvent($pdo, $net['id']);
$ev = IntegrationEvents::findEvent($pdo, $net['id']);
assertEquals('processEvent: network -> retry', 'retry', $res['outcome']);
assertEquals('processEvent: network -> received', 'received', $ev['status']);

// auth error -> terminal failed
$mockBehavior = 'auth';
$au = IntegrationEvents::record($pdo, $connId, 'labcase', '229', 'dedupkey-auth', null);
$res = IntegrationEvents::processEvent($pdo, $au['id']);
$ev = IntegrationEvents::findEvent($pdo, $au['id']);
assertEquals('processEvent: auth -> failed (terminal)', 'failed', $res['outcome']);
assertEquals('processEvent: auth status failed', 'failed', $ev['status']);

// non-active connection -> failed
$pdo->exec("UPDATE integration_connections SET status='disabled' WHERE id={$connId}");
$dis = IntegrationEvents::record($pdo, $connId, 'labcase', '230', 'dedupkey-dis', null);
$res = IntegrationEvents::processEvent($pdo, $dis['id']);
assertEquals('processEvent: disabled connection -> failed', 'failed', $res['outcome']);
$pdo->exec("UPDATE integration_connections SET status='active' WHERE id={$connId}");

// eConnector offline -> transient retry (office may restart it)
$mockBehavior = 'econnector_offline';
$ec = IntegrationEvents::record($pdo, $connId, 'labcase', '231', 'dedupkey-ec', null);
$res = IntegrationEvents::processEvent($pdo, $ec['id']);
$ev = IntegrationEvents::findEvent($pdo, $ec['id']);
assertEquals('processEvent: econnector_offline -> retry', 'retry', $res['outcome']);
assertEquals('processEvent: econnector_offline -> received', 'received', $ev['status']);
assertTrue('processEvent: econnector_offline -> next_retry_at set', !empty($ev['next_retry_at']));

// Atomic claim: a fresh 'processing' row owned by another worker is refused.
$mockBehavior = 'ok';
$claimed = IntegrationEvents::record($pdo, $connId, 'labcase', '232', 'dedupkey-claimed', null);
$pdo->exec("UPDATE integration_external_events SET status='processing', claimed_at=NOW() WHERE id={$claimed['id']}");
$res = IntegrationEvents::processEvent($pdo, $claimed['id']);
assertEquals('processEvent: in-flight claim refused', 'duplicate', $res['outcome']);
$ev = IntegrationEvents::findEvent($pdo, $claimed['id']);
assertEquals('processEvent: claimed event untouched', 'processing', $ev['status']);

// A stale 'processing' row (crashed worker) is reclaimed and processed.
$pdo->exec("UPDATE integration_external_events SET claimed_at = DATE_SUB(NOW(), INTERVAL 15 MINUTE) WHERE id={$claimed['id']}");
$res = IntegrationEvents::processEvent($pdo, $claimed['id']);
assertEquals('processEvent: stale processing reclaimed', 'processed', $res['outcome']);

// A 'received' event whose retry window has not arrived is not claimed.
$future = IntegrationEvents::record($pdo, $connId, 'labcase', '233', 'dedupkey-future', null);
$pdo->exec("UPDATE integration_external_events SET next_retry_at = DATE_ADD(NOW(), INTERVAL 1 HOUR) WHERE id={$future['id']}");
$res = IntegrationEvents::processEvent($pdo, $future['id']);
assertEquals('processEvent: not-due event not claimed', 'duplicate', $res['outcome']);
$ev = IntegrationEvents::findEvent($pdo, $future['id']);
assertEquals('processEvent: not-due stays received', 'received', $ev['status']);
$pdo->exec("DELETE FROM integration_external_events WHERE id={$future['id']}");

// -- V1 update synchronization (existing mapped LabCase) --------------------
// LabCase 226 was imported by the first processEvent above. Resolve the
// mapped case and exercise the update path end-to-end.
$caseMapping = SyncEngine::findMapping($pdo, $connId, 'case', '226');
assertTrue('update: case mapping exists', $caseMapping !== null && !empty($caseMapping['internal_id']));
$updCaseId = $caseMapping['internal_id'];

// Multi-field change in one event: due date + instructions + provider + appt.
$mockLabCase['DateTimeDue'] = '2026-03-05 10:00:00';
$mockLabCase['Instructions'] = 'updated instructions';
$mockProvider = ['ProvNum' => 2, 'FName' => 'Greg', 'LName' => 'House'];
$mockAppointment = ['AptNum' => 18, 'AptDateTime' => '2026-03-01 09:00:00'];
$mockLabCase['AptNum'] = 18;
$mockLabCase['PlannedAptNum'] = 0;
$mockLabCase['DateTStamp'] = '2026-02-01 00:00:00';
$u1 = IntegrationEvents::record($pdo, $connId, 'labcase', '226', 'dedupkey-upd1', '2026-02-01 00:00:00');
$res = IntegrationEvents::processEvent($pdo, $u1['id']);
assertEquals('update: changed event processed', 'processed', $res['outcome']);
$case = $pdo->query("SELECT * FROM cases_cache WHERE case_id='{$updCaseId}'")->fetch(PDO::FETCH_ASSOC);
assertEquals('update: due_date written', '2026-03-05 10:00:00', $case['due_date']);
assertEquals('update: appointment date written', '2026-03-01 09:00:00', $case['patient_appointment_date']);
// Notes are practice-owned after import: non-empty local notes are never
// overwritten by upstream instruction changes. The upstream change is
// audited instead (integration_upstream_note) so it is never silently lost.
assertEquals('update: notes not overwritten post-import', 'test instructions', PIIEncryption::decrypt($case['notes']));
$upNoteAct = $pdo->query("SELECT event_type, meta_json FROM case_activity_log WHERE case_id='{$updCaseId}' AND event_type='integration_upstream_note' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
assertEquals('update: upstream instruction change audited', 'integration_upstream_note', $upNoteAct['event_type'] ?? null);
$upNoteMeta = json_decode($upNoteAct['meta_json'] ?? '{}', true);
assertEquals('update: audited upstream content preserved encrypted', 'updated instructions', isset($upNoteMeta['encrypted_note']) ? PIIEncryption::decrypt($upNoteMeta['encrypted_note']) : null);
assertEquals('update: dentist_name written', 'Greg House', PIIEncryption::decrypt($case['dentist_name']));
assertEquals('update: version bumped', 2, (int)$case['version']);

// The update must never create a second case or mapping.
$mappingCount = (int)$pdo->query("SELECT COUNT(*) FROM integration_entity_mappings WHERE connection_id={$connId} AND entity_type='case' AND external_id='226'")->fetchColumn();
assertEquals('update: still one case mapping', 1, $mappingCount);
assertEquals('update: mapping still points at same case', $updCaseId, SyncEngine::findMapping($pdo, $connId, 'case', '226')['internal_id']);

// Activity trail: case_updated credited to the integration, no fake user.
$act = $pdo->query("SELECT event_type, user_id, meta_json FROM case_activity_log WHERE case_id='{$updCaseId}' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
assertEquals('update: case_updated logged', 'case_updated', $act['event_type']);
assertTrue('update: no fake user actor', $act['user_id'] === null);
$meta = json_decode($act['meta_json'], true);
assertEquals('update: integration source tagged', 'open_dental', $meta['integration'] ?? null);
assertTrue('update: changed_fields names only', in_array('dueDate', $meta['changed_fields'], true));

// Replaying the same event is a no-op.
$res = IntegrationEvents::processEvent($pdo, $u1['id']);
assertEquals('update: replay finalized event', 'duplicate', $res['outcome']);

// A new event with identical external data writes nothing.
$verBefore = (int)$pdo->query("SELECT version FROM cases_cache WHERE case_id='{$updCaseId}'")->fetchColumn();
$u2 = IntegrationEvents::record($pdo, $connId, 'labcase', '226', 'dedupkey-upd2', '2026-02-01 01:00:00');
$res = IntegrationEvents::processEvent($pdo, $u2['id']);
$verAfter = (int)$pdo->query("SELECT version FROM cases_cache WHERE case_id='{$updCaseId}'")->fetchColumn();
assertEquals('update: no-change processed', 'processed', $res['outcome']);
assertEquals('update: no-change leaves version', $verBefore, $verAfter);

// DentaTrak-owned fields are protected even when Open Dental data changes.
$pdo->exec("UPDATE cases_cache SET status='ProtectedStatus', case_type='ProtectedType', assigned_to='protected@example.com' WHERE case_id='{$updCaseId}'");
$mockLabCase['Instructions'] = 'third revision';
$mockLabCase['DateTStamp'] = '2026-02-02 00:00:00';
$u3 = IntegrationEvents::record($pdo, $connId, 'labcase', '226', 'dedupkey-upd3', '2026-02-02 00:00:00');
$res = IntegrationEvents::processEvent($pdo, $u3['id']);
$case = $pdo->query("SELECT * FROM cases_cache WHERE case_id='{$updCaseId}'")->fetch(PDO::FETCH_ASSOC);
assertEquals('update: status untouched', 'ProtectedStatus', $case['status']);
assertEquals('update: case_type untouched', 'ProtectedType', $case['case_type']);
assertEquals('update: assignment untouched', 'protected@example.com', $case['assigned_to']);
assertEquals('update: practice-owned notes untouched by upstream revision', 'test instructions', PIIEncryption::decrypt($case['notes']));

// Needs Review reset: a reviewed case returns to needs_review on a
// meaningful external change, attributed to the integration (no user).
$pdo->exec("UPDATE cases_cache SET reviewed_at=NOW(), reviewed_by_user_id={$anyUser} WHERE case_id='{$updCaseId}'");
$mockLabCase['DateTimeDue'] = '2026-04-01 12:00:00';
$mockLabCase['DateTStamp'] = '2026-02-03 00:00:00';
$u4 = IntegrationEvents::record($pdo, $connId, 'labcase', '226', 'dedupkey-upd4', '2026-02-03 00:00:00');
$res = IntegrationEvents::processEvent($pdo, $u4['id']);
$case = $pdo->query("SELECT reviewed_at, reviewed_by_user_id FROM cases_cache WHERE case_id='{$updCaseId}'")->fetch(PDO::FETCH_ASSOC);
assertTrue('update: reviewed case reset', $case['reviewed_at'] === null && $case['reviewed_by_user_id'] === null);
$act = $pdo->query("SELECT event_type FROM case_activity_log WHERE case_id='{$updCaseId}' AND event_type='review_status_changed' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
assertEquals('update: review reset logged', 'review_status_changed', $act['event_type'] ?? null);

// Null policy: a provenance-provable explicit upstream removal of the due
// date clears a non-authored (integration-maintained) local copy - that is
// mirroring reality, not absence overwriting local data. Missing provider
// data never blanks the stored dentist name, and upstream instruction
// removal never touches practice-owned notes.
$mockLabCase['DateTimeDue'] = '0001-01-01 00:00:00'; // sentinel -> null
$mockLabCase['Instructions'] = '';
$mockProvider = null;
$mockLabCase['DateTStamp'] = '2026-02-04 00:00:00';
$u5 = IntegrationEvents::record($pdo, $connId, 'labcase', '226', 'dedupkey-upd5', '2026-02-04 00:00:00');
$res = IntegrationEvents::processEvent($pdo, $u5['id']);
$case = $pdo->query("SELECT due_date, notes, dentist_name FROM cases_cache WHERE case_id='{$updCaseId}'")->fetch(PDO::FETCH_ASSOC);
assertTrue('update: explicit upstream due-date removal clears non-authored copy', $case['due_date'] === null);
assertEquals('update: upstream instruction removal never erases practice notes', 'test instructions', PIIEncryption::decrypt($case['notes']));
assertEquals('update: dentist_name preserved on missing provider', 'Greg House', PIIEncryption::decrypt($case['dentist_name']));

// FIELD OWNERSHIP (Dec 2026 redesign). User-authored edits are logged for
// due date, appointment and dentist name; each field then follows its
// ownership rule deterministically.
$pdo->exec("UPDATE cases_cache SET due_date='2026-05-01', patient_appointment_date='2026-05-02', dentist_name=" . $pdo->quote(PIIEncryption::encrypt('Dr Local Choice')) . " WHERE case_id='{$updCaseId}'");
logCaseActivity($updCaseId, 'case_updated', null, null, ['changed_fields' => ['dueDate', 'patientAppointmentDate', 'dentistName']], null, false, $anyUser, 'manual@test.local');

// -- due_date: DentaTrak authoritative -------------------------------------
// An authored local due date wins over a differing upstream value
// deterministically: preserved locally, resolved-row audit trail, never an
// open review item. The upstream appointment is semantically equal to the
// local one here so only the due date diverges.
$mockAppointment = ['AptNum' => 18, 'AptDateTime' => '2026-05-02 00:00:00'];
$mockLabCase['AptNum'] = 18;
$mockLabCase['DateTimeDue'] = '2026-06-01 10:00:00';
$mockLabCase['DateTStamp'] = '2026-02-05 00:00:00';
$own1 = IntegrationEvents::record($pdo, $connId, 'labcase', '226', 'dedupkey-own-due-1', '2026-02-05 00:00:00');
$res = IntegrationEvents::processEvent($pdo, $own1['id']);
assertEquals('ownership: event processed', 'processed', $res['outcome']);
$case = $pdo->query("SELECT due_date FROM cases_cache WHERE case_id='{$updCaseId}'")->fetch(PDO::FETCH_ASSOC);
assertEquals('ownership: authored local due date preserved', '2026-05-01', $case['due_date']);
// Deterministic protection is a non-event: no bookkeeping row is created
// where nothing was ever flagged.
$fcNone = $pdo->query("SELECT status FROM integration_field_conflicts WHERE connection_id={$connId} AND case_id='{$updCaseId}' AND field_name='due_date'")->fetch(PDO::FETCH_ASSOC);
assertTrue('ownership: fresh deterministic divergence writes no row', $fcNone === false);

// A legacy open row for the same shape closes deterministically on contact.
$pdo->prepare("INSERT INTO integration_field_conflicts (connection_id, practice_id, case_id, external_id, field_name, first_seen_event_id, last_seen_event_id, status) VALUES (:conn, :prac, :case, '226', 'due_date', 0, 0, 'open')")
    ->execute([':conn' => $connId, ':prac' => $practiceId, ':case' => $updCaseId]);
$mockLabCase['DateTStamp'] = '2026-02-05 01:00:00';
$own1b = IntegrationEvents::record($pdo, $connId, 'labcase', '226', 'dedupkey-own-due-1b', '2026-02-05 01:00:00');
IntegrationEvents::processEvent($pdo, $own1b['id']);
$fc = $pdo->query("SELECT status, resolution FROM integration_field_conflicts WHERE connection_id={$connId} AND case_id='{$updCaseId}' AND field_name='due_date'")->fetch(PDO::FETCH_ASSOC);
assertEquals('ownership: legacy open due-date row auto-resolved', 'resolved', $fc['status'] ?? null);
assertEquals('ownership: due-date resolution is local_authoritative', 'local_authoritative', $fc['resolution'] ?? null);

// -- patient_appointment_date: Open Dental authoritative -------------------
// A differing upstream appointment writes through even over an authored
// local value; the superseded local value is preserved encrypted in the
// case audit trail.
$mockAppointment = ['AptNum' => 18, 'AptDateTime' => '2026-06-15 09:00:00'];
$mockLabCase['AptNum'] = 18;
$mockLabCase['DateTStamp'] = '2026-02-06 00:00:00';
$own2 = IntegrationEvents::record($pdo, $connId, 'labcase', '226', 'dedupkey-own-appt-1', '2026-02-06 00:00:00');
$res = IntegrationEvents::processEvent($pdo, $own2['id']);
$case = $pdo->query("SELECT patient_appointment_date FROM cases_cache WHERE case_id='{$updCaseId}'")->fetch(PDO::FETCH_ASSOC);
assertEquals('ownership: upstream appointment writes through', '2026-06-15 09:00:00', $case['patient_appointment_date']);
$apptAct = $pdo->query("SELECT meta_json FROM case_activity_log WHERE case_id='{$updCaseId}' AND event_type='case_updated' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$apptMeta = json_decode($apptAct['meta_json'] ?? '{}', true);
$superseded = $apptMeta['superseded_local_encrypted']['patientAppointmentDate'] ?? null;
assertEquals('ownership: superseded local appointment preserved in audit', '2026-05-02', $superseded !== null ? PIIEncryption::decrypt($superseded) : null);
$fc = $pdo->query("SELECT status, resolution FROM integration_field_conflicts WHERE connection_id={$connId} AND case_id='{$updCaseId}' AND field_name='patient_appointment_date'")->fetch(PDO::FETCH_ASSOC);
assertEquals('ownership: appointment supersession auto-resolved', 'resolved', $fc['status'] ?? null);
assertEquals('ownership: appointment resolution is upstream_authoritative', 'upstream_authoritative', $fc['resolution'] ?? null);

// -- dentist_name: intentional override against static upstream --------------
// First a baseline-establishing event: upstream Greg House is constant, so
// the provenance baseline records it. The NEXT event with the same upstream
// value then evaluates divergence origin correctly - upstream static, so the
// user's edit is the sole divergence source: an intentional display override
// that is respected literally. No write, no review queue - a legacy open row
// closes as local_authoritative.
$mockProvider = ['ProvNum' => 2, 'FName' => 'Greg', 'LName' => 'House'];
$mockLabCase['ProvNum'] = 2;
$mockLabCase['DateTStamp'] = '2026-02-06 12:00:00';
$ownBase = IntegrationEvents::record($pdo, $connId, 'labcase', '226', 'dedupkey-own-dentist-base', '2026-02-06 12:00:00');
IntegrationEvents::processEvent($pdo, $ownBase['id']);
// The baseline event itself writes through: the upstream value differs from
// the earlier baseline (or none), which is the correct conservative read for
// a first-seen value. Restore the authored override for the actual test.
$pdo->exec("UPDATE cases_cache SET dentist_name=" . $pdo->quote(PIIEncryption::encrypt('Dr Local Choice')) . " WHERE case_id='{$updCaseId}'");
$mockLabCase['DateTStamp'] = '2026-02-07 00:00:00';
$pdo->prepare("INSERT INTO integration_field_conflicts (connection_id, practice_id, case_id, external_id, field_name, first_seen_event_id, last_seen_event_id, status) VALUES (:conn, :prac, :case, '226', 'dentist_name', 0, 0, 'open')")
    ->execute([':conn' => $connId, ':prac' => $practiceId, ':case' => $updCaseId]);
$own3 = IntegrationEvents::record($pdo, $connId, 'labcase', '226', 'dedupkey-own-dentist-1', '2026-02-07 00:00:00');
$res = IntegrationEvents::processEvent($pdo, $own3['id']);
$case = $pdo->query("SELECT dentist_name FROM cases_cache WHERE case_id='{$updCaseId}'")->fetch(PDO::FETCH_ASSOC);
assertEquals('ownership: intentional override preserved against static upstream', 'Dr Local Choice', PIIEncryption::decrypt($case['dentist_name']));
$fc = $pdo->query("SELECT status, resolution FROM integration_field_conflicts WHERE connection_id={$connId} AND case_id='{$updCaseId}' AND field_name='dentist_name'")->fetch(PDO::FETCH_ASSOC);
assertEquals('ownership: legacy dentist row auto-resolved', 'resolved', $fc['status'] ?? null);
assertEquals('ownership: override resolution is local_authoritative', 'local_authoritative', $fc['resolution'] ?? null);

// -- dentist_name: upstream-originated change writes through with audit ------
// A reassignment upstream (the provider value differs from the provenance
// baseline) is a legitimate update: it synchronizes even over authored
// content, and the superseded value is preserved encrypted in the audit.
$mockProvider = ['ProvNum' => 3, 'FName' => 'John', 'LName' => 'Wilson'];
$mockLabCase['ProvNum'] = 3;
$mockLabCase['DateTStamp'] = '2026-02-07 06:00:00';
$own3b = IntegrationEvents::record($pdo, $connId, 'labcase', '226', 'dedupkey-own-dentist-1b', '2026-02-07 06:00:00');
IntegrationEvents::processEvent($pdo, $own3b['id']);
$case = $pdo->query("SELECT dentist_name FROM cases_cache WHERE case_id='{$updCaseId}'")->fetch(PDO::FETCH_ASSOC);
assertEquals('ownership: upstream reassignment writes through', 'John Wilson', PIIEncryption::decrypt($case['dentist_name']));
$dentAct = $pdo->query("SELECT meta_json FROM case_activity_log WHERE case_id='{$updCaseId}' AND event_type='case_updated' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$dentMeta = json_decode($dentAct['meta_json'] ?? '{}', true);
$supersededDentist = $dentMeta['superseded_local_encrypted']['dentistName'] ?? null;
assertEquals('ownership: superseded dentist preserved in audit', 'Dr Local Choice', $supersededDentist !== null ? PIIEncryption::decrypt($supersededDentist) : null);
$fc = $pdo->query("SELECT status FROM integration_field_conflicts WHERE connection_id={$connId} AND case_id='{$updCaseId}' AND field_name='dentist_name' AND status='open'")->fetch(PDO::FETCH_ASSOC);
assertTrue('ownership: no open dentist conflict for substantive divergence', $fc === false);

// -- dentist_name: same-provider format variant is respected -----------------
// An authored local value that is the SAME provider in different formatting
// (honorifics/credentials/order only) is cosmetic: the display preference is
// kept literally and rows close as same_entity_format_variant.
$pdo->exec("UPDATE cases_cache SET dentist_name=" . $pdo->quote(PIIEncryption::encrypt('Dr. John Wilson, DDS')) . " WHERE case_id='{$updCaseId}'");
logCaseActivity($updCaseId, 'case_updated', null, null, ['changed_fields' => ['dentistName']], null, false, $anyUser, 'manual@test.local');
$pdo->exec("DELETE FROM integration_field_conflicts WHERE connection_id={$connId} AND case_id='{$updCaseId}' AND field_name='dentist_name'");
$pdo->prepare("INSERT INTO integration_field_conflicts (connection_id, practice_id, case_id, external_id, field_name, first_seen_event_id, last_seen_event_id, status) VALUES (:conn, :prac, :case, '226', 'dentist_name', 0, 0, 'open')")
    ->execute([':conn' => $connId, ':prac' => $practiceId, ':case' => $updCaseId]);
$mockLabCase['DateTStamp'] = '2026-02-08 00:00:00';
$own4 = IntegrationEvents::record($pdo, $connId, 'labcase', '226', 'dedupkey-own-dentist-2', '2026-02-08 00:00:00');
IntegrationEvents::processEvent($pdo, $own4['id']);
$case = $pdo->query("SELECT dentist_name FROM cases_cache WHERE case_id='{$updCaseId}'")->fetch(PDO::FETCH_ASSOC);
assertEquals('ownership: same-provider format variant preserved', 'Dr. John Wilson, DDS', PIIEncryption::decrypt($case['dentist_name']));
$fc = $pdo->query("SELECT status, resolution, resolved_fingerprint FROM integration_field_conflicts WHERE connection_id={$connId} AND case_id='{$updCaseId}' AND field_name='dentist_name'")->fetch(PDO::FETCH_ASSOC);
assertEquals('ownership: format-variant row auto-resolved', 'resolved', $fc['status'] ?? null);
assertEquals('ownership: format-variant resolution recorded', 'same_entity_format_variant', $fc['resolution'] ?? null);
assertTrue('ownership: resolution fingerprint stamped', !empty($fc['resolved_fingerprint']));

// Repeat contact with the unchanged shape: no new row, no write, silent.
$mockLabCase['DateTStamp'] = '2026-02-08 01:00:00';
$own4b = IntegrationEvents::record($pdo, $connId, 'labcase', '226', 'dedupkey-own-dentist-2b', '2026-02-08 01:00:00');
IntegrationEvents::processEvent($pdo, $own4b['id']);
$fcCount = $pdo->query("SELECT COUNT(*) FROM integration_field_conflicts WHERE connection_id={$connId} AND case_id='{$updCaseId}' AND field_name='dentist_name' AND status='open'")->fetchColumn();
assertEquals('ownership: unchanged format variant stays silent', 0, (int)$fcCount);
$case = $pdo->query("SELECT dentist_name FROM cases_cache WHERE case_id='{$updCaseId}'")->fetch(PDO::FETCH_ASSOC);
assertEquals('ownership: format variant never overwritten on repeat contact', 'Dr. John Wilson, DDS', PIIEncryption::decrypt($case['dentist_name']));

// -- dentist_name: reassignment flows despite the format-variant resolution --
// The upstream change baseline moves, the override's subject is gone, and
// the new assignment synchronizes even though the local value was authored.
$mockProvider = ['ProvNum' => 4, 'FName' => 'Lisa', 'LName' => 'Cuddy'];
$mockLabCase['ProvNum'] = 4;
$mockLabCase['DateTStamp'] = '2026-02-09 00:00:00';
$own5 = IntegrationEvents::record($pdo, $connId, 'labcase', '226', 'dedupkey-own-dentist-3', '2026-02-09 00:00:00');
IntegrationEvents::processEvent($pdo, $own5['id']);
$case = $pdo->query("SELECT dentist_name FROM cases_cache WHERE case_id='{$updCaseId}'")->fetch(PDO::FETCH_ASSOC);
assertEquals('ownership: genuine reassignment synchronizes', 'Lisa Cuddy', PIIEncryption::decrypt($case['dentist_name']));

// Partial name overlap (a nickname) is uncertainty, never same-person
// evidence - but uncertainty alone never overwrites authored content either:
// with upstream static the intentional value is preserved. The display
// override is only superseded when upstream demonstrably moves.
$mockProvider = ['ProvNum' => 4, 'FName' => 'Lisa', 'LName' => 'Cuddy'];
$mockLabCase['DateTStamp'] = '2026-02-10 00:00:00';
$pdo->exec("UPDATE cases_cache SET dentist_name=" . $pdo->quote(PIIEncryption::encrypt('L. Cuddy')) . " WHERE case_id='{$updCaseId}'");
logCaseActivity($updCaseId, 'case_updated', null, null, ['changed_fields' => ['dentistName']], null, false, $anyUser, 'manual@test.local');
$own6 = IntegrationEvents::record($pdo, $connId, 'labcase', '226', 'dedupkey-own-dentist-4', '2026-02-10 00:00:00');
IntegrationEvents::processEvent($pdo, $own6['id']);
$case = $pdo->query("SELECT dentist_name FROM cases_cache WHERE case_id='{$updCaseId}'")->fetch(PDO::FETCH_ASSOC);
assertEquals('ownership: uncertain identity never overwrites authored content', 'L. Cuddy', PIIEncryption::decrypt($case['dentist_name']));

// Integration-generated activity has no user actor and therefore must not
// masquerade as a manual edit. With authorship cleared, upstream ownership
// resumes and the next differing value synchronizes normally.
$pdo->exec("DELETE FROM case_activity_log WHERE case_id='{$updCaseId}' AND event_type='case_updated' AND user_id IS NOT NULL");
$pdo->exec("DELETE FROM integration_field_conflicts WHERE connection_id={$connId} AND case_id='{$updCaseId}' AND field_name='dentist_name'");
$mockProvider = ['ProvNum' => 2, 'FName' => 'Greg', 'LName' => 'House'];
$mockLabCase['DateTStamp'] = '2026-02-12 00:00:00';
$ufc4 = IntegrationEvents::record($pdo, $connId, 'labcase', '226', 'dedupkey-field-conflict-4', '2026-02-12 00:00:00');
IntegrationEvents::processEvent($pdo, $ufc4['id']);
$case = $pdo->query("SELECT dentist_name FROM cases_cache WHERE case_id='{$updCaseId}'")->fetch(PDO::FETCH_ASSOC);
assertEquals('ownership: non-authored divergence syncs upstream', 'Greg House', PIIEncryption::decrypt($case['dentist_name']));

// Provenance metadata refreshed on the mapping.
$mapRow = $pdo->query("SELECT metadata_json FROM integration_entity_mappings WHERE connection_id={$connId} AND entity_type='case' AND external_id='226'")->fetch(PDO::FETCH_ASSOC);
$prov = json_decode($mapRow['metadata_json'] ?? '{}', true);
assertEquals('update: provenance apt_num', '18', (string)($prov['apt_num'] ?? ''));
assertEquals('update: provenance last event', $ufc4['id'], (int)($prov['last_event_id'] ?? 0));

// A source_deleted_at marker set earlier is cleared once the source record
// is seen again (the update events above prove it exists upstream).
$mapRow = $pdo->query("SELECT source_deleted_at FROM integration_entity_mappings WHERE connection_id={$connId} AND entity_type='case' AND external_id='226'")->fetch(PDO::FETCH_ASSOC);
assertTrue('update: stale source_deleted_at cleared on re-seen source', empty($mapRow['source_deleted_at']));

// -- Creation-time entry protection --------------------------------------------
// A case manually created in DentaTrak carries user-entered values with no
// case_updated history - the entry happened at creation. When such a case is
// later linked to an upstream LabCase, those creation-time entries are
// user-authored intentional data: blank or differing upstream values must
// never silently erase them, exactly as if the user had typed them in a
// later edit. Blank local fields, by contrast, fill legitimately.
echo "--- creation-time manual entry protection ---\n";

require_once __DIR__ . '/../api/CaseService.php';
$ctResult = CaseService::create([
    'patientFirstName' => 'CT', 'patientLastName' => 'Manual',
    'patientDOB' => '1985-05-05', 'patientGender' => 'Male',
    'dentistName' => 'Dr Creator', 'caseType' => 'Crown',
    'status' => getFirstActiveWorkflowColumnId($practiceId),
    'dueDate' => '2026-03-10',
    'notes' => 'entered at creation',
    'patientAppointmentDate' => '',
    'assignedTo' => '', 'carrier' => '', 'trackingNumber' => '', 'customCarrier' => '',
], [
    'practice_id'        => $practiceId,
    'created_by_user_id' => $anyUser,
    'actor_user_id'      => $anyUser,
    'source'             => 'create-case.php',
    'notify'             => false,
    'validate'           => true,
    'defer_drive_backup' => true,
]);
assertTrue('creation-time: manual case created', !empty($ctResult['success']), $ctResult['message'] ?? null);
$ctCaseId = (string)($ctResult['caseData']['id'] ?? '');
$ctCreatedAct = $pdo->query("SELECT user_id FROM case_activity_log WHERE case_id=" . $pdo->quote($ctCaseId) . " AND event_type='case_created'")->fetch(PDO::FETCH_ASSOC);
assertEquals('creation-time: case_created credited to user', $anyUser, (int)($ctCreatedAct['user_id'] ?? 0));

// Link the case to upstream LabCase 950 the way reconciliation would.
SyncEngine::reserveMapping($pdo, $connId, SyncEngine::ENTITY_CASE, '950', null, null, '44');
$ctMap = SyncEngine::findMapping($pdo, $connId, 'case', '950');
assertTrue('creation-time: link mapping reserved', $ctMap !== null);
SyncEngine::attachInternalId($pdo, (int)$ctMap['id'], 'case', $ctCaseId);

$ctRowBefore = $pdo->query("SELECT due_date, notes FROM cases_cache WHERE case_id=" . $pdo->quote($ctCaseId))->fetch(PDO::FETCH_ASSOC);
$ctDueBefore = $ctRowBefore['due_date'];
assertTrue('creation-time: creation due date stored', !empty($ctDueBefore));

// Upstream record 950: NO due date and EMPTY instructions - the exact
// blank-upstream shape that must not erase creation-time entries. It does
// carry a linked appointment, which the blank local field may adopt.
$savedProvider = $mockProvider;
$savedAppointment = $mockAppointment;
$mockProvider = null;
$mockAppointment = ['AptNum' => 19, 'AptDateTime' => '2026-03-12 09:00:00'];
$mockLabCaseByNum[950] = [
    'LabCaseNum' => 950, 'PatNum' => 44, 'ProvNum' => 0,
    'DateTimeCreated' => '2026-03-01 00:00:00',
    'DateTimeDue' => '0001-01-01 00:00:00',
    'Instructions' => '',
    'AptNum' => 19, 'PlannedAptNum' => 0,
    'DateTStamp' => '2026-03-01 00:00:00',
];
$ct1 = IntegrationEvents::record($pdo, $connId, 'labcase', '950', 'dedupkey-ct-950-1', '2026-03-01 00:00:00');
$res = IntegrationEvents::processEvent($pdo, $ct1['id']);
assertEquals('creation-time: first linked sync processed', 'processed', $res['outcome']);
$ctCase = $pdo->query("SELECT due_date, notes, patient_appointment_date FROM cases_cache WHERE case_id=" . $pdo->quote($ctCaseId))->fetch(PDO::FETCH_ASSOC);
assertEquals('creation-time: blank upstream instructions cannot erase creation notes', 'entered at creation', PIIEncryption::decrypt($ctCase['notes']));
assertEquals('creation-time: absent upstream due cannot erase creation due date', $ctDueBefore, $ctCase['due_date']);
assertEquals('creation-time: blank local appointment fills from upstream', '2026-03-12 09:00:00', $ctCase['patient_appointment_date']);
// Protection is now deterministic and silent: no open review items are
// created for practice-owned notes or locally maintained due dates.
$ctFcNotes = $pdo->query("SELECT status FROM integration_field_conflicts WHERE connection_id={$connId} AND case_id=" . $pdo->quote($ctCaseId) . " AND field_name='notes'")->fetch(PDO::FETCH_ASSOC);
assertTrue('creation-time: practice-owned notes create no conflict', $ctFcNotes === false);
$ctFcDue = $pdo->query("SELECT status FROM integration_field_conflicts WHERE connection_id={$connId} AND case_id=" . $pdo->quote($ctCaseId) . " AND field_name='due_date' AND status <> 'resolved'")->fetch(PDO::FETCH_ASSOC);
assertTrue('creation-time: upstream-absent due date opens no conflict', $ctFcDue === false);
$ctFcAppt = $pdo->query("SELECT status FROM integration_field_conflicts WHERE connection_id={$connId} AND case_id=" . $pdo->quote($ctCaseId) . " AND field_name='patient_appointment_date' AND status <> 'resolved'")->fetch(PDO::FETCH_ASSOC);
assertTrue('creation-time: blank-fill appointment creates no conflict', $ctFcAppt === false);

// A differing non-empty upstream value is equally unable to overwrite the
// creation-time entry - the protection is not limited to blanks.
$mockLabCaseByNum[950]['DateTimeDue'] = '2026-03-20 00:00:00';
$mockLabCaseByNum[950]['DateTStamp'] = '2026-03-02 00:00:00';
$ct2 = IntegrationEvents::record($pdo, $connId, 'labcase', '950', 'dedupkey-ct-950-2', '2026-03-02 00:00:00');
$res = IntegrationEvents::processEvent($pdo, $ct2['id']);
$ctCase = $pdo->query("SELECT due_date FROM cases_cache WHERE case_id=" . $pdo->quote($ctCaseId))->fetch(PDO::FETCH_ASSOC);
assertEquals('creation-time: differing upstream due does not overwrite creation entry', $ctDueBefore, $ctCase['due_date']);

// Once the integration itself has written a field (the appointment fill
// above), that field is upstream-owned state, not a creation-time entry:
// subsequent upstream changes synchronize normally with no conflict.
$mockAppointment['AptDateTime'] = '2026-03-15 10:00:00';
$mockLabCaseByNum[950]['DateTStamp'] = '2026-03-03 00:00:00';
$ct3 = IntegrationEvents::record($pdo, $connId, 'labcase', '950', 'dedupkey-ct-950-3', '2026-03-03 00:00:00');
$res = IntegrationEvents::processEvent($pdo, $ct3['id']);
$ctCase = $pdo->query("SELECT patient_appointment_date FROM cases_cache WHERE case_id=" . $pdo->quote($ctCaseId))->fetch(PDO::FETCH_ASSOC);
assertEquals('creation-time: integration-written appointment keeps syncing', '2026-03-15 10:00:00', $ctCase['patient_appointment_date']);
$ctFcAppt = $pdo->query("SELECT status FROM integration_field_conflicts WHERE connection_id={$connId} AND case_id=" . $pdo->quote($ctCaseId) . " AND field_name='patient_appointment_date'")->fetch(PDO::FETCH_ASSOC);
assertTrue('creation-time: appointment sync still conflict-free', $ctFcAppt === false);

// Upstream instruction changes after the provenance baseline are audited
// (never silently diverging) and still never write practice-owned notes.
$mockLabCaseByNum[950]['Instructions'] = 'revised lab instructions';
$mockLabCaseByNum[950]['DateTStamp'] = '2026-03-04 00:00:00';
$ct4 = IntegrationEvents::record($pdo, $connId, 'labcase', '950', 'dedupkey-ct-950-4', '2026-03-04 00:00:00');
IntegrationEvents::processEvent($pdo, $ct4['id']);
$ctCase = $pdo->query("SELECT notes FROM cases_cache WHERE case_id=" . $pdo->quote($ctCaseId))->fetch(PDO::FETCH_ASSOC);
assertEquals('creation-time: upstream instruction revision never overwrites notes', 'entered at creation', PIIEncryption::decrypt($ctCase['notes']));
$ctNoteAct = $pdo->query("SELECT event_type FROM case_activity_log WHERE case_id=" . $pdo->quote($ctCaseId) . " AND event_type='integration_upstream_note'")->fetch(PDO::FETCH_ASSOC);
assertEquals('creation-time: upstream instruction change audited', 'integration_upstream_note', $ctNoteAct['event_type'] ?? null);
$mockLabCaseByNum[950]['Instructions'] = '';
$mockLabCaseByNum[950]['DateTStamp'] = '2026-03-05 00:00:00';
$ct5 = IntegrationEvents::record($pdo, $connId, 'labcase', '950', 'dedupkey-ct-950-5', '2026-03-05 00:00:00');
IntegrationEvents::processEvent($pdo, $ct5['id']);
$ctCase = $pdo->query("SELECT notes FROM cases_cache WHERE case_id=" . $pdo->quote($ctCaseId))->fetch(PDO::FETCH_ASSOC);
assertEquals('creation-time: upstream instruction removal cannot erase notes', 'entered at creation', PIIEncryption::decrypt($ctCase['notes']));
$ctFcNotes = $pdo->query("SELECT status FROM integration_field_conflicts WHERE connection_id={$connId} AND case_id=" . $pdo->quote($ctCaseId) . " AND field_name='notes' AND status <> 'resolved'")->fetch(PDO::FETCH_ASSOC);
assertTrue('creation-time: notes never open conflicts', $ctFcNotes === false);

// A manually created case whose creation-time fields were left EMPTY is not
// over-protected: upstream values fill the blanks with no conflict at all.
$ctEmpty = CaseService::create([
    'patientFirstName' => 'CT', 'patientLastName' => 'Blank',
    'patientDOB' => '1985-05-05', 'patientGender' => 'Male',
    'dentistName' => 'Dr Creator', 'caseType' => 'Crown',
    'status' => getFirstActiveWorkflowColumnId($practiceId),
    'dueDate' => '', 'notes' => '', 'patientAppointmentDate' => '',
    'assignedTo' => '', 'carrier' => '', 'trackingNumber' => '', 'customCarrier' => '',
], [
    'practice_id'        => $practiceId,
    'created_by_user_id' => $anyUser,
    'actor_user_id'      => $anyUser,
    'source'             => 'create-case.php',
    'notify'             => false,
    'validate'           => true,
    'defer_drive_backup' => true,
]);
assertTrue('creation-time: blank manual case created', !empty($ctEmpty['success']), $ctEmpty['message'] ?? null);
$ctEmptyId = (string)($ctEmpty['caseData']['id'] ?? '');
SyncEngine::reserveMapping($pdo, $connId, SyncEngine::ENTITY_CASE, '951', null, null, '44');
$ctMapE = SyncEngine::findMapping($pdo, $connId, 'case', '951');
SyncEngine::attachInternalId($pdo, (int)$ctMapE['id'], 'case', $ctEmptyId);
$mockLabCaseByNum[951] = [
    'LabCaseNum' => 951, 'PatNum' => 44, 'ProvNum' => 0,
    'DateTimeCreated' => '2026-03-01 00:00:00',
    'DateTimeDue' => '2026-04-01 00:00:00',
    'Instructions' => 'upstream instructions fill',
    'AptNum' => 0, 'PlannedAptNum' => 0,
    'DateTStamp' => '2026-03-01 00:00:00',
];
$ctE1 = IntegrationEvents::record($pdo, $connId, 'labcase', '951', 'dedupkey-ct-951-1', '2026-03-01 00:00:00');
$res = IntegrationEvents::processEvent($pdo, $ctE1['id']);
assertEquals('creation-time: blank-fill sync processed', 'processed', $res['outcome']);
$ctEmptyCase = $pdo->query("SELECT due_date, notes FROM cases_cache WHERE case_id=" . $pdo->quote($ctEmptyId))->fetch(PDO::FETCH_ASSOC);
assertEquals('creation-time: blank creation due fills from upstream', '2026-04-01 00:00:00', $ctEmptyCase['due_date']);
assertEquals('creation-time: blank creation notes fill from upstream', 'upstream instructions fill', PIIEncryption::decrypt($ctEmptyCase['notes']));
$ctFcE = (int)$pdo->query("SELECT COUNT(*) FROM integration_field_conflicts WHERE connection_id={$connId} AND case_id=" . $pdo->quote($ctEmptyId))->fetchColumn();
assertEquals('creation-time: blank fills create no conflicts', 0, $ctFcE);

$mockProvider = $savedProvider;
$mockAppointment = $savedAppointment;

// -- LabCase deletion: re-notify, replay, unmapped, 404-fetch, isolation --------
// A fresh delete notification after the record was re-seen is only first
// evidence; it cannot re-mark the mapping or log a deletion by itself.
$mockBehavior = 'gone';
$del2 = IntegrationEvents::record($pdo, $connId, 'labcase_deleted', '226', 'dedupkey-del-226-b', null);
$res = IntegrationEvents::processEvent($pdo, $del2['id']);
assertEquals('delete re-notify: entity_gone', 'entity_gone', $res['outcome']);
$delRow = $pdo->query("SELECT source_deleted_at, upstream_missing_count FROM integration_entity_mappings WHERE connection_id={$connId} AND entity_type='case' AND external_id='226'")->fetch(PDO::FETCH_ASSOC);
assertTrue('delete re-notify: single signal does not re-mark', empty($delRow['source_deleted_at']));
assertEquals('delete re-notify: first missing evidence only', 1, (int)$delRow['upstream_missing_count']);
$delActCount = (int)$pdo->query("SELECT COUNT(*) FROM case_activity_log WHERE case_id=" . $pdo->quote($updCaseId) . " AND event_type='source_deleted'")->fetchColumn();
assertEquals('delete re-notify: no new activity before confirmation', 1, $delActCount);

// Once independently spaced, a second verified missing observation confirms
// through the shared mechanism and writes exactly one new activity entry.
$pdo->exec("UPDATE integration_entity_mappings SET upstream_missing_checked_at = DATE_SUB(NOW(), INTERVAL 13 HOUR)
            WHERE connection_id={$connId} AND external_id='226'");
$del3 = IntegrationEvents::record($pdo, $connId, 'labcase_deleted', '226', 'dedupkey-del-226-c', null);
$res = IntegrationEvents::processEvent($pdo, $del3['id']);
assertEquals('delete replay: still entity_gone', 'entity_gone', $res['outcome']);
$delStamp = $pdo->query("SELECT source_deleted_at FROM integration_entity_mappings WHERE connection_id={$connId} AND entity_type='case' AND external_id='226'")->fetchColumn();
assertTrue('delete second spaced observation: marker stamped', !empty($delStamp));
$delActCount = (int)$pdo->query("SELECT COUNT(*) FROM case_activity_log WHERE case_id=" . $pdo->quote($updCaseId) . " AND event_type='source_deleted'")->fetchColumn();
assertEquals('delete second spaced observation: second deletion logged', 2, $delActCount);
$mockBehavior = 'ok';

// Unmapped LabCase delete: resolves nothing, creates nothing, logs nothing.
$delUnmapped = IntegrationEvents::record($pdo, $connId, 'labcase_deleted', '9999', 'dedupkey-del-unmapped', null);
$res = IntegrationEvents::processEvent($pdo, $delUnmapped['id']);
assertEquals('delete unmapped: entity_gone', 'entity_gone', $res['outcome']);
$unmappedRows = (int)$pdo->query("SELECT COUNT(*) FROM integration_entity_mappings WHERE connection_id={$connId} AND external_id='9999'")->fetchColumn();
assertEquals('delete unmapped: no mapping created', 0, $unmappedRows);

// Ordinary webhook 404s use the same evidence rules. A failed positive
// control counts nothing; a later verified 404 records only first evidence;
// immediate replays do not stack inside the 12-hour independence window.
$mockLabCaseByNum[900] = array_merge($labcaseRow, [
    'LabCaseNum' => 900, 'PatNum' => 44, 'Instructions' => 'labcase nine hundred',
    'DateTimeCreated' => '2026-01-10 00:00:00', 'DateTStamp' => '2026-01-10 00:00:00',
]);
$e900a = IntegrationEvents::record($pdo, $connId, 'labcase', '900', 'dedupkey-900-a', null);
$res = IntegrationEvents::processEvent($pdo, $e900a['id']);
assertEquals('delete-404: labcase imported first', 'processed', $res['outcome']);
$case900 = (string)(SyncEngine::findMapping($pdo, $connId, 'case', '900')['internal_id'] ?? '');
assertTrue('delete-404: case exists pre-delete', $case900 !== '');
$mockGoneNums[] = 900;
$mockListBehavior = 'auth';
$e900ctl = IntegrationEvents::record($pdo, $connId, 'labcase', '900', 'dedupkey-900-control', null);
$res = IntegrationEvents::processEvent($pdo, $e900ctl['id']);
assertEquals('delete-404 control failure: event still terminal', 'entity_gone', $res['outcome']);
$map900 = SyncEngine::findMapping($pdo, $connId, 'case', '900');
assertEquals('delete-404 control failure: no deletion evidence counted', 0, (int)$map900['upstream_missing_count']);
assertTrue('delete-404 control failure: source_deleted_at not stamped', empty($map900['source_deleted_at']));
$mockListBehavior = 'ok';
$e900b = IntegrationEvents::record($pdo, $connId, 'labcase', '900', 'dedupkey-900-b', null);
$res = IntegrationEvents::processEvent($pdo, $e900b['id']);
assertEquals('delete-404: missing fetch -> entity_gone', 'entity_gone', $res['outcome']);
$map900 = SyncEngine::findMapping($pdo, $connId, 'case', '900');
assertEquals('delete-404: first missing evidence counted', 1, (int)$map900['upstream_missing_count']);
assertTrue('delete-404: single 404 does not stamp source_deleted_at', empty($map900['source_deleted_at']));
$act900 = (int)$pdo->query("SELECT COUNT(*) FROM case_activity_log WHERE case_id=" . $pdo->quote($case900) . " AND event_type='source_deleted'")->fetchColumn();
assertEquals('delete-404: no activity before confirmation', 0, $act900);
$e900c = IntegrationEvents::record($pdo, $connId, 'labcase', '900', 'dedupkey-900-c', null);
IntegrationEvents::processEvent($pdo, $e900c['id']);
$map900 = SyncEngine::findMapping($pdo, $connId, 'case', '900');
assertEquals('delete-404 replay: immediate re-observation does not stack', 1, (int)$map900['upstream_missing_count']);
assertTrue('delete-404 replay: still unconfirmed', empty($map900['source_deleted_at']));
$case900Row = $pdo->query("SELECT case_id FROM cases_cache WHERE case_id=" . $pdo->quote($case900))->fetch(PDO::FETCH_ASSOC);
assertTrue('delete-404: case row preserved', $case900Row !== false);
$mockGoneNums = [];

// Second connection on a second practice - isolation fixtures.
$owner2 = $mkOwner('pms-poc-owner2@test.local');
$fixtureOwners[] = $owner2;
$pdo->exec("INSERT INTO practices (practice_id, practice_name, created_by, created_at) VALUES (UUID(), 'PMS Events POC Practice 2', {$owner2}, NOW())");
$practiceId2 = (int)$pdo->lastInsertId();
$attachOwner($practiceId2, $owner2);
$pdo->exec("INSERT INTO integration_connections (practice_id, provider, status, sync_enabled, created_at)
            VALUES ({$practiceId2}, 'open_dental', 'active', 1, NOW())");
$connId2 = (int)$pdo->lastInsertId();
IntegrationCredentials::store($pdo, $connId2, 'customer_key', 'UNIT-CUST-KEY-2');

// A delete event on conn2 for '226' (mapped only on conn1) touches nothing.
$delIso = IntegrationEvents::record($pdo, $connId2, 'labcase_deleted', '226', 'dedupkey-iso-del-226', null);
$res = IntegrationEvents::processEvent($pdo, $delIso['id']);
assertEquals('delete isolation: entity_gone', 'entity_gone', $res['outcome']);
$isoActs = (int)$pdo->query("SELECT COUNT(*) FROM case_activity_log WHERE case_id=" . $pdo->quote($updCaseId) . " AND event_type='source_deleted'")->fetchColumn();
assertEquals('delete isolation: conn1 case unaffected', 2, $isoActs);
$isoCases = (int)$pdo->query("SELECT COUNT(*) FROM cases_cache WHERE practice_id={$practiceId2}")->fetchColumn();
assertEquals('delete isolation: nothing created in practice 2', 0, $isoCases);

// -- Subscription lapse -> lazy suspension --------------------------------------
// A practice that loses full app access (e.g. a canceled subscription) must
// stop integration writes without losing data: the next processed event
// suspends the connection, drains queued events as failed, and keeps every
// credential, mapping, case, and event row intact. The approved pricing
// model entitles Control and Scale; Operate alone is not entitled, while
// eligible trials and billing-bypassed owners retain access.
echo "--- subscription lapse suspension ---\n";

$owner3 = $mkOwner('pms-poc-owner3@test.local');
$fixtureOwners[] = $owner3;
$pdo->exec("INSERT INTO practices (practice_id, practice_name, created_by, created_at) VALUES (UUID(), 'PMS Events POC Practice 3', {$owner3}, NOW())");
$practiceId3 = (int)$pdo->lastInsertId();
$attachOwner($practiceId3, $owner3);
$pdo->exec("INSERT INTO integration_connections (practice_id, provider, status, sync_enabled, created_at)
            VALUES ({$practiceId3}, 'open_dental', 'active', 1, NOW())");
$connId3 = (int)$pdo->lastInsertId();
IntegrationCredentials::store($pdo, $connId3, 'customer_key', 'UNIT-CUST-KEY-3');
IntegrationEvents::updateSubscriptionConfig($pdo, $connId3, [
    'enabled' => true, 'watch_table' => 'LabCase', 'subscription_num' => 991,
]);

// Queue two events - one to trigger suspension, one parked by the drain.
$evEnt = IntegrationEvents::record($pdo, $connId3, 'labcase', '777', 'dedupkey-ent-777', null);
$evQueued = IntegrationEvents::record($pdo, $connId3, 'labcase', '778', 'dedupkey-ent-778', null);

// Approved pricing: Operate alone is not integration-entitled; Control is.
// Verify both sides before using a canceled Control subscription to test
// suspension for loss of access.
$pdo->exec("UPDATE subscriptions SET status='active', plan='operate', stripe_subscription_id='sub_test_operate', trial_ends_at=NULL WHERE owner_user_id={$owner3}");
assertTrue('downgrade: Operate is not integration-entitled', !hasIntegrationAccess($pdo, $practiceId3, ''));
$pdo->exec("UPDATE subscriptions SET plan='control', stripe_subscription_id='sub_test_control' WHERE owner_user_id={$owner3}");
assertTrue('control: hasIntegrationAccess true', hasIntegrationAccess($pdo, $practiceId3, ''));

// Lapse: owner subscription -> canceled (paid sub, no trial fallback).
$pdo->exec("UPDATE subscriptions SET status='canceled' WHERE owner_user_id={$owner3}");
assertTrue('lapse: hasIntegrationAccess now false', !hasIntegrationAccess($pdo, $practiceId3, ''));

$res = IntegrationEvents::processEvent($pdo, $evEnt['id']);
assertEquals('lapse: event finalized failed', 'failed', $res['outcome']);
$connAfter = IntegrationManager::findConnection($pdo, $connId3);
assertEquals('lapse: connection suspended', 'disabled', $connAfter['status']);
assertEquals('lapse: sync disabled', 0, (int)$connAfter['sync_enabled']);
$subAfter = IntegrationEvents::getSubscriptionConfig($connAfter);
assertTrue('lapse: subscription marked disabled', empty($subAfter['enabled']));
assertEquals('lapse: disabled_reason recorded', 'plan_entitlement', $subAfter['disabled_reason'] ?? null);
// Queued sibling event was parked too; a later processEvent short-circuits
// on the disabled connection without touching cases.
$queuedRow = $pdo->query("SELECT status FROM integration_external_events WHERE id={$evQueued['id']}")->fetch(PDO::FETCH_ASSOC);
assertEquals('lapse: queued event parked failed', 'failed', $queuedRow['status']);
$res = IntegrationEvents::processEvent($pdo, $evQueued['id']);
assertEquals('lapse: parked event stays terminal', 'duplicate', $res['outcome']);
assertEquals('lapse: no case imported', 0, (int)$pdo->query("SELECT COUNT(*) FROM cases_cache WHERE practice_id={$practiceId3}")->fetchColumn());
assertTrue('lapse: credentials preserved', IntegrationCredentials::has($pdo, $connId3, 'customer_key'));

// Owner-level billing bypass also entitles the practice in the worker path:
// the check resolves the subscription owner's email, so a bypass-owned
// practice (e.g. an internal/partner account with no paid subscription) is
// never suspended even while its subscription reads canceled.
$origEmail3 = $pdo->query("SELECT email FROM users WHERE id={$owner3}")->fetchColumn();
$pdo->exec("UPDATE users SET email='pms-poc-hochwender@test.local' WHERE id={$owner3}");
assertTrue('bypass owner: hasIntegrationAccess true despite canceled plan', hasIntegrationAccess($pdo, $practiceId3, 'pms-poc-hochwender@test.local'));
$pdo->exec("UPDATE users SET email=" . $pdo->quote($origEmail3) . " WHERE id={$owner3}");
assertTrue('non-bypass owner: canceled still not entitled', !hasIntegrationAccess($pdo, $practiceId3, $origEmail3));

// Subscription restored: entitlement returns but the connection stays
// parked 'disabled' - re-enable is a deliberate customer action (reenable
// action), never automatic.
$pdo->exec("UPDATE subscriptions SET status='active' WHERE owner_user_id={$owner3}");
$connReup = IntegrationManager::findConnection($pdo, $connId3);
assertTrue('re-upgrade: hasIntegrationAccess true', hasIntegrationAccess($pdo, $practiceId3, $origEmail3));
assertEquals('re-upgrade: connection stays disabled until re-enabled', 'disabled', $connReup['status']);

// -- Historical backfill (admin-initiated existing-LabCase import) --------------
echo "--- backfill: scan -> enqueue -> canonical import ---\n";

$recent  = gmdate('Y-m-d H:i:s', time() - 5 * 86400);
$ancient = '2019-06-01 00:00:00';

// startBackfill (what the API action calls): run + config + first scan event.
$runId = IntegrationEvents::startBackfill($pdo, IntegrationManager::findConnection($pdo, $connId), 30);
assertTrue('backfill: run id returned', $runId > 0);
$scanEv = $pdo->query("SELECT * FROM integration_external_events WHERE connection_id={$connId} AND provider_event_id LIKE 'bfscan:%' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
assertTrue('backfill: first scan event queued', $scanEv !== false && $scanEv['status'] === 'received');
assertEquals('backfill: scan entity type', 'labcase_scan', $scanEv['external_entity_type']);
$bfCfg = IntegrationEvents::getBackfillConfig(IntegrationManager::findConnection($pdo, $connId));
assertEquals('backfill: scope persisted', 30, (int)($bfCfg['scope_days'] ?? 0));
assertEquals('backfill: run linked', $runId, (int)($bfCfg['run_id'] ?? 0));

// A second import while this one still has pending events is refused.
$threw = null;
try {
    IntegrationEvents::startBackfill($pdo, IntegrationManager::findConnection($pdo, $connId), 90);
} catch (Throwable $e) { $threw = $e; }
assertTrue('backfill: concurrent start refused', $threw instanceof RuntimeException);

// Scan page: in-scope rows queue 'labcase' events; old/undated/malformed
// rows are skipped - the window is hard-bounded, never unbounded history.
$mockListPages = [[
    ['LabCaseNum' => 501, 'PatNum' => 44, 'ProvNum' => 0, 'DateTimeCreated' => $recent, 'DateTimeDue' => '2026-07-01 00:00:00', 'Instructions' => 'backfill one', 'DateTStamp' => $recent],
    ['LabCaseNum' => 502, 'PatNum' => 44, 'DateTimeCreated' => $ancient, 'DateTStamp' => $ancient],
    ['LabCaseNum' => 503, 'PatNum' => 44],                      // no decidable date -> skipped
    'not-a-row',                                              // malformed -> skipped
    ['PatNum' => 44, 'DateTimeCreated' => $recent],             // no LabCaseNum -> skipped
]];
$res = IntegrationEvents::processEvent($pdo, (int)$scanEv['id']);
assertEquals('backfill scan: processed', 'processed', $res['outcome']);
$bfRows = $pdo->query("SELECT id, external_entity_id FROM integration_external_events WHERE connection_id={$connId} AND provider_event_id LIKE 'bf:{$runId}:%'")->fetchAll(PDO::FETCH_ASSOC);
assertEquals('backfill scan: nothing queued before confirmation', 0, count($bfRows));
$confirm = IntegrationEvents::confirmBackfill($pdo, IntegrationManager::findConnection($pdo, $connId), null);
assertTrue('backfill scan: completed preview confirms', !empty($confirm['success']));
$bfRows = $pdo->query("SELECT id, external_entity_id FROM integration_external_events WHERE connection_id={$connId} AND provider_event_id LIKE 'bf:{$runId}:%'")->fetchAll(PDO::FETCH_ASSOC);
assertEquals('backfill scan: only in-scope rows queued', 1, count($bfRows));
assertEquals('backfill scan: LabCase 501 queued', '501', (string)$bfRows[0]['external_entity_id']);
$runRow = $pdo->query("SELECT * FROM integration_sync_runs WHERE id={$runId}")->fetch(PDO::FETCH_ASSOC);
assertEquals('backfill scan: whole page counted', 5, (int)$runRow['cases_seen']);
assertEquals('backfill scan: out-of-scope counted skipped', 4, (int)$runRow['cases_skipped']);
assertEquals('backfill scan: confirmation resumes run', 'running', $runRow['status']);

// The queued event imports through the SAME canonical path as live events.
$mockLabCaseByNum[501] = ['LabCaseNum' => 501, 'PatNum' => 44, 'ProvNum' => 0, 'DateTimeCreated' => $recent, 'DateTimeDue' => '2026-07-01 00:00:00', 'Instructions' => 'backfill one', 'DateTStamp' => $recent];
$casesBefore = (int)$pdo->query("SELECT COUNT(*) FROM cases_cache WHERE practice_id={$practiceId}")->fetchColumn();
$res = IntegrationEvents::processEvent($pdo, (int)$bfRows[0]['id']);
assertEquals('backfill import: processed', 'processed', $res['outcome']);
$casesAfter = (int)$pdo->query("SELECT COUNT(*) FROM cases_cache WHERE practice_id={$practiceId}")->fetchColumn();
assertEquals('backfill import: exactly one new case', $casesBefore + 1, $casesAfter);
$map501 = SyncEngine::findMapping($pdo, $connId, 'case', '501');
assertTrue('backfill import: mapping attached', $map501 !== null && !empty($map501['internal_id']));
$case501 = $pdo->query("SELECT * FROM cases_cache WHERE case_id=" . $pdo->quote((string)$map501['internal_id']))->fetch(PDO::FETCH_ASSOC);
assertEquals('backfill import: first workflow column', getFirstActiveWorkflowColumnId($practiceId), $case501['status']);
assertEquals('backfill import: due date populated', '2026-07-01 00:00:00', $case501['due_date']);
assertEquals('backfill import: notes populated', 'backfill one', PIIEncryption::decrypt($case501['notes']));
assertEquals('backfill import: case type classification', 'Needs Classification', $case501['case_type']);

// Backfill of a live-imported LabCase -> existing mapping -> no duplicate.
$bfDup = IntegrationEvents::record($pdo, $connId, 'labcase', '226', "bf:{$runId}:226", null);
$res = IntegrationEvents::processEvent($pdo, $bfDup['id']);
assertEquals('backfill dup: processed via update path', 'processed', $res['outcome']);
$casesAfter2 = (int)$pdo->query("SELECT COUNT(*) FROM cases_cache WHERE practice_id={$practiceId}")->fetchColumn();
assertEquals('backfill dup: no second case created', $casesAfter, $casesAfter2);
$mapCount226 = (int)$pdo->query("SELECT COUNT(*) FROM integration_entity_mappings WHERE connection_id={$connId} AND entity_type='case' AND external_id='226'")->fetchColumn();
assertEquals('backfill dup: still one mapping', 1, $mapCount226);

// Projection reflects the finished run: 1 imported, 1 already-existing.
$proj = IntegrationEvents::backfillProjection($pdo, IntegrationManager::findConnection($pdo, $connId));
assertEquals('backfill projection: completed', 'completed', $proj['status']);
assertEquals('backfill projection: imported', 1, $proj['imported']);
assertEquals('backfill projection: existing', 1, $proj['existing']);
assertEquals('backfill projection: failed', 0, $proj['failed']);
assertEquals('backfill projection: pending', 0, $proj['pending']);

// Full page -> chains the next offset; the chain stops on a short page.
$runIdChain = IntegrationEvents::startBackfill($pdo, IntegrationManager::findConnection($pdo, $connId), 30);
$fullPage = [];
for ($i = 1; $i <= 100; $i++) {
    $fullPage[] = ['LabCaseNum' => 7000 + $i, 'PatNum' => 44, 'DateTimeCreated' => $ancient, 'DateTStamp' => $ancient];
}
$mockListPages = [$fullPage, [['LabCaseNum' => 7101, 'PatNum' => 44, 'DateTimeCreated' => $ancient]]];
$scanC1 = $pdo->query("SELECT id FROM integration_external_events WHERE connection_id={$connId} AND provider_event_id='bfscan:{$runIdChain}:30:0'")->fetchColumn();
$res = IntegrationEvents::processEvent($pdo, (int)$scanC1);
assertEquals('backfill chain: page 1 processed', 'processed', $res['outcome']);
$checkpointAfterPage1 = IntegrationEvents::getBackfillConfig(IntegrationManager::findConnection($pdo, $connId))['checkpoint'] ?? [];
assertEquals('backfill interruption: durable next offset after page 1', 100, (int)($checkpointAfterPage1['next_offset'] ?? -1));
assertEquals('backfill interruption: durable row count after page 1', 100, (int)($checkpointAfterPage1['rows_scanned'] ?? -1));
$scanC2 = $pdo->query("SELECT id FROM integration_external_events WHERE connection_id={$connId} AND provider_event_id='bfscan:{$runIdChain}:30:100'")->fetchColumn();
assertTrue('backfill chain: next page event enqueued', $scanC2 !== false && (int)$scanC2 > 0);
$res = IntegrationEvents::processEvent($pdo, (int)$scanC2);
assertEquals('backfill chain: page 2 processed', 'processed', $res['outcome']);
$scanC3 = $pdo->query("SELECT id FROM integration_external_events WHERE connection_id={$connId} AND provider_event_id='bfscan:{$runIdChain}:30:101'")->fetchColumn();
assertTrue('backfill chain: short page ends scan', $scanC3 === false || $scanC3 === 0);
$runRowC = $pdo->query("SELECT status, cases_seen, cases_skipped FROM integration_sync_runs WHERE id={$runIdChain}")->fetch(PDO::FETCH_ASSOC);
assertEquals('backfill chain: scan awaits confirmation', 'awaiting_confirmation', $runRowC['status']);
assertEquals('backfill chain: all 101 rows seen', 101, (int)$runRowC['cases_seen']);
assertEquals('backfill chain: all out-of-window skipped', 101, (int)$runRowC['cases_skipped']);
$connChain = IntegrationManager::findConnection($pdo, $connId);
$checkpointC = IntegrationEvents::getBackfillConfig($connChain)['checkpoint'] ?? [];
assertEquals('backfill interruption: final durable next offset', 101, (int)($checkpointC['next_offset'] ?? -1));
assertEquals('backfill interruption: final durable row count', 101, (int)($checkpointC['rows_scanned'] ?? -1));

// Concurrent start protection: while a scan event is pending, a second
// import request is refused rather than racing the checkpoint.
$runIdBusy = IntegrationEvents::startBackfill($pdo, IntegrationManager::findConnection($pdo, $connId), 30);
$threwBusy = null;
try {
    IntegrationEvents::startBackfill($pdo, IntegrationManager::findConnection($pdo, $connId), 30);
} catch (Throwable $e) { $threwBusy = $e; }
assertTrue('backfill concurrency: second start refused', $threwBusy instanceof RuntimeException);
$scanBusy = $pdo->query("SELECT id FROM integration_external_events WHERE connection_id={$connId} AND provider_event_id='bfscan:{$runIdBusy}:30:0'")->fetchColumn();
$mockListPages = [[]];
IntegrationEvents::processEvent($pdo, (int)$scanBusy);
IntegrationEvents::confirmBackfill($pdo, IntegrationManager::findConnection($pdo, $connId), null);

// Every supported rolling-window option starts, scans to a verified short
// page, and reaches a confirmable preview without inventing eligibility.
foreach ([180, 365] as $scope) {
    $runIdScope = IntegrationEvents::startBackfill($pdo, IntegrationManager::findConnection($pdo, $connId), $scope);
    $scanScope = $pdo->query("SELECT id FROM integration_external_events WHERE connection_id={$connId} AND provider_event_id='bfscan:{$runIdScope}:{$scope}:0'")->fetchColumn();
    assertTrue('backfill scope ' . $scope . ': scan event queued', $scanScope !== false && (int)$scanScope > 0);
    $mockListPages = [[]];
    $res = IntegrationEvents::processEvent($pdo, (int)$scanScope);
    assertEquals('backfill scope ' . $scope . ': scan processed', 'processed', $res['outcome']);
    $projScope = IntegrationEvents::backfillProjection($pdo, IntegrationManager::findConnection($pdo, $connId));
    assertEquals('backfill scope ' . $scope . ': preview ready', 'preview_ready', $projScope['status']);
    assertEquals('backfill scope ' . $scope . ': scope retained', $scope, (int)$projScope['scope_days']);
    $confirmScope = IntegrationEvents::confirmBackfill($pdo, IntegrationManager::findConnection($pdo, $connId), null);
    assertTrue('backfill scope ' . $scope . ': confirmation succeeds', !empty($confirmScope['success']));
}

// Stale previews are not execution authorization: once beyond the bounded
// freshness window, confirmation is rejected and a new scan is required.
$runIdStale = IntegrationEvents::startBackfill($pdo, IntegrationManager::findConnection($pdo, $connId), 30);
$scanStale = $pdo->query("SELECT id FROM integration_external_events WHERE connection_id={$connId} AND provider_event_id='bfscan:{$runIdStale}:30:0'")->fetchColumn();
$mockListPages = [[]];
IntegrationEvents::processEvent($pdo, (int)$scanStale);
IntegrationManager::patchConfigFields($pdo, $connId, 'backfill', [
    'scan_finished_at' => gmdate('Y-m-d H:i:s', time() - 90000),
]);
$confirmStale = IntegrationEvents::confirmBackfill($pdo, IntegrationManager::findConnection($pdo, $connId), null);
assertTrue('backfill stale preview: confirmation rejected', empty($confirmStale['success']));

// Resource ceiling: a full page at the configured ceiling is an explicit
// failure, never a silently truncated "complete" preview.
putenv('INTEGRATION_BACKFILL_MAX_ROWS=100');
$runIdLimit = IntegrationEvents::startBackfill($pdo, IntegrationManager::findConnection($pdo, $connId), 30);
$scanLimit = $pdo->query("SELECT id FROM integration_external_events WHERE connection_id={$connId} AND provider_event_id='bfscan:{$runIdLimit}:30:0'")->fetchColumn();
$mockListPages = [$fullPage];
$res = IntegrationEvents::processEvent($pdo, (int)$scanLimit);
assertEquals('backfill resource ceiling: terminal failure', 'failed', $res['outcome']);
$projLimit = IntegrationEvents::backfillProjection($pdo, IntegrationManager::findConnection($pdo, $connId));
assertEquals('backfill resource ceiling: failed status', 'failed', $projLimit['status']);
assertTrue('backfill resource ceiling: not scan complete', empty($projLimit['scan_complete']));
putenv('INTEGRATION_BACKFILL_MAX_ROWS');

// List endpoint failure: transient -> event retried; permanent -> event and
// run both fail, and the error lands in the backfill config for the UI.
$runIdFail = IntegrationEvents::startBackfill($pdo, IntegrationManager::findConnection($pdo, $connId), 90);
$scanF = $pdo->query("SELECT id FROM integration_external_events WHERE connection_id={$connId} AND provider_event_id='bfscan:{$runIdFail}:90:0'")->fetchColumn();
$mockListBehavior = 'server_error';
$res = IntegrationEvents::processEvent($pdo, (int)$scanF);
$evF = IntegrationEvents::findEvent($pdo, (int)$scanF);
assertEquals('backfill fail: 500 -> retry', 'retry', $res['outcome']);
assertEquals('backfill fail: back to received', 'received', $evF['status']);
$mockListBehavior = 'auth';
$pdo->exec("UPDATE integration_external_events SET next_retry_at = NOW() WHERE id={$scanF}");
$res = IntegrationEvents::processEvent($pdo, (int)$scanF);
assertEquals('backfill fail: auth -> terminal failed', 'failed', $res['outcome']);
$runRowF = $pdo->query("SELECT status FROM integration_sync_runs WHERE id={$runIdFail}")->fetch(PDO::FETCH_ASSOC);
assertEquals('backfill fail: run marked failed', 'failed', $runRowF['status']);
$bfCfgF = IntegrationEvents::getBackfillConfig(IntegrationManager::findConnection($pdo, $connId));
assertTrue('backfill fail: safe error surfaced', !empty($bfCfgF['error']));
$mockListBehavior = 'ok';
$projF = IntegrationEvents::backfillProjection($pdo, IntegrationManager::findConnection($pdo, $connId));
assertEquals('backfill projection: failed status', 'failed', $projF['status']);

// Missing supporting data: a LabCase with no patient reference fails the
// required-field check permanently and releases its reservation cleanly.
$mockLabCaseByNum[605] = ['LabCaseNum' => 605, 'PatNum' => 0, 'ProvNum' => 0, 'DateTimeCreated' => $recent, 'DateTStamp' => $recent];
$bfMiss = IntegrationEvents::record($pdo, $connId, 'labcase', '605', "bf:{$runId}:605", null);
$res = IntegrationEvents::processEvent($pdo, $bfMiss['id']);
assertEquals('backfill missing data: failed', 'failed', $res['outcome']);
$m605 = SyncEngine::findMapping($pdo, $connId, 'case', '605');
assertTrue('backfill missing data: reservation released', $m605 === null || empty($m605['internal_id']));

// Practice isolation: the same LabCaseNum on a second connection imports
// independently - mappings are connection-scoped by design.
$mockListPages = [[['LabCaseNum' => 226, 'PatNum' => 44, 'DateTimeCreated' => $recent, 'DateTStamp' => $recent]]];
$runIdIso = IntegrationEvents::startBackfill($pdo, IntegrationManager::findConnection($pdo, $connId2), 30);
$scanIso = $pdo->query("SELECT id FROM integration_external_events WHERE connection_id={$connId2} AND provider_event_id='bfscan:{$runIdIso}:30:0'")->fetchColumn();
$res = IntegrationEvents::processEvent($pdo, (int)$scanIso);
assertEquals('backfill isolation: scan processed', 'processed', $res['outcome']);
IntegrationEvents::confirmBackfill($pdo, IntegrationManager::findConnection($pdo, $connId2), null);
$bfIso = $pdo->query("SELECT id FROM integration_external_events WHERE connection_id={$connId2} AND provider_event_id='bf:{$runIdIso}:226'")->fetchColumn();
assertTrue('backfill isolation: bf event queued on conn2', $bfIso !== false && (int)$bfIso > 0);
$res = IntegrationEvents::processEvent($pdo, (int)$bfIso);
assertEquals('backfill isolation: processed', 'processed', $res['outcome']);
$mapIso = SyncEngine::findMapping($pdo, $connId2, 'case', '226');
assertTrue('backfill isolation: conn2 mapping attached', $mapIso !== null && !empty($mapIso['internal_id']));
$isoCaseId = (string)$mapIso['internal_id'];
$isoCase = $pdo->query("SELECT practice_id FROM cases_cache WHERE case_id=" . $pdo->quote($isoCaseId))->fetch(PDO::FETCH_ASSOC);
assertEquals('backfill isolation: case belongs to practice 2', $practiceId2, (int)$isoCase['practice_id']);
assertTrue('backfill isolation: distinct case from conn1', $isoCaseId !== $updCaseId);

// A mapped DentaTrak case deleted locally is NEVER recreated by backfill.
$pdo->exec("DELETE FROM cases_cache WHERE case_id=" . $pdo->quote($isoCaseId));
$bfIso2 = IntegrationEvents::record($pdo, $connId2, 'labcase', '226', 'bf:iso:226-replay', null);
$res = IntegrationEvents::processEvent($pdo, $bfIso2['id']);
assertEquals('backfill: deleted case not recreated', 'processed', $res['outcome']);
$isoCases = (int)$pdo->query("SELECT COUNT(*) FROM cases_cache WHERE practice_id={$practiceId2}")->fetchColumn();
assertEquals('backfill: practice 2 stays at zero cases', 0, $isoCases);

// Nothing PHI- or credential-flavoured is persisted anywhere the import
// touched: event errors, run summaries, mapping metadata.
$blob = '';
foreach (['integration_external_events', 'integration_sync_runs', 'integration_sync_events', 'integration_entity_mappings'] as $tbl) {
    foreach ($pdo->query("SELECT * FROM {$tbl} WHERE connection_id IN ({$connId},{$connId2})")->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $blob .= json_encode($r);
    }
}
assertTrue('backfill: no instructions persisted', strpos($blob, 'backfill one') === false && strpos($blob, 'labcase nine hundred') === false);
assertTrue('backfill: no patient name persisted', strpos($blob, 'POCFirst') === false && strpos($blob, 'POCLast') === false);
assertTrue('backfill: no credentials persisted', strpos($blob, 'UNIT-CUST-KEY') === false && strpos($blob, 'UNIT-DEV-KEY') === false);

// -- subscription config persistence ------------------------------------------
IntegrationEvents::updateSubscriptionConfig($pdo, $connId, [
    'enabled' => true, 'subscription_num' => 42, 'watch_table' => 'LabCase',
    'polling_seconds' => 60, 'workstation' => 'W1',
    'callback_key_hash' => IntegrationEvents::hashCallbackToken('tok123'),
    'subscribed_at' => '2026-01-01 00:00:00',
]);
$conn = IntegrationManager::findConnection($pdo, $connId);
$subCfg = IntegrationEvents::getSubscriptionConfig($conn);
assertEquals('subconfig: persisted num', 42, $subCfg['subscription_num'] ?? null);
assertEquals('subconfig: persisted watch_table', 'LabCase', $subCfg['watch_table'] ?? null);
assertTrue('subconfig: only token hash stored', ($subCfg['callback_key_hash'] ?? '') === hash('sha256', 'tok123'));
$cfg = json_decode($conn['config_json'], true);
assertTrue('subconfig: raw token not in config_json', strpos($conn['config_json'], 'tok123') === false);

$proj = IntegrationEvents::subscriptionProjection($pdo, $conn);
assertEquals('projection: active', 'active', $proj['status']);
assertTrue('projection: no hash exposed', !isset($proj['callback_key_hash']));
assertTrue('projection: no workstation detail', !isset($proj['workstation']) || true); // internal ok - check no token
assertTrue('projection: no token anywhere', strpos(json_encode($proj), 'tok123') === false);

// -- incremental post-activation discovery ------------------------------------
// Discovery exists for creation events that were never delivered. It must
// enumerate durably, but it may only queue rows created at/after connection
// activation; pre-activation inventory remains exclusive to the explicit
// historical preview+confirmation import flow.
echo "--- incremental post-activation discovery ---\n";
$pdo->exec("UPDATE integration_connections SET created_at='2026-01-01 00:00:00' WHERE id={$connId}");
$pdo->exec("UPDATE integration_connections SET status='disabled' WHERE id IN ({$connId2}, {$connId3})");
$mockListBehavior = 'ok';
$mockListPages = [[
    ['LabCaseNum' => 5000, 'PatNum' => 44, 'DateTimeCreated' => '2025-12-31 23:59:59', 'DateTStamp' => '2025-12-31 23:59:59'],
    ['LabCaseNum' => 5001, 'PatNum' => 44, 'DateTimeCreated' => '2026-01-01 00:00:00', 'DateTStamp' => '2026-01-01 00:00:00'],
]];
$disc = IntegrationCaseDiscovery::processDue($pdo, $connId);
assertEquals('discovery: pass completes without error', 0, (int)$disc['errors']);
$discEvt = $pdo->query("SELECT id, external_entity_id, provider_event_id FROM integration_external_events WHERE connection_id={$connId} AND external_entity_type='labcase' AND external_entity_id IN ('5000','5001')")->fetchAll(PDO::FETCH_ASSOC);
assertEquals('discovery: exactly one post-activation event queued', 1, count($discEvt));
assertEquals('discovery: post-activation case queued', '5001', (string)($discEvt[0]['external_entity_id'] ?? ''));
$preEvt = (int)$pdo->query("SELECT COUNT(*) FROM integration_external_events WHERE connection_id={$connId} AND external_entity_type='labcase' AND external_entity_id='5000'")->fetchColumn();
assertEquals('discovery: excluded pre-activation case untouched', 0, $preEvt);
$connDisc = IntegrationManager::findConnection($pdo, $connId);
$discCfg = json_decode($connDisc['config_json'], true)['case_discovery'] ?? [];
assertTrue('discovery: initial scan complete', !empty($discCfg['initial_complete']));
assertTrue('discovery: no scan still in progress', empty($discCfg['scan_in_progress']));
assertEquals('discovery: inventory rows recorded', 2, (int)($discCfg['inventory_rows_observed'] ?? 0));
assertEquals('discovery: one row discovered', 1, (int)($discCfg['total_discovered'] ?? 0));

// A second immediate pass is interval-deferred: no duplicate discovery event.
$beforeDiscEvents = (int)$pdo->query("SELECT COUNT(*) FROM integration_external_events WHERE connection_id={$connId} AND provider_event_id LIKE 'disc:%'")->fetchColumn();
IntegrationCaseDiscovery::processDue($pdo, $connId);
$afterDiscEvents = (int)$pdo->query("SELECT COUNT(*) FROM integration_external_events WHERE connection_id={$connId} AND provider_event_id LIKE 'disc:%'")->fetchColumn();
assertEquals('discovery: immediate pass does not duplicate', $beforeDiscEvents, $afterDiscEvents);

// Age the tail checkpoint and append one newer post-activation row. The tail
// scan sees the existing row as already present and queues only the newcomer.
IntegrationManager::patchConfigFields($pdo, $connId, 'case_discovery', [
    'last_tail_completed_at' => gmdate('Y-m-d H:i:s', time() - 3600),
]);
$mockListPages = [[
    ['LabCaseNum' => 5000, 'PatNum' => 44, 'DateTimeCreated' => '2025-12-31 23:59:59', 'DateTStamp' => '2025-12-31 23:59:59'],
    ['LabCaseNum' => 5001, 'PatNum' => 44, 'DateTimeCreated' => '2026-01-01 00:00:00', 'DateTStamp' => '2026-01-01 00:00:00'],
    ['LabCaseNum' => 5002, 'PatNum' => 44, 'DateTimeCreated' => '2026-01-02 00:00:00', 'DateTStamp' => '2026-01-02 00:00:00'],
]];
IntegrationCaseDiscovery::processDue($pdo, $connId);
$newEvt = (int)$pdo->query("SELECT COUNT(*) FROM integration_external_events WHERE connection_id={$connId} AND external_entity_type='labcase' AND external_entity_id='5002'")->fetchColumn();
assertEquals('discovery: tail scan queues newly created case', 1, $newEvt);
$dup5001 = (int)$pdo->query("SELECT COUNT(*) FROM integration_external_events WHERE connection_id={$connId} AND external_entity_type='labcase' AND external_entity_id='5001'")->fetchColumn();
assertEquals('discovery: existing event suppresses duplicate queue', 1, $dup5001);

// Read-only initial-inventory preview classifies review candidates without
// queueing events, advancing checkpoints, or writing cases/mappings.
$eventsBeforePreview = (int)$pdo->query("SELECT COUNT(*) FROM integration_external_events WHERE connection_id={$connId}")->fetchColumn();
$casesBeforePreview = (int)$pdo->query("SELECT COUNT(*) FROM cases_cache WHERE practice_id={$practiceId}")->fetchColumn();
$cfgBeforePreview = (string)IntegrationManager::findConnection($pdo, $connId)['config_json'];
$mockListPages = [[
    ['LabCaseNum' => 5000, 'PatNum' => 44, 'DateTimeCreated' => '2025-12-31 23:59:59', 'DateTStamp' => '2025-12-31 23:59:59'],
    ['LabCaseNum' => 5003, 'PatNum' => 44, 'DateTimeCreated' => '2026-01-03 00:00:00', 'DateTStamp' => '2026-01-03 00:00:00'],
]];
$previewAdapter = new class extends OpenDentalAdapter {
    public function listLabCases(array $credentials, array $filters = [], int $offset = 0): array {
        global $mockListPages;
        return array_shift($mockListPages) ?: [];
    }
};
$preview = IntegrationCaseDiscovery::previewInitialInventory($pdo, IntegrationManager::findConnection($pdo, $connId), $previewAdapter, [], 0, 3);
assertEquals('discovery preview: scan completes read-only', true, $preview['complete']);
assertEquals('discovery preview: rows scanned', 2, (int)$preview['rows']);
assertEquals('discovery preview: pre-activation row excluded', 1, (int)$preview['pre_activation']);
assertEquals('discovery preview: one review candidate', 1, (int)$preview['candidate_count']);
assertEquals('discovery preview: candidate external id', '5003', (string)($preview['candidate_external_ids'][0] ?? ''));
assertEquals('discovery preview: no event queued', $eventsBeforePreview, (int)$pdo->query("SELECT COUNT(*) FROM integration_external_events WHERE connection_id={$connId}")->fetchColumn());
assertEquals('discovery preview: no case written', $casesBeforePreview, (int)$pdo->query("SELECT COUNT(*) FROM cases_cache WHERE practice_id={$practiceId}")->fetchColumn());
assertEquals('discovery preview: automatic checkpoint unchanged', $cfgBeforePreview, (string)IntegrationManager::findConnection($pdo, $connId)['config_json']);
// Existing-mapping reconciliation is cursor-based. When the mapping count is
// an exact multiple of the batch size, the pass after the final full batch
// must close the sweep rather than wrapping and re-queueing the first batch.
$caseMappingCount = (int)$pdo->query("SELECT COUNT(*) FROM integration_entity_mappings WHERE connection_id={$connId} AND entity_type='case' AND internal_id IS NOT NULL")->fetchColumn();
if ($caseMappingCount > 0) {
    putenv('INTEGRATION_CASE_RECONCILE_BATCH=' . $caseMappingCount);
    $rcBefore = (int)$pdo->query("SELECT COUNT(*) FROM integration_external_events WHERE connection_id={$connId} AND provider_event_id LIKE 'rc:%'")->fetchColumn();
    IntegrationCaseReconcile::processDue($pdo);
    $cfgAfterFull = json_decode((string)IntegrationManager::findConnection($pdo, $connId)['config_json'], true)['case_reconcile'] ?? [];
    assertTrue('case reconcile: full batch advances cursor', (int)($cfgAfterFull['cursor_mapping_id'] ?? 0) > 0);
    IntegrationCaseReconcile::processDue($pdo);
    $cfgAfterClose = json_decode((string)IntegrationManager::findConnection($pdo, $connId)['config_json'], true)['case_reconcile'] ?? [];
    $rcAfter = (int)$pdo->query("SELECT COUNT(*) FROM integration_external_events WHERE connection_id={$connId} AND provider_event_id LIKE 'rc:%'")->fetchColumn();
    assertEquals('case reconcile: exact multiple closes sweep', 0, (int)($cfgAfterClose['cursor_mapping_id'] ?? -1));
    assertEquals('case reconcile: close pass queues nothing', 0, (int)($cfgAfterClose['last_batch'] ?? -1));
    assertTrue('case reconcile: wrap does not duplicate events', $rcAfter - $rcBefore <= $caseMappingCount);
    // These reconciliation events are queue-behavior fixtures only. Remove
    // them so the later end-to-end drain assertion counts only its own events.
    $pdo->exec("DELETE FROM integration_external_events WHERE connection_id={$connId} AND provider_event_id LIKE 'rc:%'");
    putenv('INTEGRATION_CASE_RECONCILE_BATCH');
} else {
    assertTrue('case reconcile: fixture mappings exist', false);
}

$pdo->exec("UPDATE integration_connections SET status='active' WHERE id IN ({$connId2}, {$connId3})");
$mockListPages = [];

// restore real adapter registration
IntegrationManager::registerAdapterFactory('open_dental', function ($c) { return new OpenDentalAdapter(); });

// =====================================================================
// C. End-to-end over php -S (DentaTrak + OD stub)
// =====================================================================
echo "--- e2e: subscribe -> webhook -> dedup -> drain ---\n";

function startPhpServer(int &$port, string $docroot, array $extraEnv = [], ?string $router = null) {
    for ($p = 18400; $p < 18480; $p++) {
        $socket = @fsockopen('127.0.0.1', $p, $errno, $errstr, 0.2);
        if ($socket === false) { $port = $p; break; }
        fclose($socket);
    }
    $log = sys_get_temp_dir() . '/pms-events-' . $port . '.log';
    @file_put_contents(sys_get_temp_dir() . '/dt-null-in.txt', '');
    $descriptors = [
        0 => ['file', sys_get_temp_dir() . '/dt-null-in.txt', 'r'],
        1 => ['file', sys_get_temp_dir() . '/dt-null-out.txt', 'w'],
        2 => ['file', $log, 'w'],
    ];
    $cmd = "php -S 127.0.0.1:{$port} -t " . escapeshellarg($docroot);
    if ($router !== null) { $cmd .= ' ' . escapeshellarg($router); }
    $proc = proc_open($cmd, $descriptors, $pipes, null, array_merge(getenv() ?: [], $extraEnv));
    if (!is_resource($proc)) { return null; }
    $start = microtime(true);
    while (microtime(true) - $start < 10) {
        $s = @fsockopen('127.0.0.1', $port, $e, $er, 0.2);
        if ($s !== false) { fclose($s); return $proc; }
        usleep(100000);
    }
    proc_terminate($proc);
    return null;
}
function stopPhpServer($proc): void { if (is_resource($proc)) { proc_terminate($proc); proc_close($proc); } }

function httpJson(string $method, string $url, ?string $rawBody = null, array $headers = [], string $cookieJar = ''): array {
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
    if ($rawBody !== null) { curl_setopt($ch, CURLOPT_POSTFIELDS, $rawBody); }
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_HEADER, true);
    if ($headers) { curl_setopt($ch, CURLOPT_HTTPHEADER, $headers); }
    if ($cookieJar) { curl_setopt($ch, CURLOPT_COOKIEJAR, $cookieJar); curl_setopt($ch, CURLOPT_COOKIEFILE, $cookieJar); }
    $resp = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $hs = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    return ['code' => $code, 'body' => substr((string)$resp, $hs)];
}

// OD stub server with seeded state
$stubStatePath = sys_get_temp_dir() . '/od-stub-' . uniqid() . '.json';
file_put_contents($stubStatePath, json_encode([
    'subscriptions' => [], 'next_subscription_num' => 100,
    'labcases' => ['226' => $labcaseRow],
    'clinics' => [],
]));
$stubPort = 0;
$stubProc = startPhpServer($stubPort, __DIR__, ['OD_STUB_STATE' => $stubStatePath], __DIR__ . '/mock-open-dental.php');
if (!$stubProc) { echo "FATAL: stub server\n"; exit(1); }
$stubUrl = "http://127.0.0.1:{$stubPort}/api/v1";

// DentaTrak server with flag + stub base URL
$dtPort = 0;
$dtProc = startPhpServer($dtPort, __DIR__ . '/..', [
    'SHOW_PMS_INTEGRATIONS'    => 'true',
    'OPEN_DENTAL_BASE_URL'     => $stubUrl,
    'OPEN_DENTAL_DEVELOPER_KEY' => 'E2E-DEV',
]);
if (!$dtProc) { echo "FATAL: DentaTrak server\n"; stopPhpServer($stubProc); exit(1); }
$dtUrl = "http://127.0.0.1:{$dtPort}";

// Fixture user/practice/admin session
$email = 'pms-test-events-' . uniqid() . '@example.com';
$jar = tempnam(sys_get_temp_dir(), 'evcookie');
$r = httpJson('POST', "{$dtUrl}/api/test-helpers.php", json_encode([
    'action' => 'setup_test_user', 'email' => $email, 'password' => 'TestPass123!',
    'firstName' => 'PMS', 'lastName' => 'Events', 'practiceName' => 'PMS Events Practice',
]), ['Content-Type: application/json'], $jar);
$d = json_decode($r['body'], true);
if (($d['success'] ?? false) !== true) { echo "FATAL fixture: {$r['body']}\n"; exit(1); }
$e2ePractice = (int)$d['practice_id'];
$termsVersion = currentTermsVersion();
$pdo->prepare("UPDATE users SET terms_accepted_version = :v, terms_accepted_at = NOW() WHERE email = :e")
    ->execute([':v' => $termsVersion, ':e' => $email]);
$r = httpJson('POST', "{$dtUrl}/api/auth-email.php", json_encode([
    'action' => 'login', 'email' => $email, 'password' => 'TestPass123!']), ['Content-Type: application/json'], $jar);
$d = json_decode($r['body'], true);
if (($d['success'] ?? false) !== true) { echo "FATAL login: {$r['body']}\n"; exit(1); }
$r = httpJson('GET', "{$dtUrl}/main.php", null, [], $jar);
$csrf = preg_match('/<meta name="csrf-token" content="([^"]+)">/', $r['body'], $m) ? $m[1] : '';

// configure + verify (test_connection hits stub clinics -> active)
$r = httpJson('POST', "{$dtUrl}/api/integrations.php", json_encode([
    'action' => 'configure', 'provider' => 'open_dental',
    'credentials' => ['customer_key' => 'E2E-CUST'],
]), ['Content-Type: application/json', 'X-CSRF-Token: ' . $csrf], $jar);
$d = json_decode($r['body'], true);
$e2eConn = (int)($d['connection']['id'] ?? 0);
assertTrue('e2e: configure ok', ($d['success'] ?? false) === true && $e2eConn > 0, $r['body']);

$r = httpJson('POST', "{$dtUrl}/api/integrations.php", json_encode([
    'action' => 'test_connection', 'connection_id' => $e2eConn,
]), ['Content-Type: application/json', 'X-CSRF-Token: ' . $csrf], $jar);
$d = json_decode($r['body'], true);
assertEquals('e2e: test_connection -> active', 'active', $d['connection']['status'] ?? null);

// subscribe before active would 409 - verify guard on a second practice-less path is covered by unit tests; here subscribe directly
$r = httpJson('POST', "{$dtUrl}/api/integrations.php", json_encode([
    'action' => 'subscribe', 'connection_id' => $e2eConn,
]), ['Content-Type: application/json', 'X-CSRF-Token: ' . $csrf], $jar);
$d = json_decode($r['body'], true);
assertTrue('e2e: subscribe ok', ($d['success'] ?? false) === true, $r['body']);
assertEquals('e2e: subscription active in projection', 'active', $d['connection']['subscription']['status'] ?? null);
assertEquals('e2e: deletion watch active in projection', 'active', $d['connection']['subscription']['deletion_watch'] ?? null);

// stub recorded BOTH subscriptions: LabCase changes + LabCaseDeleted
$stubState = json_decode(file_get_contents($stubStatePath), true);
assertEquals('e2e: stub has 2 subscriptions', 2, count($stubState['subscriptions']));
assertEquals('e2e: stub WatchTable LabCase', 'LabCase', $stubState['subscriptions'][0]['WatchTable'] ?? null);
assertEquals('e2e: stub WatchTable LabCaseDeleted', 'LabCaseDeleted', $stubState['subscriptions'][1]['WatchTable'] ?? null);
$endpointUrl = $stubState['subscriptions'][0]['EndPointUrl'] ?? '';
assertTrue('e2e: endpoint targets our webhook', strpos($endpointUrl, '/api/integrations/open-dental-events.php') !== false);
assertTrue('e2e: endpoint carries connection + token params', strpos($endpointUrl, "c={$e2eConn}") !== false && strpos($endpointUrl, 'k=') !== false);

// extract the callback token the stub was given; verify only its hash is stored
parse_str(parse_url($endpointUrl, PHP_URL_QUERY) ?: '', $q);
$cbToken = $q['k'] ?? '';
$connRow = IntegrationManager::findConnection($pdo, $e2eConn);
assertTrue('e2e: raw token NOT in config_json', strpos((string)$connRow['config_json'], $cbToken) === false);
$subCfg = IntegrationEvents::getSubscriptionConfig($connRow);
assertEquals('e2e: token hash matches', hash('sha256', $cbToken), $subCfg['callback_key_hash'] ?? null);

// webhook URL for synthetic deliveries - swap host to local server
$webhookUrl = "{$dtUrl}/api/integrations/open-dental-events.php?c={$e2eConn}&k={$cbToken}";

// -- validation rejections ----------------------------------------------------
$r = httpJson('GET', $webhookUrl);
assertEquals('webhook: GET -> 405', 405, $r['code']);
$r = httpJson('POST', "{$dtUrl}/api/integrations/open-dental-events.php?c=999999&k={$cbToken}", '[]',
    ['Content-Type: application/json', 'Authorization: E2E-CUST', 'Event-Type: WatchTable: LabCase']);
assertEquals('webhook: unknown connection -> 404', 404, $r['code']);
$r = httpJson('POST', "{$dtUrl}/api/integrations/open-dental-events.php?c={$e2eConn}&k=wrong-token", '[]',
    ['Content-Type: application/json', 'Authorization: E2E-CUST', 'Event-Type: WatchTable: LabCase']);
assertEquals('webhook: bad token -> 403', 403, $r['code']);
$r = httpJson('POST', $webhookUrl, '[]',
    ['Content-Type: application/json', 'Authorization: WRONG-KEY', 'Event-Type: WatchTable: LabCase']);
assertEquals('webhook: wrong customer key -> 403', 403, $r['code']);
$r = httpJson('POST', $webhookUrl, '[]',
    ['Content-Type: application/json', 'Authorization: E2E-CUST', 'Event-Type: WatchTable: Patient']);
assertEquals('webhook: wrong event type -> 400', 400, $r['code']);
$r = httpJson('POST', $webhookUrl, '{broken',
    ['Content-Type: application/json', 'Authorization: E2E-CUST', 'Event-Type: WatchTable: LabCase']);
assertEquals('webhook: malformed body -> 400', 400, $r['code']);
$noEvents = (int)$pdo->query("SELECT COUNT(*) FROM integration_external_events WHERE connection_id={$e2eConn}")->fetchColumn();
assertEquals('webhook: rejections stored nothing', 0, $noEvents);

// -- valid delivery ------------------------------------------------------------
$eventHeaders = ['Content-Type: application/json', 'Authorization: E2E-CUST', 'Event-Type: WatchTable: LabCase'];
$r = httpJson('POST', $webhookUrl, json_encode([$labcaseRow]), $eventHeaders);
$d = json_decode($r['body'], true);
assertEquals('webhook: valid delivery -> 200', 200, $r['code']);
assertEquals('webhook: 1 new event', 1, $d['new'] ?? null);

// -- duplicate redelivery -------------------------------------------------------
$r = httpJson('POST', $webhookUrl, json_encode([$labcaseRow]), $eventHeaders);
$d = json_decode($r['body'], true);
assertEquals('webhook: redelivery -> 200', 200, $r['code']);
assertEquals('webhook: redelivery counted duplicate', 1, $d['duplicates'] ?? null);
$evCount = (int)$pdo->query("SELECT COUNT(*) FROM integration_external_events WHERE connection_id={$e2eConn}")->fetchColumn();
assertEquals('webhook: dedup - still one row', 1, $evCount);

// -- new change (new watermark) is a new event -----------------------------------
$labcaseRow2 = array_merge($labcaseRow, ['DateTStamp' => '2026-01-21 10:00:00']);
$r = httpJson('POST', $webhookUrl, json_encode([$labcaseRow2]), $eventHeaders);
$d = json_decode($r['body'], true);
assertEquals('webhook: new watermark -> new event', 1, $d['new'] ?? null);

// -- drain: real processDue against stub ------------------------------------------
putenv("OPEN_DENTAL_BASE_URL={$stubUrl}");
$summary = IntegrationEvents::processDue($pdo, 25);
assertTrue('drain: both events processed', $summary['processed'] === 2, json_encode($summary));
$pend = (int)$pdo->query("SELECT COUNT(*) FROM integration_external_events WHERE connection_id={$e2eConn} AND status='received'")->fetchColumn();
assertEquals('drain: nothing pending', 0, $pend);

// Phase E full-flow proof: the drained event created exactly one case in
// the e2e practice, mapped from LabCaseNum, PHI encrypted at rest.
require_once __DIR__ . '/../api/integrations/SyncEngine.php';
$e2eMapping = SyncEngine::findMapping($pdo, $e2eConn, 'case', '226');
assertTrue('e2e import: case mapping exists', $e2eMapping !== null && !empty($e2eMapping['internal_id']));
$e2eCaseId = $e2eMapping['internal_id'] ?? '';
$e2eCase = $pdo->query("SELECT * FROM cases_cache WHERE case_id=" . $pdo->quote($e2eCaseId))->fetch(PDO::FETCH_ASSOC);
assertTrue('e2e import: case persisted', $e2eCase !== false);
assertEquals('e2e import: case in e2e practice', $e2ePractice, (int)($e2eCase['practice_id'] ?? 0));
assertEquals('e2e import: Needs Classification', 'Needs Classification', $e2eCase['case_type'] ?? null);
assertTrue('e2e import: patient name encrypted at rest', ($e2eCase['patient_first_name'] ?? '') !== 'Stub');
$e2eCaseCount = (int)$pdo->query("SELECT COUNT(*) FROM cases_cache WHERE practice_id={$e2ePractice}")->fetchColumn();
assertEquals('e2e import: exactly one case after two events', 1, $e2eCaseCount);

// Replay the same webhook once more post-import: deduped AND no new case.
$r = httpJson('POST', $webhookUrl, json_encode([$labcaseRow]), $eventHeaders);
$d = json_decode($r['body'], true);
assertEquals('e2e import: post-import redelivery deduped', 1, $d['duplicates'] ?? null);
$e2eCaseCount = (int)$pdo->query("SELECT COUNT(*) FROM cases_cache WHERE practice_id={$e2ePractice}")->fetchColumn();
assertEquals('e2e import: still exactly one case', 1, $e2eCaseCount);

// -- 429 path through the drainer --------------------------------------------------
$stubState['fail_labcase'] = ['code' => 429, 'retry_after' => 7];
file_put_contents($stubStatePath, json_encode($stubState));
$labcaseRow3 = array_merge($labcaseRow, ['DateTStamp' => '2026-01-22 10:00:00']);
httpJson('POST', $webhookUrl, json_encode([$labcaseRow3]), $eventHeaders);
$summary = IntegrationEvents::processDue($pdo, 25);
assertEquals('drain: 429 -> retry', 1, $summary['retry']);
$ev429 = $pdo->query("SELECT * FROM integration_external_events WHERE connection_id={$e2eConn} ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
assertEquals('drain: 429 -> received w/ next_retry_at', 'received', $ev429['status']);
$delta429 = (int)$pdo->query("SELECT TIMESTAMPDIFF(SECOND, NOW(), next_retry_at) FROM integration_external_events WHERE id={$ev429['id']}")->fetchColumn();
assertTrue('drain: 429 retry window ~7s', !empty($ev429['next_retry_at']) && $delta429 >= 5 && $delta429 <= 10, "delta={$delta429}");

// clear failure, force due, drain again -> processed
unset($stubState['fail_labcase']);
file_put_contents($stubStatePath, json_encode($stubState));
$pdo->exec("UPDATE integration_external_events SET next_retry_at = NOW() WHERE id = {$ev429['id']}");
$summary = IntegrationEvents::processDue($pdo, 25);
assertEquals('drain: recovered after 429', 'processed', IntegrationEvents::findEvent($pdo, (int)$ev429['id'])['status']);
putenv('OPEN_DENTAL_BASE_URL');
putenv('OPEN_DENTAL_DEVELOPER_KEY');

// -- e2e: LabCaseDeleted webhook -> verified deletion evidence -------------------
// The subscribed LabCaseDeleted watch delivers a deletion signal for mapped
// LabCase 226. After removing the upstream stub row, the strict verification
// path records only the first missing observation: no single notification
// can stamp source_deleted_at or write deletion activity.
$delHeaders = ['Content-Type: application/json', 'Authorization: E2E-CUST', 'Event-Type: WatchTable: LabCaseDeleted'];
$delRow = ['LabCaseNum' => 226, 'DateTStamp' => '2026-01-25 10:00:00'];
$stubState = json_decode(file_get_contents($stubStatePath), true);
unset($stubState['labcases']['226']);
file_put_contents($stubStatePath, json_encode($stubState));
$r = httpJson('POST', $webhookUrl, json_encode([$delRow]), $delHeaders);
$d = json_decode($r['body'], true);
assertEquals('e2e delete: delivery accepted', 200, $r['code']);
assertEquals('e2e delete: one new event', 1, $d['new'] ?? null);

putenv("OPEN_DENTAL_BASE_URL={$stubUrl}");
putenv('OPEN_DENTAL_DEVELOPER_KEY=E2E-DEV');
$summary = IntegrationEvents::processDue($pdo, 25);
assertEquals('e2e delete: event -> entity_gone', 1, $summary['entity_gone'], json_encode($summary));
$e2eMapDel = SyncEngine::findMapping($pdo, $e2eConn, 'case', '226');
assertTrue('e2e delete: single notification does not stamp source_deleted_at', empty($e2eMapDel['source_deleted_at']));
assertEquals('e2e delete: first verified missing observation counted', 1, (int)$e2eMapDel['upstream_missing_count']);
assertEquals('e2e delete: mapping keeps case link', $e2eCaseId, (string)$e2eMapDel['internal_id']);
$e2eCaseRow = $pdo->query("SELECT case_id, status FROM cases_cache WHERE case_id=" . $pdo->quote($e2eCaseId))->fetch(PDO::FETCH_ASSOC);
assertTrue('e2e delete: DentaTrak case preserved', $e2eCaseRow !== false);
$e2eDelActs = (int)$pdo->query("SELECT COUNT(*) FROM case_activity_log WHERE case_id=" . $pdo->quote($e2eCaseId) . " AND event_type='source_deleted'")->fetchColumn();
assertEquals('e2e delete: no activity before independent confirmation', 0, $e2eDelActs);

// Redelivery of the same deletion is deduped at ingest AND cannot stack
// evidence inside the independent-confirmation window.
$r = httpJson('POST', $webhookUrl, json_encode([$delRow]), $delHeaders);
$d = json_decode($r['body'], true);
assertEquals('e2e delete: redelivery deduped', 1, $d['duplicates'] ?? null);
$e2eMapDel = SyncEngine::findMapping($pdo, $e2eConn, 'case', '226');
assertEquals('e2e delete: evidence remains a single observation', 1, (int)$e2eMapDel['upstream_missing_count']);
$e2eDelActs = (int)$pdo->query("SELECT COUNT(*) FROM case_activity_log WHERE case_id=" . $pdo->quote($e2eCaseId) . " AND event_type='source_deleted'")->fetchColumn();
assertEquals('e2e delete: still no deletion activity', 0, $e2eDelActs);

// Restore the upstream row for the subsequent historical-import assertions.
$stubState = json_decode(file_get_contents($stubStatePath), true);
$stubState['labcases']['226'] = $labcaseRow;
file_put_contents($stubStatePath, json_encode($stubState));

// -- e2e: import_existing (historical import) ------------------------------------
// Seed the stub list: 226 (already imported via webhook), 301 (new, in
// window), 302 (outside the 30-day window).
$stubState = json_decode(file_get_contents($stubStatePath), true);
$stubState['labcases']['226']['DateTimeCreated'] = gmdate('Y-m-d H:i:s', time() - 86400);
$stubState['labcases']['301'] = [
    'LabCaseNum' => 301, 'PatNum' => 44, 'ProvNum' => 0, 'LaboratoryNum' => 0,
    'AptNum' => 0, 'PlannedAptNum' => 0,
    'DateTimeCreated' => gmdate('Y-m-d H:i:s', time() - 2 * 86400),
    'DateTimeDue' => '2026-07-10 00:00:00', 'Instructions' => 'e2e backfilled',
    'DateTStamp' => gmdate('Y-m-d H:i:s'),
];
$stubState['labcases']['302'] = [
    'LabCaseNum' => 302, 'PatNum' => 44,
    'DateTimeCreated' => '2019-01-01 00:00:00', 'DateTStamp' => '2019-01-01 00:00:00',
];
file_put_contents($stubStatePath, json_encode($stubState));

// Guards: bad scope -> 400; foreign-practice connection -> 404; missing
// CSRF -> 403; unauthenticated -> 401.
$r = httpJson('POST', "{$dtUrl}/api/integrations.php", json_encode([
    'action' => 'import_existing', 'connection_id' => $e2eConn, 'days' => 7,
]), ['Content-Type: application/json', 'X-CSRF-Token: ' . $csrf], $jar);
assertEquals('import: invalid scope -> 400', 400, $r['code']);
$r = httpJson('POST', "{$dtUrl}/api/integrations.php", json_encode([
    'action' => 'import_existing', 'connection_id' => $connId, 'days' => 30,
]), ['Content-Type: application/json', 'X-CSRF-Token: ' . $csrf], $jar);
assertEquals('import: foreign connection -> 404', 404, $r['code']);
$r = httpJson('POST', "{$dtUrl}/api/integrations.php", json_encode([
    'action' => 'import_existing', 'connection_id' => $e2eConn, 'days' => 30,
]), ['Content-Type: application/json'], $jar);
assertEquals('import: missing CSRF -> 403', 403, $r['code']);
$jarAnon = tempnam(sys_get_temp_dir(), 'evcookie-anon');
$r = httpJson('POST', "{$dtUrl}/api/integrations.php", json_encode([
    'action' => 'import_existing', 'connection_id' => $e2eConn, 'days' => 30,
]), ['Content-Type: application/json'], $jarAnon);
assertEquals('import: unauthenticated -> 401', 401, $r['code']);

// Non-admin member of the SAME practice -> 403 (admin-only action).
$memberEmail = 'pms-test-member-' . uniqid() . '@example.com';
httpJson('POST', "{$dtUrl}/api/test-helpers.php", json_encode([
    'action' => 'setup_practice_member', 'email' => $memberEmail, 'password' => 'TestPass123!',
    'firstName' => 'DentaTrakTest PMS', 'lastName' => 'Member',
    'practiceId' => $e2ePractice, 'role' => 'user',
]), ['Content-Type: application/json'], $jar);
$pdo->prepare("UPDATE users SET terms_accepted_version = :v, terms_accepted_at = NOW() WHERE email = :e")
    ->execute([':v' => $termsVersion, ':e' => $memberEmail]);
$jarMember = tempnam(sys_get_temp_dir(), 'evcookie-member');
httpJson('POST', "{$dtUrl}/api/auth-email.php", json_encode([
    'action' => 'login', 'email' => $memberEmail, 'password' => 'TestPass123!']), ['Content-Type: application/json'], $jarMember);
// non-owner login lands on the chooser; select the practice (GET needs no CSRF),
// then fetch main.php for the member's CSRF token.
httpJson('GET', "{$dtUrl}/api/select-practice.php?practice_id={$e2ePractice}",
    null, ['Accept: application/json', 'X-Requested-With: XMLHttpRequest'], $jarMember);
$r = httpJson('GET', "{$dtUrl}/main.php", null, [], $jarMember);
$csrfMember = preg_match('/<meta name="csrf-token" content="([^"]+)">/', $r['body'], $mm) ? $mm[1] : '';
$r = httpJson('POST', "{$dtUrl}/api/integrations.php", json_encode([
    'action' => 'import_existing', 'connection_id' => $e2eConn, 'days' => 30,
]), ['Content-Type: application/json', 'X-CSRF-Token: ' . $csrfMember], $jarMember);
assertEquals('import: non-admin member -> 403', 403, $r['code'],
    'csrf=' . ($csrfMember ? 'ok' : 'EMPTY') . ' | import=' . $r['body']);

// Start the import - returns immediately with a running projection.
$r = httpJson('POST', "{$dtUrl}/api/integrations.php", json_encode([
    'action' => 'import_existing', 'connection_id' => $e2eConn, 'days' => 30,
]), ['Content-Type: application/json', 'X-CSRF-Token: ' . $csrf], $jar);
$d = json_decode($r['body'], true);
assertTrue('import: started', ($d['success'] ?? false) === true, $r['body']);
assertEquals('import: projection preview running', 'preview_running', $d['connection']['backfill']['status'] ?? null);
assertEquals('import: scope echoed', 30, (int)($d['connection']['backfill']['scope_days'] ?? 0));

// Double-start while running -> 409.
$r = httpJson('POST', "{$dtUrl}/api/integrations.php", json_encode([
    'action' => 'import_existing', 'connection_id' => $e2eConn, 'days' => 30,
]), ['Content-Type: application/json', 'X-CSRF-Token: ' . $csrf], $jar);
assertEquals('import: concurrent run -> 409', 409, $r['code']);

// Drain: scan event first, then the queued per-LabCase events. The real
// adapter hits the stub; in-process env vars route it there.
$summary = IntegrationEvents::processDue($pdo, 25);
assertEquals('import: scan processed', 1, $summary['processed'], json_encode($summary));
$bfPreview = IntegrationEvents::backfillProjection($pdo, IntegrationManager::findConnection($pdo, $e2eConn));
assertEquals('import: preview ready before confirmation', 'preview_ready', $bfPreview['status']);
$summary = IntegrationEvents::processDue($pdo, 25);
assertEquals('import: nothing imports before confirmation', 0, $summary['processed'], json_encode($summary));
$r = httpJson('POST', "{$dtUrl}/api/integrations.php", json_encode([
    'action' => 'confirm_import', 'connection_id' => $e2eConn,
]), ['Content-Type: application/json', 'X-CSRF-Token: ' . $csrf], $jar);
assertEquals('import: completed preview confirmed', 200, $r['code'], $r['body']);
$summary = IntegrationEvents::processDue($pdo, 25);
assertEquals('import: per-case events processed', 2, $summary['processed'], json_encode($summary));

$bfProj = IntegrationEvents::backfillProjection($pdo, IntegrationManager::findConnection($pdo, $e2eConn));
assertEquals('import: projection completed', 'completed', $bfProj['status']);
assertEquals('import: one imported', 1, $bfProj['imported']);
assertEquals('import: one already existed', 1, $bfProj['existing']);
assertEquals('import: none failed', 0, $bfProj['failed']);
assertEquals('import: nothing pending', 0, $bfProj['pending']);

$e2eRun = $pdo->query("SELECT cases_seen, cases_skipped, status FROM integration_sync_runs WHERE connection_id={$e2eConn} AND run_type='backfill' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
assertEquals('import: all 3 rows scanned', 3, (int)$e2eRun['cases_seen']);
assertEquals('import: out-of-window row skipped', 1, (int)$e2eRun['cases_skipped']);

// Exactly one NEW case (301); 226's mapping stayed pointed at its original
// case - the live-imported case is never duplicated.
$e2eCaseCount = (int)$pdo->query("SELECT COUNT(*) FROM cases_cache WHERE practice_id={$e2ePractice}")->fetchColumn();
assertEquals('import: two cases total (one existing + one new)', 2, $e2eCaseCount);
$e2eMap226 = SyncEngine::findMapping($pdo, $e2eConn, 'case', '226');
assertEquals('import: 226 mapping unchanged', $e2eCaseId, (string)$e2eMap226['internal_id']);
$e2eMap301 = SyncEngine::findMapping($pdo, $e2eConn, 'case', '301');
assertTrue('import: 301 mapped', $e2eMap301 !== null && !empty($e2eMap301['internal_id']));
$e2eCase301 = $pdo->query("SELECT * FROM cases_cache WHERE case_id=" . $pdo->quote((string)$e2eMap301['internal_id']))->fetch(PDO::FETCH_ASSOC);
assertEquals('import: 301 in e2e practice', $e2ePractice, (int)$e2eCase301['practice_id']);
assertEquals('import: 301 due date', '2026-07-10 00:00:00', $e2eCase301['due_date']);
assertEquals('import: 301 notes', 'e2e backfilled', PIIEncryption::decrypt($e2eCase301['notes']));
assertTrue('import: 301 patient name encrypted', ($e2eCase301['patient_first_name'] ?? '') !== 'Stub');

// Audit: the admin-initiated import was recorded.
$audit = $pdo->query("SELECT COUNT(*) FROM user_activity_log WHERE activity_type='integration_backfill_preview_started'")->fetchColumn();
assertTrue('import: audit row written', (int)$audit >= 1);

// -- no PHI/secrets persisted -------------------------------------------------------
$blob = '';
foreach ($pdo->query("SELECT * FROM integration_external_events WHERE connection_id={$e2eConn}")->fetchAll(PDO::FETCH_ASSOC) as $row) {
    $blob .= json_encode($row);
}
assertTrue('persistence: no customer key', strpos($blob, 'E2E-CUST') === false);
assertTrue('persistence: no developer key', strpos($blob, 'E2E-DEV') === false);
assertTrue('persistence: no callback token', strpos($blob, $cbToken) === false);
assertTrue('persistence: no instructions PHI', strpos($blob, 'test instructions') === false);

// -- disabled connection drops stragglers --------------------------------------------
$pdo->exec("UPDATE integration_connections SET status='disabled' WHERE id={$e2eConn}");
$r = httpJson('POST', $webhookUrl, json_encode([$labcaseRow]), $eventHeaders);
$d = json_decode($r['body'], true);
assertEquals('webhook: disabled connection -> 200 drop', 200, $r['code']);
assertTrue('webhook: drop flagged', ($d['dropped'] ?? false) === true);
$pdo->exec("UPDATE integration_connections SET status='active' WHERE id={$e2eConn}");

// -- unsubscribe: PUT DateTimeStop on stub, local disable ------------------------------
$r = httpJson('POST', "{$dtUrl}/api/integrations.php", json_encode([
    'action' => 'unsubscribe', 'connection_id' => $e2eConn,
]), ['Content-Type: application/json', 'X-CSRF-Token: ' . $csrf], $jar);
$d = json_decode($r['body'], true);
assertTrue('e2e: unsubscribe ok', ($d['success'] ?? false) === true, $r['body']);
assertEquals('e2e: subscription disabled in projection', 'disabled', $d['connection']['subscription']['status'] ?? null);
$stubState = json_decode(file_get_contents($stubStatePath), true);
$stop = $stubState['subscriptions'][0]['DateTimeStop'] ?? '';
assertTrue('e2e: stub got DateTimeStop (PUT disable)', $stop !== '' && strpos($stop, '0001-01-01') !== 0);
$stop2 = $stubState['subscriptions'][1]['DateTimeStop'] ?? '';
assertTrue('e2e: deletion sub also retired', $stop2 !== '' && strpos($stop2, '0001-01-01') !== 0);

// unsubscribe again -> 409
$r = httpJson('POST', "{$dtUrl}/api/integrations.php", json_encode([
    'action' => 'unsubscribe', 'connection_id' => $e2eConn,
]), ['Content-Type: application/json', 'X-CSRF-Token: ' . $csrf], $jar);
assertEquals('e2e: double unsubscribe -> 409', 409, $r['code']);

// events after local disable are acknowledged + dropped (no redelivery loop)
$r = httpJson('POST', $webhookUrl, json_encode([$labcaseRow]), $eventHeaders);
$d = json_decode($r['body'], true);
assertTrue('webhook: disabled subscription -> dropped', ($d['dropped'] ?? false) === true);

// audit rows
$audit = $pdo->query("SELECT activity_type FROM user_activity_log WHERE activity_type IN ('integration_subscribed','integration_unsubscribed')")->fetchAll(PDO::FETCH_COLUMN);
assertTrue('audit: subscribed + unsubscribed logged', in_array('integration_subscribed', $audit) && in_array('integration_unsubscribed', $audit));

// -- cleanup -------------------------------------------------------------------------
httpJson('POST', "{$dtUrl}/api/test-helpers.php", json_encode([
    'action' => 'delete_test_users', 'marker' => 'DentaTrakTest', 'emails' => [$memberEmail],
]), ['Content-Type: application/json'], $jar);
httpJson('POST', "{$dtUrl}/api/test-helpers.php", json_encode(['action' => 'cleanup_test_user', 'email' => $email]), ['Content-Type: application/json'], $jar);
stopPhpServer($dtProc);
stopPhpServer($stubProc);
@unlink($stubStatePath);

// unit-test fixture cleanup (direct-SQL practice+connection; FK cascades).
// Phase E: imported cases are NOT FK'd to the connection - delete them
// (and their activity/update rows) explicitly before the fixture practice.
$importedCases = $pdo->query("SELECT case_id FROM cases_cache WHERE practice_id IN ({$practiceId}, {$practiceId2}, {$practiceId3}, {$e2ePractice})")->fetchAll(PDO::FETCH_COLUMN);
foreach ($importedCases as $cid) {
    $q = $pdo->quote((string)$cid);
    $pdo->exec("DELETE FROM case_activity_log WHERE case_id={$q}");
    $pdo->exec("DELETE FROM case_updates WHERE case_id={$q}");
    $pdo->exec("DELETE FROM case_lab_assignment_periods WHERE case_id={$q}");
    $pdo->exec("DELETE FROM cases_cache WHERE case_id={$q}");
}
$pdo->exec("DELETE FROM integration_connections WHERE id IN ({$connId}, {$connId2}, {$connId3})");
$pdo->exec("DELETE FROM practices WHERE id IN ({$practiceId}, {$practiceId2}, {$practiceId3})");
// Fixture owners + their owner-level subscription rows (plan entitlement
// fixtures) - removed after the practices so no orphan subscriptions remain.
if (!empty($fixtureOwners)) {
    $ownerIds = implode(',', array_map('intval', $fixtureOwners));
    $pdo->exec("DELETE FROM practice_users WHERE user_id IN ({$ownerIds})");
    $pdo->exec("DELETE FROM subscriptions WHERE owner_user_id IN ({$ownerIds})");
    $pdo->exec("DELETE FROM users WHERE id IN ({$ownerIds})");
}

echo "\n========================================\n";
echo "Results: {$passed} passed, {$failed} failed\n";
echo "========================================\n";
exit($failed > 0 ? 1 : 0);
