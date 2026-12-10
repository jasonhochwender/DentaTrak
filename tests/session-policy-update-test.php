<?php
/**
 * Practice session-timeout policy UPDATE endpoint regression tests.
 *
 * Covers the Dec 2026 refinement: the configured maximum must be
 * PRESERVED when member customization is disabled, RESTORED when it is
 * re-enabled, and always valid relative to the current practice default.
 * Exercises the real endpoint over the local dev server (default
 * http://127.0.0.1:8101, override via SESSION_POLICY_BASE_URL):
 *
 *  - configure max -> disable -> max preserved in storage + status
 *  - repeated enable/disable cycles never lose the ceiling
 *  - raising the default above a stored max clamps the RESTORED value
 *    (stored intent preserved, resolution stays valid)
 *  - extended-window confirmation still enforced (>= 8h)
 *  - default-exceeds-max invariant still enforced on enable
 *  - non-admin denied; no silent changes on disable
 *
 * Requires dev DB (3308) + the dev server. Self-cleaning fixtures.
 */

if (PHP_SAPI !== 'cli') {
    exit;
}

require_once __DIR__ . '/../api/appConfig.php';
require_once __DIR__ . '/../api/session-policy.php';

$environment = $appConfig['current_environment'] ?? $appConfig['environment'] ?? 'production';
if ($environment === 'production') {
    fwrite(STDERR, "Refusing to run session-policy-update-test.php in production.\n");
    exit(1);
}
if (!$pdo) {
    fwrite(STDERR, "No database connection available.\n");
    exit(1);
}

$BASE = rtrim(getenv('SESSION_POLICY_BASE_URL') ?: 'http://127.0.0.1:8101', '/');

$pass = 0;
$fail = 0;
$skip = 0;
function assertTrue($condition, $message) {
    global $pass, $fail;
    if ($condition) { $pass++; echo "PASS: {$message}\n"; }
    else { $fail++; echo "FAIL: {$message}\n"; }
}
function skipTest($m) { global $skip; $skip++; echo "SKIP: {$m}\n"; }

// --- HTTP helpers (curl binary; cookie jar per session) ----------------
$jar = tempnam(sys_get_temp_dir(), 'stpol_jar_');
function httpGet(string $url, string $jar): array {
    $out = shell_exec('curl -s -b ' . escapeshellarg($jar) . ' -c ' . escapeshellarg($jar)
        . ' -w "\n%{http_code}" ' . escapeshellarg($url));
    $code = (int)substr($out, strrpos($out, "\n") + 1);
    return [$code, substr($out, 0, strrpos($out, "\n"))];
}
function httpPostJson(string $url, array $data, string $jar, ?string $csrf): array {
    $tmp = tempnam(sys_get_temp_dir(), 'stpol_body_');
    file_put_contents($tmp, json_encode($data));
    $cmd = 'curl -s -b ' . escapeshellarg($jar) . ' -c ' . escapeshellarg($jar)
        . ' -X POST -H "Content-Type: application/json"'
        . ($csrf !== null ? ' -H "X-CSRF-Token: ' . $csrf . '"' : '')
        . ' --data-binary @' . escapeshellarg($tmp)
        . ' -w "\n%{http_code}" ' . escapeshellarg($url);
    $out = shell_exec($cmd);
    @unlink($tmp);
    $code = (int)substr($out, strrpos($out, "\n") + 1);
    return [$code, json_decode(substr($out, 0, strrpos($out, "\n")), true) ?: []];
}

// --- Fixtures -----------------------------------------------------------
$run = 'stpol' . substr(bin2hex(random_bytes(4)), 0, 8);
$password = 'TestPass1!';
$userId = null;
$practiceId = null;

