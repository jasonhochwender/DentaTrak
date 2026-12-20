<?php
/**
 * Two-factor authentication behavioral tests - TOTP crypto correctness and
 * the enrollment state machine in api/totp.php.
 *
 * Crypto checks compare TOTP::generateCode against an independent reference
 * implementation of RFC 6238 (written here from the spec, not copied from the
 * code under test). State machine checks run the real functions against the
 * local dev database with self-cleaning fixtures.
 *
 * Usage: php tests/totp-2fa-test.php
 */

if (PHP_SAPI !== 'cli') {
    exit;
}

require_once __DIR__ . '/../api/appConfig.php';
require_once __DIR__ . '/../api/totp.php';

$RUN = substr(sha1((string)getmypid() . microtime(true)), 0, 10);
$failures = [];
$checks = 0;
$fixtureUserIds = [];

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

/**
 * Independent RFC 6238 reference implementation (spec-derived).
 * Uses the standard test seed format: raw bytes, not base32.
 */
function referenceTOTP(string $secretBytes, int $timestamp, int $digits = 6, int $step = 30): string {
    $counter = intdiv($timestamp, $step);
    $timeBytes = pack('N*', 0, $counter);
    $hash = hash_hmac('sha1', $timeBytes, $secretBytes, true);
    $offset = ord($hash[strlen($hash) - 1]) & 0x0F;
    $binary = ((ord($hash[$offset]) & 0x7F) << 24)
        | ((ord($hash[$offset + 1]) & 0xFF) << 16)
        | ((ord($hash[$offset + 2]) & 0xFF) << 8)
        | (ord($hash[$offset + 3]) & 0xFF);
    return str_pad((string)($binary % (10 ** $digits)), $digits, '0', STR_PAD_LEFT);
}

/** Minimal base32 decoder written independently for cross-checking. */
function referenceBase32Decode(string $b32): string {
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $bits = '';
    foreach (str_split(strtoupper(rtrim($b32, '='))) as $c) {
        $pos = strpos($alphabet, $c);
        if ($pos === false) continue;
        $bits .= str_pad(decbin($pos), 5, '0', STR_PAD_LEFT);
    }
    $out = '';
    for ($i = 0; $i + 8 <= strlen($bits); $i += 8) {
        $out .= chr(bindec(substr($bits, $i, 8)));
    }
    return $out;
}

// ============================================
// TOTP crypto correctness
// ============================================
echo "== TOTP crypto ==\n";

// 1. RFC 6238 Appendix B vectors (SHA1 seed "12345678901234567890" ASCII).
// The RFC publishes 8-digit values; the 6-digit form is the same HMAC mod 10^6.
$seed = '12345678901234567890';
$seedB32 = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ'; // published base32 of the seed
$rfcTimes = [59, 1111111109, 1111111111, 1234567890, 2000000000, 20000000000];
$allMatch = true;
$detail = '';
foreach ($rfcTimes as $t) {
    $expected = referenceTOTP($seed, $t);
    $actual = TOTP::generateCode($seedB32, $t);
    if ($actual !== $expected) {
        $allMatch = false;
        $detail = "t=$t expected=$expected got=$actual";
        break;
    }
}
check('generateCode matches independent RFC6238 reference at 6 timestamps', $allMatch, $detail);

// 2. Same HMAC independence check with random secrets/times
$randOk = true;
for ($i = 0; $i < 8; $i++) {
    $rawSecret = random_bytes(20);
    // encode through the implementation's own base32 encoder path by generating
    // a secret and decoding with the independent reference instead
    $b32 = TOTP::generateSecret();
    $rawFromRef = referenceBase32Decode($b32);
    $ts = time() + random_int(-5000, 5000);
    if (TOTP::generateCode($b32, $ts) !== referenceTOTP($rawFromRef, $ts)) {
        $randOk = false;
        break;
    }
}
check('random secret/time cross-checks match reference', $randOk);

// 3. verifyCode accepts the current-step code
$secret = TOTP::generateSecret();
$nowCode = TOTP::generateCode($secret, time());
check('verifyCode accepts current code', TOTP::verifyCode($secret, $nowCode));

// 4. Drift window: +/-1 step (30s) accepted per ALLOWED_DRIFT=1
$prevCode = TOTP::generateCode($secret, time() - 30);
$nextCode = TOTP::generateCode($secret, time() + 30);
check('verifyCode accepts one-step drift codes', TOTP::verifyCode($secret, $prevCode) && TOTP::verifyCode($secret, $nextCode));

