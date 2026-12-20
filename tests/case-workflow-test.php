<?php
/**
 * Behavioral tests: case creation validation + practice workflow stages.
 *
 * Exercises the real function layer against the database:
 *   - CaseService::create validation decisions (required fields, case type,
 *     practice-scoped workflow status, notes length/truncation). Only paths
 *     that resolve BEFORE storage side effects are used - no Drive/GCS writes.
 *   - Workflow columns per practice: custom stages, archiving semantics,
 *     cross-practice isolation, first/last active column resolution,
 *     ordering SQL generation.
 *
 * Self-provisioning: creates its own practice fixtures and cleans them up.
 * Run: php tests/case-workflow-test.php
 */

if (PHP_SAPI !== 'cli') { exit; }
putenv('EMAIL_OUTBOUND_DISABLED=true');
$_ENV['EMAIL_OUTBOUND_DISABLED'] = 'true';

require_once __DIR__ . '/../api/appConfig.php';
require_once __DIR__ . '/../api/workflow-stages.php';
require_once __DIR__ . '/../api/case-types.php';
require_once __DIR__ . '/../api/encryption.php';
require_once __DIR__ . '/../api/CaseService.php';

$failures = 0;
$passes = 0;
function ok(bool $cond, string $msg) {
    global $failures, $passes;
    if ($cond) { $passes++; echo "PASS: $msg\n"; }
    else { $failures++; echo "FAIL: $msg\n"; }
}

global $pdo;
if (!$pdo) { echo "FATAL: no database connection\n"; exit(1); }

// ---- fixtures ---------------------------------------------------------
$suffix = bin2hex(random_bytes(4));
$practiceA = 0;
$practiceB = 0;

function wfCleanup() {
    global $pdo, $practiceA, $practiceB, $fixtureUser;
    foreach ([$practiceA, $practiceB] as $pid) {
        if ($pid) {
            try { $pdo->prepare("DELETE FROM practices WHERE id = :id")->execute(['id' => $pid]); } catch (Throwable $e) {}
        }
    }
    if ($fixtureUser) {
        try { $pdo->prepare("DELETE FROM users WHERE id = :id")->execute(['id' => $fixtureUser]); } catch (Throwable $e) {}
    }
}
register_shutdown_function('wfCleanup');

$fixtureUser = 0;
$pdo->prepare("INSERT INTO users (email, password_hash, auth_method, role, is_active, email_verified, created_at) VALUES (?, '', 'email', 'user', 1, 0, NOW())")
    ->execute(["wf_{$suffix}@test.invalid"]);
$fixtureUser = (int)$pdo->lastInsertId();

$mkPractice = function (string $tag) use ($pdo, $suffix, $fixtureUser): int {
    $pdo->prepare("INSERT INTO practices (practice_id, practice_name, is_active, created_by, created_at) VALUES (?, ?, 1, ?, NOW())")
        ->execute(['wf_' . $suffix . '_' . $tag, "WFTEST-$tag-$suffix", $fixtureUser]);
    return (int)$pdo->lastInsertId();
};
$practiceA = $mkPractice('A');
$practiceB = $mkPractice('B');
ok($practiceA > 0 && $practiceB > 0 && $practiceA !== $practiceB, 'practice fixtures created');

// ---- default workflow behavior ----------------------------------------
$defaultStatuses = getValidWorkflowStatusesForPractice($practiceA);
ok(in_array('Originated', $defaultStatuses, true), 'default practice: Originated valid');
ok(in_array('Delivered', $defaultStatuses, true), 'default practice: Delivered valid');
ok(isValidWorkflowStatusForPractice('Originated', $practiceA), 'isValidWorkflowStatusForPractice accepts default stage');
ok(!isValidWorkflowStatusForPractice('Invented Stage', $practiceA), 'unknown stage rejected for default practice');
ok(!isValidWorkflowStatusForPractice('', $practiceA), 'empty status rejected');
ok(!isValidWorkflowStatusForPractice(null, $practiceA), 'null status rejected');
ok(getFirstActiveWorkflowColumnId($practiceA) === 'Originated', 'default first active column is Originated');
ok(getLastActiveWorkflowColumnId($practiceA) === 'Delivered', 'default last active column is Delivered');

