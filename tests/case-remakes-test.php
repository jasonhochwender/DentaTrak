<?php
/**
 * Case remake tracking tests.
 *
 * Covers the structured remake model:
 *   - reason/attribution catalogs (valid codes, independent fields)
 *   - server-derived remake_number sequencing
 *   - lab-period linkage rule (open period, else most recent closed, else NULL)
 *   - initiated_at / completed_at lifecycle
 *   - idempotent completion
 *   - activity-log event wiring (source assertions on the endpoint)
 *
 * Run: php tests/case-remakes-test.php
 */

if (PHP_SAPI !== 'cli') {
    exit;
}

require_once __DIR__ . '/../api/appConfig.php';
require_once __DIR__ . '/../api/cases-cache.php';
require_once __DIR__ . '/../api/lab-assignment-history.php';
require_once __DIR__ . '/../api/remakes.php';
require_once __DIR__ . '/../api/case-activity-log.php';
require_once __DIR__ . '/../api/practice-security.php';

$environment = $appConfig['current_environment'] ?? $appConfig['environment'] ?? 'production';
if ($environment === 'production') {
    fwrite(STDERR, "Refusing to run case-remakes-test.php in production.\n");
    exit(1);
}

if (!$pdo) {
    fwrite(STDERR, "No database connection available.\n");
    exit(1);
}

$pass = 0;
$fail = 0;

function assertTrue($condition, $message) {
    global $pass, $fail;
    if ($condition) {
        $pass++;
        echo "PASS: {$message}\n";
    } else {
        $fail++;
        echo "FAIL: {$message}\n";
    }
}

$run = microtime(true) . '-' . mt_rand(1000, 9999);
$userEmail = "remake-user-{$run}@example.test";
$labEmail  = "remake-lab-{$run}@example.test";

$idsToClean = [
    'users' => [],
    'practices' => [],
    'practice_users' => [],
    'cases' => [],
];

function cleanup($pdo, &$idsToClean) {
    if (!$pdo) return;
    foreach ($idsToClean['cases'] as $cid) {
        $pdo->prepare("DELETE FROM case_remake_events WHERE case_id = :case_id")
            ->execute(['case_id' => $cid]);
        $pdo->prepare("DELETE FROM case_lab_assignment_periods WHERE case_id = :case_id")
            ->execute(['case_id' => $cid]);
        $pdo->prepare("DELETE FROM case_activity_log WHERE case_id = :case_id")
            ->execute(['case_id' => $cid]);
        $pdo->prepare("DELETE FROM cases_cache WHERE case_id = :case_id")
            ->execute(['case_id' => $cid]);
    }
    foreach ($idsToClean['practice_users'] as $pid) {
        $pdo->prepare("DELETE FROM practice_users WHERE id = :id")
            ->execute(['id' => $pid]);
    }
    foreach ($idsToClean['practices'] as $pid) {
        $pdo->prepare("DELETE FROM practices WHERE id = :id")
            ->execute(['id' => $pid]);
    }
    foreach ($idsToClean['users'] as $uid) {
        $pdo->prepare("DELETE FROM users WHERE id = :id")
            ->execute(['id' => $uid]);
    }
}

