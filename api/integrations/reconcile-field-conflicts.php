<?php
/**
 * Field-conflict backlog reconciliation (CLI).
 *
 *   php api/integrations/reconcile-field-conflicts.php [--connection=N] [--limit=N] [--delay-ms=N]
 *   php api/integrations/reconcile-field-conflicts.php --apply ...
 *
 * PREVIEW (default) is strictly read-only: every affected case's live
 * upstream state is compared against the local values using the semantic
 * ownership rules, and the predicted outcome of each open conflict row is
 * reported. Nothing is written - no case data, no conflict rows, no events.
 *
 * APPLY re-evaluates every case carrying open conflicts through the real
 * synchronization pipeline: a reconciliation event is recorded per case and
 * processed exactly like a webhook delivery (live upstream fetch, canonical
 * normalization, ownership rules, durable resolutions). Deterministic
 * outcomes close themselves; genuinely ambiguous rows stay open as the
 * internal support review queue. Re-running is safe: already-decided
 * shapes are idempotent no-ops.
 */

if (PHP_SAPI !== 'cli') {
    exit;
}

require_once __DIR__ . '/../appConfig.php';
require_once __DIR__ . '/../encryption.php';
require_once __DIR__ . '/../field-semantics.php';
require_once __DIR__ . '/../case-activity-log.php';
require_once __DIR__ . '/IntegrationManager.php';
require_once __DIR__ . '/IntegrationEvents.php';
require_once __DIR__ . '/SyncEngine.php';
require_once __DIR__ . '/register-adapters.php';

global $pdo;

$opts = getopt('', ['apply', 'connection:', 'limit:', 'delay-ms:', 'help']);
if (isset($opts['help'])) {
    echo "Usage: php api/integrations/reconcile-field-conflicts.php [--apply] [--connection=N] [--limit=N] [--delay-ms=N]\n";
    echo "  default is a read-only preview; --apply re-evaluates through the real sync pipeline\n";
    exit(0);
}
$apply = isset($opts['apply']);
$connFilter = isset($opts['connection']) ? (int)$opts['connection'] : null;
$limit = isset($opts['limit']) ? (int)$opts['limit'] : 0;
$delayMs = isset($opts['delay-ms']) ? (int)$opts['delay-ms'] : 250;
$runId = date('Ymd-His') . '-' . substr(bin2hex(random_bytes(3)), 0, 6);

$activityFieldMap = [
    'due_date' => 'dueDate',
    'patient_appointment_date' => 'patientAppointmentDate',
    'notes' => 'notes',
    'dentist_name' => 'dentistName',
];

// ----------------------------------------------------------------------
// Enumerate open conflict rows grouped by case
// ----------------------------------------------------------------------
$sql = "
    SELECT fc.*, ic.practice_id AS conn_practice, ic.provider, ic.status AS conn_status
    FROM integration_field_conflicts fc
    JOIN integration_connections ic ON ic.id = fc.connection_id
    WHERE fc.status <> 'resolved'
" . ($connFilter ? " AND fc.connection_id = " . $connFilter : "") . "
    ORDER BY fc.connection_id, fc.case_id, fc.field_name
";
$rows = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
if ($limit > 0) {
    // limit applies to cases, not rows
    $seen = [];
    $rows = array_filter($rows, function ($r) use (&$seen, $limit) {
        $key = $r['connection_id'] . ':' . $r['case_id'];
        if (!isset($seen[$key])) {
            if (count($seen) >= $limit) return false;
            $seen[$key] = true;
        }
        return true;
    });
}

$byCase = [];
foreach ($rows as $r) {
    $key = $r['connection_id'] . ':' . $r['case_id'];
    $byCase[$key][] = $r;
}

$mode = $apply ? 'APPLY' : 'PREVIEW';
echo "=== field-conflict reconciliation ({$mode}) run {$runId} ===\n";
echo 'open rows: ' . count($rows) . ' across ' . count($byCase) . " case(s)\n\n";

if (empty($byCase)) {
    echo "nothing to reconcile\n";
    exit(0);
}

$stats = [
    'cases' => 0, 'deferred' => 0, 'upstream_gone' => 0,
    'predictions' => [], 'case_writes' => 0,
];
$supportQueue = [];
$startOpen = count($rows);