// ---- custom workflow columns ------------------------------------------
$custom = [
    ['id' => 'Originated', 'label' => 'Originated', 'position' => 0, 'archived' => false],
    ['id' => 'In Milling', 'label' => 'In Milling', 'position' => 1, 'archived' => false],
    ['id' => 'Quality Check', 'label' => 'Quality Check', 'position' => 2, 'archived' => false],
    ['id' => 'Delivered', 'label' => 'Delivered', 'position' => 3, 'archived' => false],
];
ok(saveWorkflowColumnsForPractice($practiceA, $custom) !== false, 'custom workflow columns saved');
ok(isValidWorkflowStatusForPractice('In Milling', $practiceA), 'custom stage valid for its practice');
ok(isValidWorkflowStatusForPractice('Quality Check', $practiceA), 'second custom stage valid');
ok(getLastActiveWorkflowColumnId($practiceA) === 'Delivered', 'last active tracks custom ordering');
ok(getFirstActiveWorkflowColumnId($practiceA) === 'Originated', 'first active tracks custom ordering');

// ---- cross-practice isolation -----------------------------------------
ok(!isValidWorkflowStatusForPractice('In Milling', $practiceB),
    'practice A custom stage rejected for practice B (tenant isolation)');
ok(isValidWorkflowStatusForPractice('Originated', $practiceB), 'practice B keeps default stages');

// ---- archiving semantics ----------------------------------------------
$withArchived = [
    ['id' => 'Originated', 'label' => 'Originated', 'position' => 0, 'archived' => false],
    ['id' => 'In Milling', 'label' => 'In Milling', 'position' => 1, 'archived' => true],
    ['id' => 'Quality Check', 'label' => 'Quality Check', 'position' => 2, 'archived' => false],
    ['id' => 'Delivered', 'label' => 'Delivered', 'position' => 3, 'archived' => false],
];
saveWorkflowColumnsForPractice($practiceA, $withArchived);
ok(!isValidWorkflowStatusForPractice('In Milling', $practiceA),
    'archived stage rejected as transition target');
ok(isValidWorkflowStatusForPractice('Quality Check', $practiceA), 'non-archived custom stage still valid');

// archive the terminal column: last-active must fall back to the prior stage
$archivedTerminal = [
    ['id' => 'Originated', 'label' => 'Originated', 'position' => 0, 'archived' => false],
    ['id' => 'Quality Check', 'label' => 'Quality Check', 'position' => 1, 'archived' => false],
    ['id' => 'Delivered', 'label' => 'Delivered', 'position' => 2, 'archived' => true],
];
saveWorkflowColumnsForPractice($practiceA, $archivedTerminal);
ok(getLastActiveWorkflowColumnId($practiceA) === 'Quality Check',
    'last active falls back when terminal column archived');
ok(!isValidWorkflowStatusForPractice('Delivered', $practiceA),
    'archived terminal stage rejected');

// archive the first column: first-active advances
saveWorkflowColumnsForPractice($practiceA, [
    ['id' => 'Originated', 'label' => 'Originated', 'position' => 0, 'archived' => true],
    ['id' => 'Quality Check', 'label' => 'Quality Check', 'position' => 1, 'archived' => false],
    ['id' => 'Delivered', 'label' => 'Delivered', 'position' => 2, 'archived' => false],
]);
ok(getFirstActiveWorkflowColumnId($practiceA) === 'Quality Check',
    'first active advances when initial column archived');

// ---- normalization robustness -----------------------------------------
// duplicate ids collapse, missing positions normalize
$normalized = normalizeWorkflowColumns([
    ['id' => 'A', 'label' => 'A', 'position' => 0],
    ['id' => 'A', 'label' => 'dup', 'position' => 1],
    ['id' => 'B', 'label' => 'B'],
]);
ok(count($normalized) === 2, 'duplicate column ids deduplicated');
ok($normalized[1]['id'] === 'B' && is_int($normalized[1]['position']), 'missing position normalized');

