<?php
/**
 * Configurable session inactivity timeout policy tests.
 *
 * Covers:
 *  - migration idempotency (columns added once, safe re-run)
 *  - deployment baseline when nothing is configured
 *  - every supported timeout option
 *  - member preference persistence (per-user column, follows the user)
 *  - practice customization disabled -> member pref ignored
 *  - practice maximum enforcement (pref clamped)
 *  - policy changes apply on the next request (cache is per-request)
 *  - multi-practice: stricter policy wins on switch, wider never bypasses
 *  - invalid stored values fall back safely
 *  - allowedUserOptions reflects customization + maximum
 *  - locale keys exist in every supported locale
 *
 * Run: php tests/session-timeout-policy-test.php
 */

if (PHP_SAPI !== 'cli') {
    exit;
}

require_once __DIR__ . '/../api/appConfig.php';
require_once __DIR__ . '/../api/session.php';
require_once __DIR__ . '/../api/session-policy.php';

$environment = $appConfig['current_environment'] ?? $appConfig['environment'] ?? 'production';
if ($environment === 'production') {
    fwrite(STDERR, "Refusing to run session-timeout-policy-test.php in production.\n");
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
    if ($condition) { $pass++; echo "PASS: {$message}\n"; }
    else { $fail++; echo "FAIL: {$message}\n"; }
}

$run = 'sesspol-' . substr(bin2hex(random_bytes(4)), 0, 8);
$userId = null;
$practiceId = null;
$practiceId2 = null;