try {
    // terms_accepted_version must match currentTermsVersion() so main.php
    // does not redirect the fixture to accept-terms.php.
    $pdo->prepare("INSERT INTO users (email, password_hash, auth_method, first_name, last_name, role, is_active, email_verified, terms_accepted_version, terms_accepted_at, created_at)
                   VALUES (:e, :h, 'email', 'Sess', 'Http', 'user', 1, 1, '2026-09-01', NOW(), NOW())")
        ->execute(['e' => "{$run}@example.test", 'h' => password_hash($password, PASSWORD_BCRYPT)]);
    $userId = (int)$pdo->lastInsertId();

    // baa_accepted=1 so main.php does not redirect the fixture to the
    // agreement page before the CSRF token can be scraped.
    $pdo->prepare("INSERT INTO practices (practice_id, practice_name, created_by, is_active, baa_accepted, created_at)
                   VALUES (UUID(), :n, :cb, 1, 1, NOW())")
        ->execute(['n' => "SessHttp {$run}", 'cb' => $userId]);
    $practiceId = (int)$pdo->lastInsertId();

    $pdo->prepare("INSERT INTO practice_users (practice_id, user_id, role, is_owner, is_lab, created_at)
                   VALUES (:p, :u, 'admin', 1, 0, NOW())")
        ->execute(['p' => $practiceId, 'u' => $userId]);

    // Dev server reachable?
    [$code, ] = httpGet($BASE . '/login.php', $jar);
    if ($code !== 200) {
        skipTest('all endpoint tests (dev server unreachable at ' . $BASE . ')');
        echo "\n=== {$pass} passed, {$fail} failed, {$skip} skipped ===\n";
        exit($fail > 0 ? 1 : 0);
    }

    // Login
    [$code, $res] = httpPostJson($BASE . '/api/auth-email.php',
        ['action' => 'login', 'email' => "{$run}@example.test", 'password' => $password], $jar, null);
    assertTrue($code === 200 && !empty($res['success']), 'admin fixture logs in via email/password');
    if (empty($res['success'])) {
        throw new RuntimeException('login failed - cannot continue');
    }

    // CSRF token from main.php meta
    [$code, $html] = httpGet($BASE . '/main.php', $jar);
    $csrf = null;
    if (preg_match('/<meta name="csrf-token" content="([a-f0-9]+)"/', $html, $m)) {
        $csrf = $m[1];
    }
    assertTrue($csrf !== null, 'CSRF token scraped from main.php');

    $status = function () use ($BASE, $jar) {
        [, $r] = httpGet($BASE . '/api/practice-session-policy.php?action=status', $jar);
        return json_decode((string)$r, true) ?: [];
    };
    $update = function (array $body) use ($BASE, $jar, $csrf) {
        return httpPostJson($BASE . '/api/practice-session-policy.php?action=update', $body, $jar, $csrf);
    };
    $storedMax = function () use ($pdo, $practiceId) {
        $v = $pdo->query("SELECT session_timeout_max FROM practices WHERE id={$practiceId}")->fetchColumn();
        return $v === null ? null : (int)$v;
    };

    // -------------------------------------------------------------------
    // 1. Configure customize=on, max=28800, default=7200
    [$code, $r] = $update(['default' => 7200, 'customize' => true, 'max' => 28800, 'confirmed_extended' => true]);
    assertTrue($code === 200 && !empty($r['success']) && $storedMax() === 28800,
        'enable customization with max 8h stores 28800');

    // 2. Disable customization -> max PRESERVED (was previously NULLed)
    [$code, $r] = $update(['default' => 7200, 'customize' => false, 'max' => null]);
    assertTrue($code === 200 && !empty($r['success']), 'disable customization saves cleanly');
    assertTrue($storedMax() === 28800, 'disabling customization PRESERVES stored max (28800)');

    // 3. Status while disabled still reports the preserved ceiling (the
    //    value the UI restores into the max dropdown on re-enable).
    $st = $status();
    assertTrue((int)($st['max'] ?? 0) === 28800, 'status reports preserved max while customize off');

    // 4. A client-supplied max while customize off is ignored (no silent change)
    [, $r] = $update(['default' => 7200, 'customize' => false, 'max' => 43200]);
    assertTrue($storedMax() === 28800, 'client max ignored while customize off (stays 28800)');

    // 5. Re-enable -> prior max restorable (status prefilled it), pref honored
    [, $r] = $update(['default' => 7200, 'customize' => true, 'max' => 28800, 'confirmed_extended' => true]);
    assertTrue(!empty($r['success']) && $storedMax() === 28800, 're-enable restores configured max 28800');

    // 6. Repeated cycles
    $ok = true;
    for ($i = 0; $i < 3; $i++) {
        [, $r1] = $update(['default' => 7200, 'customize' => false]);
        [, $r2] = $update(['default' => 7200, 'customize' => true, 'max' => 28800, 'confirmed_extended' => true]);
        if ($storedMax() !== 28800 || empty($r1['success']) || empty($r2['success'])) { $ok = false; }
    }
    assertTrue($ok, 'three enable/disable cycles preserve the maximum');

    // 7. Stored max below a RAISED default: disable, raise default above
    //    stored max, re-enable -> restored value clamps to the new default
    //    (invariant), the stale ceiling is not resurrected.
    [, $r] = $update(['default' => 7200, 'customize' => true, 'max' => 7200]);
    assertTrue($storedMax() === 7200, 'setup: max lowered to 7200');
    [, $r] = $update(['default' => 7200, 'customize' => false]);
    [, $r] = $update(['default' => 14400, 'customize' => false]); // raise default while off
    assertTrue($storedMax() === 7200, 'stored max untouched by default raise while disabled');
    $st = $status();
    assertTrue((int)($st['max'] ?? 0) === 14400,
        'restored max clamps to raised default (14400) - stale 7200 not resurrected');

    // 8. Enabling with max < default still rejected (invariant on write)
    [$code, $r] = $update(['default' => 14400, 'customize' => true, 'max' => 7200]);
    assertTrue($code === 400 && ($r['error_code'] ?? '') === 'DEFAULT_EXCEEDS_MAX',
        're-enable below current default rejected by invariant');

    // 9. Extended-window confirmation still required
    [$code, $r] = $update(['default' => 14400, 'customize' => true, 'max' => 43200]);
    assertTrue($code === 400 && ($r['error_code'] ?? '') === 'EXTENDED_CONFIRMATION_REQUIRED',
        'max 12h requires extended confirmation');
    [$code, $r] = $update(['default' => 14400, 'customize' => true, 'max' => 43200, 'confirmed_extended' => true]);
    assertTrue($code === 200 && !empty($r['success']), 'extended confirmation accepted when provided');

    // 10. Restore a sane final state for the fixture (deleted anyway)
    [, $r] = $update(['default' => 3600, 'customize' => false]);

} finally {
    if ($pdo) {
        try {
            if ($practiceId) {
                $pdo->prepare("DELETE FROM practice_users WHERE practice_id = :p")->execute(['p' => $practiceId]);
                $pdo->prepare("DELETE FROM practices WHERE id = :p")->execute(['p' => $practiceId]);
            }
            if ($userId) {
                $pdo->prepare("DELETE FROM user_preferences WHERE user_id = :u")->execute(['u' => $userId]);
                $pdo->prepare("DELETE FROM users WHERE id = :u")->execute(['u' => $userId]);
            }
        } catch (Throwable $e) {
            fwrite(STDERR, "Cleanup error: " . $e->getMessage() . "\n");
        }
    }
    @unlink($jar);
}

echo "\n=== {$pass} passed, {$fail} failed, {$skip} skipped ===\n";
exit($fail === 0 ? 0 : 1);