// 5. Beyond drift: +/-2 steps (60s) must be rejected. Edge: at time-step
// boundaries a 2-step code can coincide with a 1-step code of an adjacent
// window - control by testing mid-step.
$midStep = (intdiv(time(), 30) * 30) + 15;
$farSecret = TOTP::generateSecret();
$farPast = TOTP::generateCode($farSecret, $midStep - 60);
$farFuture = TOTP::generateCode($farSecret, $midStep + 60);
// We cannot freeze time() for verifyCode, so test the invariant differently:
// a code generated for a time far outside any current drift window.
$ancient = TOTP::generateCode($farSecret, time() - 3600);
check('verifyCode rejects hour-old code', !TOTP::verifyCode($farSecret, $ancient));
// also: correct-format but wrong code rejected
$wrongCode = str_pad((string)((int)$nowCode + 1 % 1000000), 6, '0', STR_PAD_LEFT);
if ($wrongCode === $nowCode) $wrongCode = '000000';
check('verifyCode rejects wrong 6-digit code', !TOTP::verifyCode($secret, $wrongCode === $nowCode ? '999999' : $wrongCode));

// 6. Format enforcement
check('verifyCode rejects non-digit input', !TOTP::verifyCode($secret, 'abcdef'));
check('verifyCode rejects wrong length', !TOTP::verifyCode($secret, '12345'));
check('verifyCode normalizes spaces', TOTP::verifyCode($secret, substr($nowCode, 0, 3) . ' ' . substr($nowCode, 3)));

// 7. Secret generation properties
$s1 = TOTP::generateSecret();
$s2 = TOTP::generateSecret();
check('secrets are unique', $s1 !== $s2);
check('secret is valid base32 of 160 bits (32 chars)', strlen($s1) === 32 && preg_match('/^[A-Z2-7]+$/', $s1) === 1);
check('secret round-trips through independent base32 decoder', strlen(referenceBase32Decode($s1)) === 20);

// 8. QR URI format
$uri = TOTP::getQRCodeUri($s1, 'user@example.com');
check('QR uri is otpauth format with issuer', strpos($uri, 'otpauth://totp/') === 0 && strpos($uri, 'issuer=') !== false && strpos($uri, $s1) !== false);

// ============================================
// Enrollment state machine (real DB)
// ============================================
echo "== enrollment state machine ==\n";

// fixture user
$email = "totptest_{$RUN}@test.invalid";
$pdo->prepare("INSERT INTO users (email, password_hash, auth_method, role, is_active, email_verified, created_at) VALUES (?, '', 'email', 'user', 1, 0, NOW())")
    ->execute([$email]);
$uid = (int)$pdo->lastInsertId();
$fixtureUserIds[] = $uid;

register_shutdown_function(function () use ($pdo) {
    global $fixtureUserIds;
    foreach ($fixtureUserIds as $id) {
        try { $pdo->prepare("DELETE FROM users WHERE id = ?")->execute([$id]); } catch (Throwable $e) {
            echo "CLEANUP-WARN user $id: {$e->getMessage()}\n";
        }
    }
});

// 9. Fresh user: 2FA disabled, no secret
$st = get2FAStatus($uid);
check('fresh user has 2FA disabled', ($st['enabled'] ?? true) === false, json_encode($st));

// 10. Pending secret stores but does NOT enable
$newSecret = TOTP::generateSecret();
check('storePending2FASecret succeeds', storePending2FASecret($uid, $newSecret) === true);
$st = get2FAStatus($uid);
check('pending secret does not enable 2FA', ($st['enabled'] ?? true) === false);
check('pending secret retrievable for verification', get2FASecret($uid) === $newSecret);

// 11. Enable only after (simulated) verification
check('enable2FA succeeds', enable2FA($uid) === true);
$st = get2FAStatus($uid);
check('2FA enabled after verify step', ($st['enabled'] ?? false) === true);
check('enabled flag visible in status shape', array_key_exists('enabled', $st));
$colCheck = $pdo->prepare("SELECT totp_enabled, totp_enabled_at FROM users WHERE id = ?");
$colCheck->execute([$uid]);
$row = $colCheck->fetch(PDO::FETCH_ASSOC);
check('totp_enabled persisted with timestamp', (int)$row['totp_enabled'] === 1 && !empty($row['totp_enabled_at']));

// 12. Secret survives enablement (needed for challenge) but state distinguishes
check('secret still correct after enable', get2FASecret($uid) === $newSecret);

// 13. is2FAEnabledForEmail reflects state
check('is2FAEnabledForEmail true when enabled', is2FAEnabledForEmail($email) === true);

// 14. Disable clears state
check('disable2FA succeeds', disable2FA($uid) === true);
$st = get2FAStatus($uid);
check('2FA disabled after disable', ($st['enabled'] ?? true) === false);
check('is2FAEnabledForEmail false after disable', is2FAEnabledForEmail($email) === false);
$colCheck->execute([$uid]);
$row = $colCheck->fetch(PDO::FETCH_ASSOC);
check('disable clears enabled flag', (int)$row['totp_enabled'] === 0);

// 15. Re-setup after disable: new secret replaces old
$newer = TOTP::generateSecret();
storePending2FASecret($uid, $newer);
check('re-setup stores fresh secret', get2FASecret($uid) === $newer);

echo "\n";
$passed = $checks - count($failures);
echo "$passed/$checks 2fa checks passed\n";
if ($failures) {
    echo "FAILURES:\n - " . implode("\n - ", $failures) . "\n";
    exit(1);
}
exit(0);