try {
    // ---- Fixture ---------------------------------------------------------
    $stmt = $pdo->prepare("
        INSERT INTO users (email, password_hash, auth_method, first_name, last_name, role, is_active, email_verified, created_at)
        VALUES (:email, :pass, 'email', 'Remake', 'User', 'user', 1, 1, NOW())
    ");
    $stmt->execute(['email' => $userEmail, 'pass' => password_hash('x', PASSWORD_BCRYPT)]);
    $userId = (int)$pdo->lastInsertId();
    $idsToClean['users'][] = $userId;

    $stmt = $pdo->prepare("
        INSERT INTO users (email, password_hash, auth_method, first_name, last_name, role, is_active, email_verified, created_at)
        VALUES (:email, :pass, 'email', 'Remake', 'Lab', 'user', 1, 1, NOW())
    ");
    $stmt->execute(['email' => $labEmail, 'pass' => password_hash('x', PASSWORD_BCRYPT)]);
    $labUserId = (int)$pdo->lastInsertId();
    $idsToClean['users'][] = $labUserId;

    $stmt = $pdo->prepare("
        INSERT INTO practices (
            practice_id, practice_name, legal_name, display_name, practice_address,
            baa_accepted, baa_accepted_at, baa_version, baa_accepted_by_user_id,
            baa_signer_name, baa_signer_title, created_by,
            subscription_status, trial_ends_at
        ) VALUES (
            :uuid, 'Remake Practice', 'Remake Practice', 'Remake Practice', '123 Test St',
            1, UTC_TIMESTAMP(), 'v1.0-test', :uid1,
            :signer, 'Test Admin', :uid2,
            'trialing', DATE_ADD(UTC_TIMESTAMP(), INTERVAL 14 DAY)
        )
    ");
    $stmt->execute([
        'uuid' => 'remake-' . $run, 'uid1' => $userId, 'uid2' => $userId,
        'signer' => $userEmail,
    ]);
    $practiceId = (int)$pdo->lastInsertId();
    $idsToClean['practices'][] = $practiceId;

    $stmt = $pdo->prepare("INSERT INTO practice_users (practice_id, user_id, role, created_at) VALUES (:pid, :uid, 'admin', NOW())");
    $stmt->execute(['pid' => $practiceId, 'uid' => $userId]);
    $idsToClean['practice_users'][] = (int)$pdo->lastInsertId();

    $stmt = $pdo->prepare("INSERT INTO practice_users (practice_id, user_id, role, is_lab, created_at) VALUES (:pid, :uid, 'user', 1, NOW())");
    $stmt->execute(['pid' => $practiceId, 'uid' => $labUserId]);
    $idsToClean['practice_users'][] = (int)$pdo->lastInsertId();

    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }
    $_SESSION['current_practice_id'] = $practiceId;
    $_SESSION['db_user_id'] = $userId;
    $_SESSION['user_email'] = $userEmail;

    // ---- Catalogs ---------------------------------------------------------
    assertTrue(count(getRemakeReasons()) === 16, 'remake catalog has 16 reasons');
    assertTrue(count(getRemakeAttributions()) === 6, 'attribution catalog has 6 values');
    assertTrue(isValidRemakeReason('fit_issue') && isValidRemakeReason('other'),
        'valid reason codes accepted');
    assertTrue(!isValidRemakeReason('Fit issue') && !isValidRemakeReason('bogus') && !isValidRemakeReason(''),
        'invalid/display-string reasons rejected');
    assertTrue(isValidRemakeAttribution('unclear') && isValidRemakeAttribution('lab_related'),
        'valid attribution codes accepted');
    assertTrue(!isValidRemakeAttribution('Lab-related') && !isValidRemakeAttribution('fit_issue'),
        'reason codes are not valid attributions (independent fields)');

    // ---- Remake with an open lab period ------------------------------------
    $caseId = "remake-case-{$run}";
    saveCaseToCache([
        'id' => $caseId,
        'practice_id' => $practiceId,
        'patientFirstName' => 'Re', 'patientLastName' => 'Make',
        'patientDOB' => '1990-01-01', 'dentistName' => 'Dr. Remake',
        'caseType' => 'Crown', 'status' => 'Manufactured',
        'assignedTo' => $labEmail,
        'createdByUserId' => $userId,
    ]);
    $idsToClean['cases'][] = $caseId;

    recordLabAssignmentChange($caseId, $practiceId, '', $labEmail);
    $openPeriod = $pdo->prepare("SELECT id FROM case_lab_assignment_periods WHERE case_id = :cid AND practice_id = :pid AND ended_at IS NULL");
    $openPeriod->execute(['cid' => $caseId, 'pid' => $practiceId]);
    $openPeriodId = (int)$openPeriod->fetchColumn();
    assertTrue($openPeriodId > 0, 'fixture: open lab period exists');

    $r1 = createCaseRemake($caseId, $practiceId, 'fit_issue', 'unclear', 'Margins open on mesial', $userId);
    assertTrue($r1 !== null && $r1['remake_number'] === 1, 'first remake gets remake_number 1');
    assertTrue($r1 && (int)$r1['lab_period_id'] === $openPeriodId,
        'remake links to the currently open lab period');
    assertTrue($r1 && $r1['initiated_at'] !== null && $r1['completed_at'] === null,
        'remake starts open with initiated_at set');

    // Second remake on the same case sequences to 2.
    $r2 = createCaseRemake($caseId, $practiceId, 'shade_color', 'lab_related', null, $userId);
    assertTrue($r2 !== null && $r2['remake_number'] === 2, 'second remake gets remake_number 2');
    assertTrue($r2 && $r2['notes'] === null, 'notes are nullable');

    // 'other' without notes is allowed (encouraged by UI hint, not enforced).
    $r3 = createCaseRemake($caseId, $practiceId, 'other', 'other', '', $userId);
    assertTrue($r3 !== null && $r3['remake_number'] === 3,
        'reason=other without notes still records');

    // Invalid codes rejected server-side.
    assertTrue(createCaseRemake($caseId, $practiceId, 'not_a_reason', 'lab_related', null, $userId) === null,
        'invalid reason rejected');
    assertTrue(createCaseRemake($caseId, $practiceId, 'fit_issue', 'not_an_attribution', null, $userId) === null,
        'invalid attribution rejected');

    // ---- Closed-period fallback -------------------------------------------
    // No open period (internal assignment) but a closed lab period exists:
    // the remake links to the lab that most recently held the case.
    $caseId2 = "remake-closed-{$run}";
    saveCaseToCache([
        'id' => $caseId2,
        'practice_id' => $practiceId,
        'patientFirstName' => 'Closed', 'patientLastName' => 'Period',
        'patientDOB' => '1990-01-01', 'dentistName' => 'Dr. Closed',
        'caseType' => 'Denture', 'status' => 'Delivered',
        'assignedTo' => $userEmail,
        'createdByUserId' => $userId,
    ]);
    $idsToClean['cases'][] = $caseId2;
    recordLabAssignmentChange($caseId2, $practiceId, '', $labEmail);
    closeOpenLabPeriodForDeliveredCase($caseId2, $practiceId);
    // Reassign to internal so there is no open period.
    recordLabAssignmentChange($caseId2, $practiceId, $labEmail, $userEmail);

    $rc = createCaseRemake($caseId2, $practiceId, 'occlusion_bite', 'practice_related', null, $userId);
    assertTrue($rc !== null && $rc['lab_period_id'] !== null,
        'remake falls back to most recent closed lab period when none is open');

    // ---- No period at all -> NULL, still records ---------------------------
    $caseId3 = "remake-none-{$run}";
    saveCaseToCache([
        'id' => $caseId3,
        'practice_id' => $practiceId,
        'patientFirstName' => 'No', 'patientLastName' => 'Lab',
        'patientDOB' => '1990-01-01', 'dentistName' => 'Dr. None',
        'caseType' => 'Night Guard', 'status' => 'Designed',
        'assignedTo' => $userEmail,
        'createdByUserId' => $userId,
    ]);
    $idsToClean['cases'][] = $caseId3;

    $rn = createCaseRemake($caseId3, $practiceId, 'patient_change', 'patient_related', 'Patient requested different shade', $userId);
    assertTrue($rn !== null && $rn['lab_period_id'] === null,
        'remake records with lab_period_id NULL when no lab period exists');

    // ---- Completion lifecycle ----------------------------------------------
    $done = completeCaseRemake($r1['id'], $caseId, $practiceId);
    assertTrue($done === 'completed', 'open remake completes');
    $row = $pdo->prepare("SELECT completed_at FROM case_remake_events WHERE id = :id");
    $row->execute(['id' => $r1['id']]);
    $completedAt = $row->fetchColumn();
    assertTrue($completedAt !== null, 'completed_at is stamped');

    $again = completeCaseRemake($r1['id'], $caseId, $practiceId);
    assertTrue($again === 'already_completed', 're-completing is idempotent');
    $row->execute(['id' => $r1['id']]);
    assertTrue($row->fetchColumn() === $completedAt,
        'idempotent complete preserves original completed_at');

    assertTrue(completeCaseRemake(99999999, $caseId, $practiceId) === 'not_found',
        'unknown remake id returns not_found');
    // Cross-tenant guard: completing with a different practice_id must not
    // touch the row.
    assertTrue(completeCaseRemake($r2['id'], $caseId, $practiceId + 99999) === 'not_found',
        'complete is practice-scoped');

    // ---- List --------------------------------------------------------------
    $list = getCaseRemakes($caseId, $practiceId);
    assertTrue(count($list) === 3, 'getCaseRemakes returns all remakes in sequence');
    assertTrue($list[0]['remake_number'] == 1 && $list[2]['remake_number'] == 3,
        'remakes ordered by remake_number');
    assertTrue($list[0]['lab_name'] === $labEmail,
        'list joins the lab period display-name snapshot');

    // =====================================================================
    // Endpoint wiring (source assertions - endpoint cannot run in CLI)
    // =====================================================================
    $src = file_get_contents(__DIR__ . '/../api/case-remakes.php');
    assertTrue(strpos($src, "requireValidPracticeContext") !== false
        && strpos($src, 'requireCaseAccess') !== false,
        'endpoint enforces practice context + case access');
    assertTrue(strpos($src, 'requireCsrfToken') !== false,
        'endpoint enforces CSRF on POST');
    assertTrue(strpos($src, "'remake_initiated'") !== false
        && strpos($src, "'remake_completed'") !== false,
        'endpoint logs remake_initiated and remake_completed activity');
    assertTrue(strpos($src, "archived") !== false
        && strpos($src, "case_archived") !== false,
        'endpoint rejects remakes on archived cases');
    assertTrue(strpos($src, 'isValidRemakeReason') !== false
        && strpos($src, 'isValidRemakeAttribution') !== false,
        'endpoint validates reason and attribution server-side');

    // Activity metadata is sanitized - remake keys are allowlisted.
    $logSrc = file_get_contents(__DIR__ . '/../api/case-activity-log.php');
    assertTrue(strpos($logSrc, "'remake_reason'") !== false
        && strpos($logSrc, "'remake_attribution'") !== false,
        'activity meta allowlist includes remake fields');

    // UI wiring.
    $menuSrc = file_get_contents(__DIR__ . '/../js/case-actions-menu.js');
    assertTrue(strpos($menuSrc, 'data-action="remake"') !== false
        && strpos($menuSrc, 'openCaseRemakesModal') !== false,
        'case actions menu offers Record Remake');
    $mainSrc = file_get_contents(__DIR__ . '/../main.php');
    assertTrue(strpos($mainSrc, 'id="remakeModal"') !== false
        && strpos($mainSrc, 'getRemakeReasons()') !== false,
        'remake modal renders with server-side reason options');

    cleanup($pdo, $idsToClean);
    echo "\n{$pass} passed, {$fail} failed\n";
    exit($fail === 0 ? 0 : 1);
} catch (Throwable $e) {
    cleanup($pdo, $idsToClean);
    fwrite(STDERR, "Exception: " . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n");
    exit(1);
}
