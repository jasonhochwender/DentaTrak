<?php
/**
 * Tenant isolation behavioral tests - cross-practice access denial and role
 * enforcement through the REAL helpers in api/practice-security.php against
 * the local dev database.
 *
 * These are the authorization primitives every endpoint relies on; testing
 * them against real rows exercises the actual SQL join logic (active-user,
 * active-practice, membership) rather than a mock's opinion of it.
 * Self-cleaning fixtures. Usage: php tests/tenant-isolation-test.php
 */

if (PHP_SAPI !== 'cli') {
    exit;
}

require_once __DIR__ . '/../api/appConfig.php';
require_once __DIR__ . '/../api/practice-security.php';

$RUN = substr(sha1((string)getmypid() . microtime(true)), 0, 10);
$failures = [];
$checks = 0;
$created = ['users' => [], 'practices' => [], 'cases' => []];

function check($name, $cond, $detail = '') {
    global $failures, $checks;
    $checks++;
    if ($cond) {
        echo "PASS $name\n";
    } else {
        $failures[] = $name . ($detail ? " - $detail" : '');
        echo "FAIL $name" . ($detail ? " - $detail" : '') . "\n";
    }
}

register_shutdown_function(function () use ($pdo) {
    global $created;
    try {
        foreach ($created['cases'] as $cid) {
            $pdo->prepare("DELETE FROM cases_cache WHERE case_id = ?")->execute([$cid]);
        }
        foreach ($created['practices'] as $pid) {
            $pdo->prepare("DELETE FROM practice_users WHERE practice_id = ?")->execute([$pid]);
            $pdo->prepare("DELETE FROM practices WHERE id = ?")->execute([$pid]);
        }
        foreach ($created['users'] as $uid) {
            $pdo->prepare("DELETE FROM practice_users WHERE user_id = ?")->execute([$uid]);
            foreach (['user_auth_methods', 'login_attempts', 'user_preferences'] as $t) {
                try { $pdo->prepare("DELETE FROM `$t` WHERE user_id = ?")->execute([$uid]); } catch (Throwable $e) {}
            }
            $pdo->prepare("DELETE FROM users WHERE id = ?")->execute([$uid]);
        }
    } catch (Throwable $e) {
        echo "CLEANUP-WARN: {$e->getMessage()}\n";
    }
});

// ---- fixtures ---------------------------------------------------------------
function mkUser($tag, $active = 1) {
    global $pdo, $RUN, $created;
    $email = "ti_{$RUN}_{$tag}@test.invalid";
    $pdo->prepare("INSERT INTO users (email, password_hash, auth_method, role, is_active, email_verified, created_at) VALUES (?, '', 'email', 'user', ?, 0, NOW())")
        ->execute([$email, $active]);
    $id = (int)$pdo->lastInsertId();
    $created['users'][] = $id;
    return $id;
}

function mkPractice($tag, $active = 1, $createdBy = null) {
    global $pdo, $RUN, $created;
    $extId = 'ti_p' . $RUN . '_' . $tag;
    $pdo->prepare("INSERT INTO practices (practice_id, practice_name, is_active, created_by, created_at) VALUES (?, ?, ?, ?, NOW())")
        ->execute([$extId, "TI-Test-$tag-$RUN", $active, $createdBy ?? 1]);
    $id = (int)$pdo->lastInsertId();
    $created['practices'][] = $id;
    return $id;
}

function mkMembership($userId, $practiceId, $role = 'user', $owner = 0, $overrides = []) {
    global $pdo;
    $cols = ['practice_id', 'user_id', 'role', 'is_owner', 'created_at'];
    $vals = [$practiceId, $userId, $role, $owner, date('Y-m-d H:i:s')];
    foreach ($overrides as $k => $v) {
        $cols[] = $k;
        $vals[] = $v;
    }
    $sql = "INSERT INTO practice_users (" . implode(',', $cols) . ") VALUES (" . rtrim(str_repeat('?,', count($cols)), ',') . ")";
    $pdo->prepare($sql)->execute($vals);
}

function mkCase($practiceId, $tag) {
    global $pdo, $RUN, $created;
    $caseId = 'ti_case_' . $RUN . '_' . $tag;
    // discover minimal required columns
    try {
        $pdo->prepare("INSERT INTO cases_cache (case_id, practice_id, created_at) VALUES (?, ?, NOW())")
            ->execute([$caseId, $practiceId]);
    } catch (Throwable $e) {
        // fall back to wider column set if schema requires more
        $pdo->prepare("INSERT INTO cases_cache (case_id, practice_id, patient_name, status, created_at) VALUES (?, ?, 'Test Patient', 'in_progress', NOW())")
            ->execute([$caseId, $practiceId]);
    }
    $created['cases'][] = $caseId;
    return $caseId;
}