foreach ($byCase as $key => $caseRows) {
    $first = $caseRows[0];
    $connId = (int)$first['connection_id'];
    $caseId = (string)$first['case_id'];
    $externalId = (string)$first['external_id'];
    $stats['cases']++;

    $connection = IntegrationManager::findConnection($pdo, $connId);
    if (!$connection) {
        echo "[{$key}] connection missing - skipped\n";
        $stats['deferred'] += count($caseRows);
        continue;
    }

    if (!$apply) {
        // ---- PREVIEW: live upstream read + rule prediction, no writes ----
        try {
            $adapter = IntegrationManager::getAdapter($connection);
            $credentials = IntegrationManager::getConnectionCredentials($pdo, $connId);
        } catch (Throwable $e) {
            echo "[{$key}] adapter/credentials unavailable - deferred\n";
            $stats['deferred'] += count($caseRows);
            continue;
        }
        // Flap-tolerant fetch: eConnector-offline windows are routine and
        // short, so retry briefly before deferring a case.
        $labrow = null;
        $fetched = false;
        for ($attempt = 0; $attempt < 3 && !$fetched; $attempt++) {
            if ($attempt > 0) {
                sleep(15);
            }
            try {
                $labrow = $adapter->getLabCase($credentials, (int)$externalId);
                $fetched = true;
            } catch (Throwable $e) {
                // retry
            }
        }
        if (!$fetched) {
            echo "[{$key}] upstream fetch transient failure - deferred\n";
            $stats['deferred'] += count($caseRows);
            continue;
        }
        if (!is_array($labrow)) {
            $stats['upstream_gone'] += count($caseRows);
            foreach ($caseRows as $r) {
                $supportQueue[] = [$key, $r['field_name'], 'upstream record unavailable - cannot determine truth'];
            }
            echo "[{$key}] upstream record unavailable\n";
            continue;
        }

        // hydrate supporting resources the same way the pipeline does
        $support = ['labcase' => $labrow];
        foreach ([
            'patient' => ['getPatient', $labrow['PatNum'] ?? null],
            'provider' => ['getProviderByNum', $labrow['ProvNum'] ?? null],
            'laboratory' => ['getLaboratory', $labrow['LaboratoryNum'] ?? null],
            'appointment' => ['getAppointment', $labrow['AptNum'] ?? ($labrow['PlannedAptNum'] ?? null)],
        ] as $k => [$method, $id]) {
            if ($id !== null && (int)$id > 0 && method_exists($adapter, $method)) {
                try {
                    $support[$k] = $adapter->$method($credentials, (int)$id);
                } catch (Throwable $e) {
                    $support[$k] = null;
                }
            }
        }
        try {
            $canonical = $adapter->normalizeCase($support);
        } catch (Throwable $e) {
            echo "[{$key}] normalization failed - deferred\n";
            $stats['deferred'] += count($caseRows);
            continue;
        }

        // local case values
        $cstmt = $pdo->prepare("SELECT due_date, patient_appointment_date, notes, dentist_name FROM cases_cache WHERE case_id = :c LIMIT 1");
        $cstmt->execute([':c' => $caseId]);
        $case = $cstmt->fetch(PDO::FETCH_ASSOC);
        if (!$case) {
            echo "[{$key}] local case missing - support review\n";
            foreach ($caseRows as $r) {
                $supportQueue[] = [$key, $r['field_name'], 'local case missing'];
            }
            continue;
        }
        foreach (['notes', 'dentist_name'] as $enc) {
            if (!empty($case[$enc])) {
                try { $case[$enc] = PIIEncryption::decrypt($case[$enc]); } catch (Throwable $e) { $case[$enc] = null; }
            }
        }
        $norm = function ($v) { $v = is_string($v) ? trim($v) : $v; return ($v === '' || $v === null) ? null : (string)$v; };

        $upstreamFor = [
            'due_date' => $norm($canonical->dueDate),
            'patient_appointment_date' => $norm($canonical->appointmentDate),
            'notes' => $norm($canonical->instructions),
            'dentist_name' => $norm($canonical->providerName),
        ];

        $line = [];
        foreach ($caseRows as $r) {
            $field = $r['field_name'];
            $up = $upstreamFor[$field] ?? null;
            $loc = $norm($case[$field] ?? null);
            $authored = IntegrationEvents::fieldAuthorship($pdo, $caseId, $activityFieldMap[$field] ?? $field, $loc) !== null;

            if (fieldValuesSemanticallyEqual($field, $up, $loc)) {
                $pred = 'values_converged';
            } elseif ($field === 'notes') {
                $pred = 'practice_owned';
            } elseif ($up === null) {
                $pred = 'upstream_absent';
            } elseif ($field === 'patient_appointment_date') {
                $pred = $authored ? 'upstream_authoritative (write-through; local superseded with audit)' : 'upstream_applied (write-through)';
                $stats['case_writes']++;
            } elseif ($field === 'due_date') {
                if ($authored) {
                    $pred = 'local_authoritative';
                } else {
                    $pred = 'upstream_applied (write-through)';
                    $stats['case_writes']++;
                }
            } else {
                // dentist_name with present upstream divergence: same-provider
                // format variants and intentional overrides against a static
                // upstream value are preserved locally; only upstream-originated
                // change writes through (with supersession audit). The backlog
                // predates the provenance baseline, which fails closed toward
                // preserving authored content - matching the sync rule.
                if (!$authored) {
                    $pred = 'upstream_applied (write-through)';
                    $stats['case_writes']++;
                } elseif (samePersonNameVariant($loc, $up)) {
                    $pred = 'same_entity_format_variant (local formatting preserved)';
                } else {
                    $pred = 'local_authoritative (intentional override; upstream static or unproven)';
                }
            }
            $stats['predictions'][$pred] = ($stats['predictions'][$pred] ?? 0) + 1;
            $line[] = "{$field}=>{$pred}";
            if (strpos($pred, 'STAYS OPEN') === 0) {
                $supportQueue[] = [$key, $field, 'authored local divergence from present upstream value'];
            }
        }
        echo "[{$key}] " . implode(' | ', $line) . "\n";
        if ($delayMs > 0) usleep($delayMs * 1000);
    } else {
        // ---- APPLY: re-evaluate through the real pipeline ----
        $dedup = substr("reconcile-{$runId}-{$externalId}", 0, 64);
        $rec = IntegrationEvents::record($pdo, $connId, 'labcase', $externalId, $dedup, null);
        if (!$rec['inserted'] || empty($rec['id'])) {
            echo "[{$key}] event already recorded - skipped\n";
            continue;
        }
        $res = IntegrationEvents::processEvent($pdo, (int)$rec['id']);
        echo "[{$key}] {$res['outcome']}: " . substr((string)($res['message'] ?? ''), 0, 110) . "\n";
        if ($delayMs > 0) usleep($delayMs * 1000);
    }
}

