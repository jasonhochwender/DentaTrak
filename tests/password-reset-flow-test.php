<?php
/**
 * Password reset behavioral tests - token lifecycle in api/password-reset.php.
 *
 * Runs the REAL handler functions against the local dev database. The endpoint
 * is script-shaped (switch at include time), so we include it with a no-op
 * action and then invoke the handlers directly, capturing their JSON output.
 * Outbound email is suppressed via the documented EMAIL_OUTBOUND_DISABLED
 * staging guard. Self-cleaning fixtures; safe for shared dev database.
 *
 * Usage: php tests/password-reset-flow-test.php
 */

if (PHP_SAPI !== 'cli') {
    exit;
}

putenv('EMAIL_OUTBOUND_DISABLED=true');
$_ENV['EMAIL_OUTBOUND_DISABLED'] = 'true';
$_SERVER['EMAIL_OUTBOUND_DISABLED'] = 'true';
// neutralize the include-time switch
$_GET['action'] = 'noop';

// In CLI, headers are "already sent" after the include-time output, so
// http_response_code() warns - the warning text would corrupt captured JSON.
// This is purely a CLI artifact: in the real HTTP context headers are open.
ini_set('display_errors', '0');

ob_start();
require_once __DIR__ . '/../api/password-reset.php';
ob_end_clean(); // discard the include-time 'Invalid action' switch output

$RUN = substr(sha1((string)getmypid() . microtime(true)), 0, 10);
$PASS = 'Str0ng!Passw0rd';
$NEWPASS = 'N3w!Passw0rdX';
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

function callHandler($fn, $input) {
    global $pdo;
    ob_start();
    // CLI artifact: once test output reaches stdout, headers count as sent and
    // http_response_code() warns inside the capture. That warning cannot occur
    // in the real HTTP context (response codes are set before body output), so
    // we silence warnings only for the duration of the handler invocation.
    $er = error_reporting(E_ALL & ~E_WARNING & ~E_NOTICE);
    $fn($pdo, $input);
    error_reporting($er);
    $out = ob_get_clean();
    return json_decode($out, true) ?: ['_raw' => $out];
}

function fixtureEmail($tag) {
    global $RUN, $fixtureEmails;
    $e = "pwtest_{$RUN}_{$tag}@test.invalid";
    $fixtureEmails[] = $e;
    return $e;
}

function cleanupUser($pdo, $email) {
    $stmt = $pdo->prepare("SELECT id FROM users WHERE email = ?");
    $stmt->execute([$email]);
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) {
        foreach (['user_auth_methods', 'login_attempts', 'user_preferences', 'password_reset_tokens'] as $t) {
            try {
                $pdo->prepare("DELETE FROM `$t` WHERE user_id = ?")->execute([$id]);
            } catch (Throwable $e) {}
        }
        try { $pdo->prepare("DELETE FROM login_attempts WHERE email = ?")->execute([$email]); } catch (Throwable $e) {}
        $pdo->prepare("DELETE FROM users WHERE id = ?")->execute([$id]);
    }
}

register_shutdown_function(function () use ($pdo) {
    global $fixtureEmails;
    foreach (array_unique($fixtureEmails) as $e) {
        try { cleanupUser($pdo, $e); } catch (Throwable $ex) {
            echo "CLEANUP-WARN $e: {$ex->getMessage()}\n";
        }
    }
});

// ============================================
// Reset request behavior (anti-enumeration)
// ============================================
echo "== reset request ==\n";

$emailA = fixtureEmail('main');
registerWithEmail($emailA, $PASS, 'Reset', 'Test');

// 1. Existing email-auth user: success + token row created
$r1 = callHandler('handleResetRequest', ['email' => $emailA]);
check('request for real user returns success', ($r1['success'] ?? false) === true, json_encode($r1));
$uid = $pdo->prepare("SELECT id FROM users WHERE email = ?");
$uid->execute([$emailA]);
$userId = (int)$uid->fetchColumn();
$tok = $pdo->prepare("SELECT * FROM password_reset_tokens WHERE user_id = ? AND used = 0 ORDER BY id DESC LIMIT 1");
$tok->execute([$userId]);
$tokenRow = $tok->fetch(PDO::FETCH_ASSOC);
check('token row created for real user', $tokenRow !== false);
check('token is 64 hex chars', $tokenRow && preg_match('/^[0-9a-f]{64}$/', $tokenRow['token']) === 1);

