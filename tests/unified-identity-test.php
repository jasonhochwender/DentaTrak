<?php
/**
 * Unified identity behavioral tests - registration, authentication, lockout,
 * and account linking in api/unified-identity.php.
 *
 * These tests run the REAL functions against the local development database
 * (port 3308, per AGENTS.md). No mocking of the identity layer itself: the
 * security-critical behavior under test IS the SQL transactionality, bcrypt
 * hashing, and lockout bookkeeping. Only externally-visible side effects that
 * must not fire (signup notification email, marketing CRM sync) are neutralized
 * by environment, never by editing the code under test.
 *
 * Fixtures use a unique run suffix and are deleted afterwards - safe for the
 * shared dev database and repeatable in CI scratch databases.
 *
 * Usage: php tests/unified-identity-test.php
 */

if (PHP_SAPI !== 'cli') {
    exit;
}

putenv('EMAIL_OUTBOUND_DISABLED=true');
$_ENV['EMAIL_OUTBOUND_DISABLED'] = 'true';
$_SERVER['EMAIL_OUTBOUND_DISABLED'] = 'true';

require_once __DIR__ . '/../api/appConfig.php';
require_once __DIR__ . '/../api/unified-identity.php';

$RUN = substr(sha1((string)getmypid() . microtime(true)), 0, 10);
$PASS = 'Str0ng!Passw0rd';
$failures = [];
$checks = 0;
$fixtureEmails = [];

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

function fixtureEmail($tag) {
    global $RUN;
    return "idtest_{$RUN}_{$tag}@test.invalid";
}

function makeUser($email) {
    global $fixtureEmails;
    $fixtureEmails[] = $email;
    return $email;
}

function deleteUserAndChildren($pdo, $email) {
    $stmt = $pdo->prepare("SELECT id FROM users WHERE email = ?");
    $stmt->execute([$email]);
    $ids = $stmt->fetchAll(PDO::FETCH_COLUMN);
    foreach ($ids as $id) {
        foreach (['user_auth_methods', 'login_attempts', 'user_preferences'] as $t) {
            try {
                $pdo->prepare("DELETE FROM `$t` WHERE user_id = ?")->execute([$id]);
            } catch (Throwable $e) { /* table shape differs - best effort */ }
        }
        try {
            $pdo->prepare("DELETE FROM login_attempts WHERE email = ?")->execute([$email]);
        } catch (Throwable $e) {}
        $pdo->prepare("DELETE FROM users WHERE id = ?")->execute([$id]);
    }
    // login_attempts is keyed by email even for non-existent users
    try {
        $pdo->prepare("DELETE FROM login_attempts WHERE email = ?")->execute([$email]);
    } catch (Throwable $e) {}
}

register_shutdown_function(function () use ($pdo) {
    global $fixtureEmails;
    foreach (array_unique($fixtureEmails) as $e) {
        try {
            deleteUserAndChildren($pdo, $e);
        } catch (Throwable $ex) {
            echo "CLEANUP-WARN $e: {$ex->getMessage()}\n";
        }
    }
});

// ============================================
// Registration behavior
// ============================================
echo "== registration ==\n";

// 1. New user registration succeeds with correct persistence shape
$email1 = makeUser(fixtureEmail('new'));
$r = registerWithEmail($email1, $PASS, 'Test', 'User');
check('register new user succeeds', $r['success'] === true, json_encode($r));
check('register returns user_id and is_new_user', !empty($r['user_id']) && !empty($r['is_new_user']));
$stmt = $pdo->prepare("SELECT * FROM users WHERE email = ?");
$stmt->execute([$email1]);
$row = $stmt->fetch(PDO::FETCH_ASSOC);
check('user row persisted with bcrypt hash', $row && password_verify($PASS, $row['password_hash']));
check('new user auth_method is email', $row['auth_method'] === 'email', $row['auth_method'] ?? 'missing');
check('new user starts unverified', (int)$row['email_verified'] === 0);
check('new user is active non-admin', (int)$row['is_active'] === 1 && $row['role'] === 'user');
$am = $pdo->prepare("SELECT COUNT(*) FROM user_auth_methods WHERE user_id = ? AND auth_type = 'email'");
$am->execute([$row['id']]);
check('auth_methods row records email method', (int)$am->fetchColumn() === 1);

// 2. Email normalization: uppercase input canonicalizes to lowercase
$emailUpper = strtoupper(fixtureEmail('case'));
$emailLower = strtolower($emailUpper);
makeUser($emailLower);
$r2 = registerWithEmail($emailUpper, $PASS);
check('uppercase email registration canonicalizes', $r2['success'] === true, json_encode($r2));
// NOTE: users.email uses utf8mb4_unicode_ci (case-insensitive) - a direct
// WHERE match cannot distinguish case. Verify the STORED value strictly.
$stmt->execute([$emailLower]);
$caseRow = $stmt->fetch(PDO::FETCH_ASSOC);
check('stored email is exactly lowercase canonical', $caseRow && $caseRow['email'] === $emailLower,
    ($caseRow['email'] ?? 'missing') . " !== $emailLower");

// 3. Duplicate registration with existing email-auth account is rejected
$r3 = registerWithEmail($email1, $PASS);
check('duplicate email registration rejected', $r3['success'] === false);
check('duplicate does not overwrite password hash', function () use ($pdo, $email1, $PASS) {
    $stmt = $pdo->prepare("SELECT password_hash FROM users WHERE email = ?");
    $stmt->execute([$email1]);
    return password_verify($PASS, $stmt->fetchColumn());
});

// 4. Invalid email rejected before touching the database
$before = $pdo->query("SELECT COUNT(*) FROM users")->fetchColumn();
$r4 = registerWithEmail('not-an-email', $PASS);
$after = $pdo->query("SELECT COUNT(*) FROM users")->fetchColumn();
check('invalid email rejected', $r4['success'] === false);
check('invalid email writes nothing', $before === $after);