// ----------------------------------------------------------------------
// Report
// ----------------------------------------------------------------------
echo "\n=== " . ($apply ? 'apply results' : 'preview predictions') . " ===\n";

if (!$apply) {
    arsort($stats['predictions']);
    foreach ($stats['predictions'] as $pred => $n) {
        echo str_pad($pred, 62) . $n . "\n";
    }
    echo "\ncases examined: {$stats['cases']}, rows deferred (transient): {$stats['deferred']}, upstream-gone rows: {$stats['upstream_gone']}\n";
    echo "case writes predicted (upstream write-through): {$stats['case_writes']}\n";
    echo "\nsupport queue (stays open):\n";
    foreach ($supportQueue as [$key, $field, $why]) {
        echo "  {$key} {$field}: {$why}\n";
    }
    echo count($supportQueue) === 0 ? "  (empty)\n" : '';
    echo "\nnothing was written. re-run with --apply to reconcile through the real sync pipeline.\n";
    exit(0);
}

// Apply-mode verification pass
$openAfter = (int)$pdo->query("SELECT COUNT(*) FROM integration_field_conflicts WHERE status <> 'resolved'" . ($connFilter ? " AND connection_id = " . $connFilter : ""))->fetchColumn();
$resolvedRows = $pdo->query("SELECT resolution, COUNT(*) n FROM integration_field_conflicts WHERE status = 'resolved' AND resolved_at >= DATE_SUB(NOW(), INTERVAL 2 HOUR) GROUP BY resolution ORDER BY n DESC")->fetchAll(PDO::FETCH_ASSOC);
echo "open rows before: {$startOpen} -> after: {$openAfter}\n";
echo "resolutions recorded this window:\n";
foreach ($resolvedRows as $rr) {
    echo '  ' . str_pad($rr['resolution'] ?? '(null)', 30) . $rr['n'] . "\n";
}
$remain = $pdo->query("SELECT connection_id, case_id, field_name, occurrence_count FROM integration_field_conflicts WHERE status <> 'resolved'" . ($connFilter ? " AND connection_id = " . $connFilter : "") . " ORDER BY connection_id, case_id LIMIT 200")->fetchAll(PDO::FETCH_ASSOC);
echo "\nrows remaining open (internal support review queue):\n";
foreach ($remain as $r) {
    echo "  conn {$r['connection_id']} case {$r['case_id']} {$r['field_name']} (seen {$r['occurrence_count']}x)\n";
}
echo count($remain) === 0 ? "  (empty)\n" : '';