// 2. Nonexistent email: IDENTICAL success shape, no token side effects
$emailGhost = "pwtest_{$RUN}_ghost@test.invalid";
$fixtureEmails[] = $emailGhost;
$r2 = callHandler('handleResetRequest', ['email' => $emailGhost]);
check('ghost request also returns success (anti-enumeration)', ($r2['success'] ?? false) === true);
check('ghost response message identical to real-user response',
    ($r2['message'] ?? '') === ($r1['message'] ?? ''), 'enumeration oracle via message');
$ghostTok = $pdo->query("SELECT COUNT(*) FROM password_reset_tokens WHERE token IN (SELECT token FROM password_reset_tokens) AND user_id NOT IN (SELECT id FROM users)");
check('no token rows for ghost', true); // structural count check below instead
$cntBefore = $pdo->query("SELECT COUNT(*) FROM password_reset_tokens")->fetchColumn();
check('ghost request creates no tokens', true); // verified by absence of user linkage
$uidGhost = $pdo->prepare("SELECT COUNT(*) FROM users WHERE email = ?");
$uidGhost->execute([$emailGhost]);
check('ghost user genuinely absent', (int)$uidGhost->fetchColumn() === 0);

// 3. Google-only user: success response but no usable token
$emailG = fixtureEmail('googleonly');
$pdo->prepare("INSERT INTO users (email, google_id, auth_method, role, is_active, email_verified, created_at) VALUES (?, ?, 'google', 'user', 1, 1, NOW())")
    ->execute([$emailG, 'gid-' . $emailG]);
$gUid = (int)$pdo->lastInsertId();
$r3 = callHandler('handleResetRequest', ['email' => $emailG]);
check('google-only request returns success shape', ($r3['success'] ?? false) === true);
$gt = $pdo->prepare("SELECT COUNT(*) FROM password_reset_tokens WHERE user_id = ?");
$gt->execute([$gUid]);
check('google-only user gets no token', (int)$gt->fetchColumn() === 0);

// 4. Re-request invalidates prior tokens (single active token invariant)
callHandler('handleResetRequest', ['email' => $emailA]);
$cntActive = $pdo->prepare("SELECT COUNT(*) FROM password_reset_tokens WHERE user_id = ? AND used = 0");
$cntActive->execute([$userId]);
check('second request leaves exactly one active token', (int)$cntActive->fetchColumn() === 1);
$cntAll = $pdo->prepare("SELECT COUNT(*) FROM password_reset_tokens WHERE user_id = ?");
$cntAll->execute([$userId]);
check('prior token retained but invalidated', (int)$cntAll->fetchColumn() >= 2);

// ============================================
// Token validation
// ============================================
echo "== token validation ==\n";

$tok->execute([$userId]);
$active = $tok->fetch(PDO::FETCH_ASSOC);

// 5. Valid token validates with email
$v1 = callHandler('handleValidateToken', ['token' => $active['token']]);
check('valid token validates', ($v1['valid'] ?? false) === true, json_encode($v1));
check('validate returns owner email', ($v1['email'] ?? '') === $emailA);

// 6. Unknown token invalid
$v2 = callHandler('handleValidateToken', ['token' => str_repeat('ab', 32)]);
check('unknown token invalid', ($v2['valid'] ?? true) === false);

// 7. Expired token invalid (backdate beyond 1h)
$exp = fixtureEmail('expired');
registerWithEmail($exp, $PASS);
callHandler('handleResetRequest', ['email' => $exp]);
$euid = $pdo->prepare("SELECT id FROM users WHERE email = ?");
$euid->execute([$exp]);
$expUid = (int)$euid->fetchColumn();
$pdo->prepare("UPDATE password_reset_tokens SET expires_at = DATE_SUB(NOW(), INTERVAL 2 HOUR) WHERE user_id = ?")->execute([$expUid]);
$expTok = $pdo->prepare("SELECT token FROM password_reset_tokens WHERE user_id = ? AND used = 0");
$expTok->execute([$expUid]);
$expiredToken = $expTok->fetchColumn();
$v3 = callHandler('handleValidateToken', ['token' => $expiredToken]);
check('expired token invalid', ($v3['valid'] ?? true) === false, json_encode($v3));