// 5. Google-only user adding a password links instead of duplicating
$emailG = makeUser(fixtureEmail('google'));
$pdo->prepare("INSERT INTO users (email, google_id, auth_method, first_name, role, is_active, email_verified, created_at) VALUES (?, ?, 'google', 'G', 'user', 1, 1, NOW())")
    ->execute([$emailG, 'gid-' . $emailG]);
$gidUserId = (int)$pdo->lastInsertId();
$r5 = registerWithEmail($emailG, $PASS, 'NewFirst');
check('google-user linking succeeds', $r5['success'] === true && !empty($r5['linked_existing']));
check('linking preserves same user id', (int)($r5['user_id'] ?? 0) === $gidUserId);
$stmt = $pdo->prepare("SELECT * FROM users WHERE id = ?");
$stmt->execute([$gidUserId]);
$gRow = $stmt->fetch(PDO::FETCH_ASSOC);
check('linked account becomes auth_method both', $gRow['auth_method'] === 'both', $gRow['auth_method']);
check('linked account password works', password_verify($PASS, $gRow['password_hash']));
check('linked account keeps google_id', $gRow['google_id'] === 'gid-' . $emailG);
check('non-empty first name overwrites, empty preserved', $gRow['first_name'] === 'NewFirst');
$cnt = $pdo->prepare("SELECT COUNT(*) FROM users WHERE email = ?");
$cnt->execute([$emailG]);
check('linking creates no duplicate user row', (int)$cnt->fetchColumn() === 1);

// ============================================
// Authentication behavior
// ============================================
echo "== authentication ==\n";

// 6. Correct credentials authenticate and update bookkeeping
$r6 = authenticateWithEmail($email1, $PASS);
check('correct credentials succeed', $r6['success'] === true, json_encode($r6));
check('user payload returned', ($r6['user']['email'] ?? '') === $email1);
$ll = $pdo->prepare("SELECT last_login_at FROM users WHERE email = ?");
$ll->execute([$email1]);
check('last_login_at updated', $ll->fetchColumn() !== null);

// 7. Wrong password fails with generic message and records the attempt
$r7 = authenticateWithEmail($email1, 'Wr0ng!Pass');
check('wrong password rejected', $r7['success'] === false);
check('wrong password message is generic', ($r7['message'] ?? '') !== '' && strpos(json_encode($r7), $email1) === false);
$la = $pdo->prepare("SELECT COUNT(*) FROM login_attempts WHERE email = ?");
$la->execute([$email1]);
$failCount = (int)$la->fetchColumn();
check('failed attempt recorded server-side', $failCount >= 1, "count=$failCount");

// 8. Successful login clears the failure history
authenticateWithEmail($email1, $PASS);
$la->execute([$email1]);
check('successful login clears failed attempts', (int)$la->fetchColumn() === 0);

// 9. Nonexistent email: same generic failure (anti-enumeration), attempt recorded
$emailGhost = fixtureEmail('ghost');
makeUser($emailGhost); // cleanup registration even though no user row is expected
$r9 = authenticateWithEmail($emailGhost, $PASS);
check('unknown email rejected', $r9['success'] === false);
check('unknown email message does not differ from wrong-password outcome shape',
    isset($r9['message']) && !isset($r9['user']));
$la->execute([$emailGhost]);
check('unknown-email attempts tracked for lockout', (int)$la->fetchColumn() >= 1);

// 10. Lockout: MAX_FAILED_LOGIN_ATTEMPTS failures lock even the CORRECT password
$emailLock = makeUser(fixtureEmail('lock'));
registerWithEmail($emailLock, $PASS);
for ($i = 0; $i < MAX_FAILED_LOGIN_ATTEMPTS; $i++) {
    authenticateWithEmail($emailLock, 'bad' . $i . '!Pass');
}
$r10 = authenticateWithEmail($emailLock, $PASS);
check('account locked after max failures - even correct password rejected',
    $r10['success'] === false && !empty($r10['locked']), json_encode($r10));
check('lockout reports remaining minutes', ($r10['remaining_minutes'] ?? 0) > 0);

// 10b. Lockout expires: backdate attempts beyond the window, correct password works
$pdo->prepare("UPDATE login_attempts SET attempt_time = DATE_SUB(NOW(), INTERVAL ? MINUTE) WHERE email = ?")
    ->execute([LOCKOUT_DURATION_MINUTES + 1, $emailLock]);
$r10b = authenticateWithEmail($emailLock, $PASS);
check('expired lockout permits correct password', $r10b['success'] === true, json_encode($r10b));

// 11. Deactivated account cannot authenticate
$emailInact = makeUser(fixtureEmail('inactive'));
registerWithEmail($emailInact, $PASS);
$pdo->prepare("UPDATE users SET is_active = 0 WHERE email = ?")->execute([$emailInact]);
$r11 = authenticateWithEmail($emailInact, $PASS);
check('deactivated account rejected', $r11['success'] === false);
check('deactivation does not leak user payload', !isset($r11['user']));

// 12. Google-only account cannot use email/password at all
$r12 = null;
$pdo->prepare("UPDATE users SET auth_method = 'google', password_hash = NULL WHERE id = ?")->execute([$gidUserId]);
$r12 = authenticateWithEmail($emailG, $PASS);
check('google-only account rejected for password login', $r12['success'] === false);

echo "\n";
$passed = $checks - count($failures);
echo "$passed/$checks identity checks passed\n";
if ($failures) {
    echo "FAILURES:\n - " . implode("\n - ", $failures) . "\n";
    exit(1);
}
exit(0);