try {
    // --- Migration: idempotent -----------------------------------------
    $mig = shell_exec('php ' . escapeshellarg(__DIR__ . '/../migrations/2026_12_09_session_timeout_policy.php') . ' 2>&1');
    assertTrue(strpos($mig, 'columns verified') !== false, 'migration runs cleanly (first pass)');
    $mig2 = shell_exec('php ' . escapeshellarg(__DIR__ . '/../migrations/2026_12_09_session_timeout_policy.php') . ' 2>&1');
    assertTrue(strpos($mig2, 'columns verified') !== false, 'migration re-run is a no-op (idempotent)');

    foreach (['session_timeout_pref' => 'users', 'session_timeout_default' => 'practices',
              'session_timeout_customize' => 'practices', 'session_timeout_max' => 'practices'] as $col => $tbl) {
        $c = $pdo->query("SHOW COLUMNS FROM `{$tbl}` LIKE '{$col}'");
        assertTrue($c && $c->rowCount() > 0, "column {$tbl}.{$col} exists");
    }

    // --- Fixtures --------------------------------------------------------
    $pdo->prepare("INSERT INTO users (email, password_hash, auth_method, first_name, last_name, role, is_active, email_verified, created_at)
                   VALUES (:e, '', 'email', 'Sess', 'Pol', 'user', 1, 1, NOW())")
        ->execute(['e' => "{$run}@example.test"]);
    $userId = (int)$pdo->lastInsertId();

    $pdo->prepare("INSERT INTO practices (practice_id, practice_name, created_by, is_active, created_at)
                   VALUES (UUID(), :n, :cb, 1, NOW())")
        ->execute(['n' => "SessPol {$run}", 'cb' => $userId]);
    $practiceId = (int)$pdo->lastInsertId();

    $pdo->prepare("INSERT INTO practices (practice_id, practice_name, created_by, is_active, created_at)
                   VALUES (UUID(), :n, :cb, 1, NOW())")
        ->execute(['n' => "SessPolStrict {$run}", 'cb' => $userId]);
    $practiceId2 = (int)$pdo->lastInsertId();

    // --- Baseline: nothing configured -----------------------------------
    SessionTimeoutPolicy::resetCache();
    assertTrue(SessionTimeoutPolicy::resolve($pdo, $userId, $practiceId) === 3600,
        'unconfigured practice resolves deployment default (3600)');
    assertTrue(SessionTimeoutPolicy::userPreference($pdo, $userId) === null,
        'new user has no preference -> NULL (inherits practice default)');

    // --- Practice default, customization disabled -------------------------
    $pdo->prepare("UPDATE practices SET session_timeout_default = 7200 WHERE id = :p")
        ->execute(['p' => $practiceId]);
    SessionTimeoutPolicy::resetCache();
    assertTrue(SessionTimeoutPolicy::resolve($pdo, $userId, $practiceId) === 7200,
        'practice default 2h applies when customization disabled');

    // --- Every supported option ------------------------------------------
    foreach ([1800, 3600, 7200, 14400, 28800, 43200] as $opt) {
        assertTrue(SessionTimeoutPolicy::isValidOption($opt), "option {$opt}s is a supported option");
    }
    assertTrue(!SessionTimeoutPolicy::isValidOption(999), 'arbitrary value rejected by isValidOption');
    assertTrue(!SessionTimeoutPolicy::isValidOption(0), 'zero rejected by isValidOption');

    // --- Member preference persisted but ignored while locked --------------
    $pdo->prepare("UPDATE users SET session_timeout_pref = 28800 WHERE id = :u")
        ->execute(['u' => $userId]);
    SessionTimeoutPolicy::resetCache();
    assertTrue(SessionTimeoutPolicy::resolve($pdo, $userId, $practiceId) === 7200,
        'customization disabled: member pref 8h ignored, practice default 2h wins');
    assertTrue(SessionTimeoutPolicy::allowedUserOptions($pdo, $practiceId) === [],
        'customization disabled: no member options offered');

    // --- Customization enabled, within max --------------------------------
    $pdo->prepare("UPDATE practices SET session_timeout_customize = 1, session_timeout_max = 43200 WHERE id = :p")
        ->execute(['p' => $practiceId]);
    SessionTimeoutPolicy::resetCache();
    assertTrue(SessionTimeoutPolicy::resolve($pdo, $userId, $practiceId) === 28800,
        'customization on, max 12h: member pref 8h honored');

    // --- Customization enabled, pref above max -> clamped -------------------
    $pdo->prepare("UPDATE practices SET session_timeout_max = 14400 WHERE id = :p")
        ->execute(['p' => $practiceId]);
    SessionTimeoutPolicy::resetCache();
    assertTrue(SessionTimeoutPolicy::resolve($pdo, $userId, $practiceId) === 14400,
        'customization on, max 4h: member pref 8h clamped to 4h');

    $allowed = SessionTimeoutPolicy::allowedUserOptions($pdo, $practiceId);
    assertTrue($allowed === [1800, 3600, 7200, 14400],
        'allowedUserOptions filtered to options within the maximum');

    // --- Policy change mid-session: next request reflects it ---------------
    $pdo->prepare("UPDATE practices SET session_timeout_customize = 0 WHERE id = :p")
        ->execute(['p' => $practiceId]);
    SessionTimeoutPolicy::resetCache(); // simulates the next request's fresh cache
    assertTrue(SessionTimeoutPolicy::resolve($pdo, $userId, $practiceId) === 7200,
        'policy tightening applies immediately on the next request');

    // Disabling customization preserves the stored pref.
    $prefStill = $pdo->prepare("SELECT session_timeout_pref FROM users WHERE id = :u");
    $prefStill->execute(['u' => $userId]);
    assertTrue((int)$prefStill->fetchColumn() === 28800,
        'disabling customization preserves the saved member preference');

    // --- Multi-practice: stricter policy on switch --------------------------
    $pdo->prepare("UPDATE practices SET session_timeout_default = 1800 WHERE id = :p")
        ->execute(['p' => $practiceId2]);
    SessionTimeoutPolicy::resetCache();
    assertTrue(SessionTimeoutPolicy::resolve($pdo, $userId, $practiceId) === 7200,
        'practice A resolves its own 2h policy');
    assertTrue(SessionTimeoutPolicy::resolve($pdo, $userId, $practiceId2) === 1800,
        'switching to stricter practice B yields 30m - wider policy never leaks across');

    // --- Invalid stored values ---------------------------------------------
    $pdo->prepare("UPDATE practices SET session_timeout_default = 99999 WHERE id = :p")
        ->execute(['p' => $practiceId2]);
    SessionTimeoutPolicy::resetCache();
    assertTrue(SessionTimeoutPolicy::resolve($pdo, $userId, $practiceId2) === 3600,
        'invalid practice default falls back to deployment default');

    $pdo->prepare("UPDATE practices SET session_timeout_default = 7200, session_timeout_customize = 1, session_timeout_max = NULL WHERE id = :p")
        ->execute(['p' => $practiceId2]);
    SessionTimeoutPolicy::resetCache();
    assertTrue(SessionTimeoutPolicy::resolve($pdo, $userId, $practiceId2) === 7200,
        'NULL maximum caps member pref at the practice default');

    $pdo->prepare("UPDATE users SET session_timeout_pref = 99999 WHERE id = :u")
        ->execute(['u' => $userId]);
    SessionTimeoutPolicy::resetCache();
    assertTrue(SessionTimeoutPolicy::userPreference($pdo, $userId) === null,
        'invalid member preference treated as unset (practice default)');

    // --- Null/anonymous context ---------------------------------------------
    SessionTimeoutPolicy::resetCache();
    assertTrue(SessionTimeoutPolicy::resolve($pdo, null, null) === 3600,
        'anonymous request resolves deployment default');

    // --- Locale keys ---------------------------------------------------------
    $localeOk = true;
    foreach (glob(__DIR__ . '/../locales/*.json') as $f) {
        $d = json_decode(file_get_contents($f), true);
        $sec = $d['settings']['security'] ?? [];
        if (!isset($sec['session_timeout'], $sec['practice_session_policy'], $d['session']['time_remaining_announce'])) {
            $localeOk = false;
            fwrite(STDERR, "Missing keys in " . basename($f) . "\n");
        }
    }
    assertTrue($localeOk, 'session timeout keys present in every locale');

} finally {
    if ($pdo) {
        try {
            foreach ([$practiceId, $practiceId2] as $pid) {
                if ($pid) {
                    $pdo->prepare("DELETE FROM practice_users WHERE practice_id = :p")->execute(['p' => $pid]);
                    $pdo->prepare("DELETE FROM practices WHERE id = :p")->execute(['p' => $pid]);
                }
            }
            if ($userId) {
                $pdo->prepare("DELETE FROM user_preferences WHERE user_id = :u")->execute(['u' => $userId]);
                $pdo->prepare("DELETE FROM users WHERE id = :u")->execute(['u' => $userId]);
            }
        } catch (Throwable $e) {
            fwrite(STDERR, "Cleanup error: " . $e->getMessage() . "\n");
        }
    }
}

echo "\n=== {$pass} passed, {$fail} failed ===\n";
exit($fail === 0 ? 0 : 1);