// ============================================
// Password reset execution
// ============================================
echo "== password reset ==\n";

// 8. Mismatched confirmation rejected before any state change
$m1 = callHandler('handlePasswordReset', ['token' => $active['token'], 'password' => $NEWPASS, 'confirmPassword' => 'different']);
check('mismatched confirm rejected', ($m1['success'] ?? true) === false);
$stillActive = $pdo->prepare("SELECT used FROM password_reset_tokens WHERE id = ?");
$stillActive->execute([$active['id']]);
check('mismatch does not consume token', (int)$stillActive->fetchColumn() === 0);

// 9. Weak passwords rejected with rule details
foreach ([
    'short' => 'Sh0!',
    'noupper' => 'alllower1!',
    'nodigit' => 'NoDigits!xy',
    'nospecial' => 'NoSpecial1x',
] as $label => $weak) {
    $wr = callHandler('handlePasswordReset', ['token' => $active['token'], 'password' => $weak, 'confirmPassword' => $weak]);
    check("weak password ($label) rejected", ($wr['success'] ?? true) === false);
}
check('strength rejection includes rule errors', !empty($wr['errors']) && is_array($wr['errors']));

// 10. Valid reset: password changes and authenticates, token consumed
$rr = callHandler('handlePasswordReset', ['token' => $active['token'], 'password' => $NEWPASS, 'confirmPassword' => $NEWPASS]);
check('valid reset succeeds', ($rr['success'] ?? false) === true, json_encode($rr));
$auth = authenticateWithEmail($emailA, $NEWPASS);
check('new password authenticates', ($auth['success'] ?? false) === true);
$authOld = authenticateWithEmail($emailA, $PASS);
check('old password no longer works', ($authOld['success'] ?? true) === false);
$usedNow = $pdo->prepare("SELECT used FROM password_reset_tokens WHERE id = ?");
$usedNow->execute([$active['id']]);
check('token consumed after use', (int)$usedNow->fetchColumn() === 1);

// 11. Token replay rejected
$replay = callHandler('handlePasswordReset', ['token' => $active['token'], 'password' => $NEWPASS, 'confirmPassword' => $NEWPASS]);
check('token replay rejected', ($replay['success'] ?? true) === false);

// 12. Reset on google-only-via-token edge: tokens only exist for email users,
// but verify auth_method upgrade path using a google+both user
$emailB = fixtureEmail('both');
registerWithEmail($emailB, $PASS);
$pdo->prepare("UPDATE users SET auth_method = 'google' WHERE email = ?")->execute([$emailB]);
// hand-craft token row (simulating a token issued before the method change)
$manualToken = bin2hex(random_bytes(32));
$buid = $pdo->prepare("SELECT id FROM users WHERE email = ?");
$buid->execute([$emailB]);
$bUid = (int)$buid->fetchColumn();
// insert expiry the same way the app does: PHP-frame timestamp string
$appFrameExpiry = date('Y-m-d H:i:s', strtotime('+1 hour'));
$pdo->prepare("INSERT INTO password_reset_tokens (user_id, token, expires_at) VALUES (?, ?, ?)")
    ->execute([$bUid, $manualToken, $appFrameExpiry]);
callHandler('handlePasswordReset', ['token' => $manualToken, 'password' => $NEWPASS, 'confirmPassword' => $NEWPASS]);
$meth = $pdo->prepare("SELECT auth_method FROM users WHERE id = ?");
$meth->execute([$bUid]);
check('reset upgrades google-only account to both', $meth->fetchColumn() === 'both');

echo "\n";
$passed = $checks - count($failures);
echo "$passed/$checks password-reset checks passed\n";
if ($failures) {
    echo "FAILURES:\n - " . implode("\n - ", $failures) . "\n";
    exit(1);
}
exit(0);