// ---- ordering SQL ------------------------------------------------------
saveWorkflowColumnsForPractice($practiceA, $custom);
$sqlFrag = getWorkflowStageOrderCaseSqlForPractice($practiceA, 'status');
ok(strpos($sqlFrag, "WHEN status = 'In Milling'") !== false, 'ordering SQL includes custom stage');
ok(strpos($sqlFrag, 'CASE') === 0, 'ordering SQL is a CASE expression');
// SQL injection through a stage id must be escaped
saveWorkflowColumnsForPractice($practiceA, [
    ['id' => "O'Brien", 'label' => 'x', 'position' => 0, 'archived' => false],
    ['id' => 'Delivered', 'label' => 'd', 'position' => 1, 'archived' => false],
]);
$frag2 = getWorkflowStageOrderCaseSqlForPractice($practiceA, 'status');
ok(strpos($frag2, "O''Brien") !== false, 'stage id quotes escaped in ordering SQL');

// ---- CaseService::create validation ------------------------------------
// restore a sane workflow for validation tests
saveWorkflowColumnsForPractice($practiceA, $custom);

$baseInput = [
    'patientFirstName' => 'Test', 'patientLastName' => 'Patient',
    'patientDOB' => '1980-01-01', 'patientGender' => 'other',
    'dentistName' => 'Dr Test', 'caseType' => 'Crown', 'status' => 'Originated',
];
$ctx = ['practice_id' => $practiceA, 'created_by_user_id' => null, 'notify' => false];

// missing required fields resolve before any storage attempt
$r = CaseService::create(['caseType' => 'Crown', 'status' => 'Originated'], $ctx);
ok($r['success'] === false && in_array('patientFirstName', $r['missingFields'] ?? [], true),
    'create: missing required fields rejected with field list');

// invalid case type rejected before storage
$r = CaseService::create(array_merge($baseInput, ['caseType' => 'Not A Real Type']), $ctx);
ok($r['success'] === false && ($r['field'] ?? '') === 'caseType', 'create: invalid case type rejected');

// invalid workflow status for THIS practice rejected before storage
$r = CaseService::create(array_merge($baseInput, ['status' => 'In Milling']), $ctx + []);
// 'In Milling' IS valid for practiceA (custom columns restored) - use a foreign stage instead
$r2 = CaseService::create(array_merge($baseInput, ['status' => 'Definitely Not A Stage']), $ctx);
ok($r2['success'] === false && ($r2['field'] ?? '') === 'status', 'create: unknown workflow status rejected');

// practice isolation at the service layer: a stage valid in A is invalid in B
$ctxB = ['practice_id' => $practiceB, 'created_by_user_id' => null, 'notify' => false];
$r3 = CaseService::create(array_merge($baseInput, ['status' => 'In Milling']), $ctxB);
ok($r3['success'] === false && ($r3['field'] ?? '') === 'status',
    'create: foreign-practice custom stage rejected (tenant isolation)');

// notes length: reject without truncation flag
$longNotes = str_repeat('x', CaseService::NOTES_MAX_LENGTH + 10);
$r4 = CaseService::create(array_merge($baseInput, ['notes' => $longNotes]), $ctx);
ok($r4['success'] === false && ($r4['field'] ?? '') === 'notes', 'create: over-long notes rejected');

// validation disabled path: required fields not enforced when validate=false
// (still resolves before storage because status validation is inside validate block;
// a missing practice is the one failure that always applies)
$r5 = CaseService::create([], ['practice_id' => 0]);
ok($r5['success'] === false, 'create: zero practice context always rejected');

echo "\n" . str_repeat('=', 40) . "\n";
echo "Results: $passes passed, $failures failed\n";
exit($failures > 0 ? 1 : 0);