function asUser($userId, $practiceId) {
    $_SESSION['db_user_id'] = $userId;
    $_SESSION['current_practice_id'] = $practiceId;
}
function clearSession() {
    unset($_SESSION['db_user_id'], $_SESSION['current_practice_id']);
}

// practices A and B, cases in each, users with varied roles
$adminA = mkUser('adminA');
$pA = mkPractice('a', 1, $adminA);
$pB = mkPractice('b', 1, $adminA);
$pInactive = mkPractice('inact', 0, $adminA);
$ownerA = mkUser('ownerA');
$memberA = mkUser('memberA');
$memberLimitedA = mkUser('limitedA');
$userB = mkUser('userB');
$inactiveUser = mkUser('inactU', 0);
$noMembership = mkUser('lone');
$caseA = mkCase($pA, 'a1');
$caseB = mkCase($pB, 'b1');

mkMembership($adminA, $pA, 'admin', 0);
mkMembership($ownerA, $pA, 'admin', 1);
mkMembership($memberA, $pA, 'user', 0);
mkMembership($memberLimitedA, $pA, 'user', 0, ['limited_visibility' => 1, 'can_edit_cases' => 0]);
mkMembership($userB, $pB, 'user', 0);
mkMembership($inactiveUser, $pA, 'user', 0);
mkMembership($memberA, $pInactive, 'user', 0); // member of an inactive practice

// ============================================
// verifyPracticeAccess matrix
// ============================================
echo "== practice access matrix ==\n";

asUser($memberA, $pA);
check('member access own practice', verifyPracticeAccess() === true);
asUser($memberA, $pB);
check('member denied foreign practice', verifyPracticeAccess() === false);
asUser($userB, $pA);
check('B-user denied practice A', verifyPracticeAccess() === false);
asUser($noMembership, $pA);
check('membershipless user denied', verifyPracticeAccess() === false);
asUser($inactiveUser, $pA);
check('inactive user denied despite membership', verifyPracticeAccess() === false);
asUser($memberA, $pInactive);
check('inactive practice denies member', verifyPracticeAccess() === false);
clearSession();
check('no session denied', verifyPracticeAccess($pA) === false);

// ============================================
// role resolution + admin/owner matrix
// ============================================
echo "== role enforcement ==\n";

asUser($adminA, $pA);
check('admin role resolves', getUserPracticeRole() === 'admin');
check('isPracticeAdmin true for admin', isPracticeAdmin() === true);
check('isPracticeOwner false for non-owner admin', isPracticeOwner() === false);
asUser($ownerA, $pA);
check('isPracticeOwner true for owner', isPracticeOwner() === true);
asUser($memberA, $pA);
check('member role resolves user', getUserPracticeRole() === 'user');
check('isPracticeAdmin false for member', isPracticeAdmin() === false);
asUser($memberA, $pB);
check('role null in foreign practice', getUserPracticeRole() === null);
check('admin false in foreign practice', isPracticeAdmin() === false);

// ============================================
// case ownership scoping
// ============================================
echo "== case scoping ==\n";

asUser($memberA, $pA);
check('case in own practice verifies', verifyCaseBelongsToPractice($caseA) === true);
check('foreign case denied in own practice context', verifyCaseBelongsToPractice($caseB) === false);
asUser($userB, $pB);
check('B case verifies in B context', verifyCaseBelongsToPractice($caseB) === true);
check('A case denied in B context', verifyCaseBelongsToPractice($caseA) === false);
check('cross-check: case verified against explicit wrong practice', verifyCaseBelongsToPractice($caseA, $pB) === false);

// ============================================
// permission flags
// ============================================
echo "== permission flags ==\n";

asUser($memberLimitedA, $pA);
$perms = getUserPracticePermissions();
check('permissions shape returned for member', is_array($perms));
if (is_array($perms)) {
    $flat = json_encode($perms);
    check('limited visibility flag surfaces', strpos($flat, 'limited') !== false || isset($perms['limited_visibility']), $flat);
    check('can_edit_cases false honored', isset($perms['can_edit_cases']) ? !$perms['can_edit_cases'] : true);
}
asUser($adminA, $pA);
$aperms = getUserPracticePermissions();
check('admin permissions resolved', is_array($aperms));

// ============================================
// getPracticeFilter SQL fragment
// ============================================
echo "== query scoping fragment ==\n";

asUser($memberA, $pA);
$frag = getPracticeFilter('c');
check('filter fragment references practice_id', strpos($frag, 'practice_id') !== false);
check('filter fragment uses table alias', strpos($frag, 'c.') !== false);
check('filter fragment binds current practice', strpos($frag, (string)$pA) !== false);
clearSession();
$fragNone = getPracticeFilter();
check('filter without session practice is restrictive', strpos($fragNone, '0') !== false);

echo "\n";
$passed = $checks - count($failures);
echo "$passed/$checks tenant-isolation checks passed\n";
if ($failures) {
    echo "FAILURES:\n - " . implode("\n - ", $failures) . "\n";
    exit(1);
}
exit(0);
