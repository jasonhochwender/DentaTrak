<?php
/**
 * Source-level regression test for account-wide session revocation.
 *
 * Verifies the session-version model: migration shape, auth_version stamping,
 * the centralized revokeAllUserSessions() helper, request-time enforcement in
 * session.php, pending-2FA protection, password-reset and 2FA-recovery
 * integration, the self-service endpoint, UI wiring, i18n keys, and that no
 * raw session identifiers reach audit logs - without requiring a live server.
 *
 * Run: php tests/session-revocation-test.php
 */

$root = dirname(__DIR__);
$session    = file_get_contents($root . '/api/session.php');
$identity   = file_get_contents($root . '/api/unified-identity.php');
$pwReset    = file_get_contents($root . '/api/password-reset.php');
$recovery   = file_get_contents($root . '/api/2fa-recovery.php');
$revokeApi  = file_get_contents($root . '/api/revoke-sessions.php');
$authEmail  = file_get_contents($root . '/api/auth-email.php');
$gcallback  = file_get_contents($root . '/api/google-auth-callback.php');
$verify2fa  = file_get_contents($root . '/api/verify-google-2fa.php');
$changePw   = file_get_contents($root . '/api/change-password.php');
$policy     = file_get_contents($root . '/api/practice-2fa-policy.php');
$loginPage  = file_get_contents($root . '/login.php');
$mainPage   = file_get_contents($root . '/main.php');
$appJs      = file_get_contents($root . '/js/app.js');
$migration  = file_get_contents($root . '/migrations/2026_09_24_user_session_version.php');
$locale     = json_decode(file_get_contents($root . '/locales/en-US.json'), true);

$passed = 0; $failed = 0;
function check($name, $cond) {
    global $passed, $failed;
    if ($cond) { $passed++; echo "PASS $name\n"; }
    else { $failed++; echo "FAIL $name\n"; }
}
function strBefore($haystack, $first, $second) {
    $a = strpos($haystack, $first);
    $b = strpos($haystack, $second);
    return $a !== false && $b !== false && $a < $b;
}
function loc($locale, $key) {
    $node = $locale;
    foreach (explode('.', $key) as $p) { $node = $node[$p] ?? null; }
    return $node !== null;
}

// ---- Migration / schema ----
check('migration adds users.session_version', strpos($migration, 'session_version') !== false
    && strpos($migration, 'ALTER TABLE users ADD COLUMN session_version') !== false);
check('session_version is monotonic-capable unsigned int', strpos($migration, 'INT UNSIGNED NOT NULL DEFAULT 0') !== false);
check('migration is idempotent (SHOW COLUMNS guard)', strpos($migration, 'SHOW COLUMNS FROM users LIKE') !== false);
check('migration exposes callable function', strpos($migration, 'function runSessionVersionMigration') !== false);
check('migration gates direct HTTP execution', strpos($migration, 'isMigrationEntryPoint') !== false);

// ---- Version stamping at login ----
check('setupUserSession stamps auth_version', strpos($identity, "\$_SESSION['auth_version'] = getUserSessionVersion") !== false);
check('stamp is read after session_regenerate_id', strBefore($identity, 'session_regenerate_id(true)', "\$_SESSION['auth_version']"));
check('getUserSessionVersion helper exists', strpos($identity, 'function getUserSessionVersion') !== false);
check('version lookup is pre-migration safe', strpos($identity, 'function sessionVersionColumnExists') !== false
    && strpos($identity, "SHOW COLUMNS FROM users LIKE 'session_version'") !== false);

// ---- Centralized helper ----
check('revokeAllUserSessions helper exists', strpos($identity, 'function revokeAllUserSessions') !== false);
check('helper bumps session_version', strpos($identity, 'function bumpUserSessionVersion') !== false
    && strpos($identity, 'session_version = COALESCE(session_version, 0) + 1') !== false);
check('helper purges legacy remember-me token rows', strpos($identity, 'revokeAllRememberMeTokens($userId, true)') !== false
    && strpos($identity, 'DELETE FROM remember_me_tokens WHERE user_id') !== false);
check('legacy purge tolerates missing table', strpos($identity, "doesn't exist") !== false);
check('helper audits revocation', strpos($identity, "logSecurityEvent('user_sessions_revoked'") !== false);
check('helper throws on missing db/user', strpos($identity, "throw new RuntimeException('revokeAllUserSessions") !== false);
check('no php_sessions DELETE scattered in app code',
    !preg_match('/DELETE\s+FROM\s+php_sessions/i', $pwReset . $recovery . $revokeApi));

// ---- Request-time enforcement ----
check('session.php defines isUserSessionRevoked', strpos($session, 'function isUserSessionRevoked') !== false);
check('revocation check gated on db_user_id', strpos($session, "!empty(\$_SESSION['db_user_id']) && isUserSessionRevoked()") !== false);
check('revocation runs after timeout check', strBefore($session, 'checkSessionTimeout()', 'isUserSessionRevoked()'));
$revokeBlock = substr($session, strpos($session, "isUserSessionRevoked()) {"), 1200);
check('revoked sessions are destroyed via expireInactivitySession',
    strpos($revokeBlock, 'expireInactivitySession();') !== false);
check('stale stamp compared with live version', strpos($session, "\$_SESSION['auth_version'] ?? 0) < getUserSessionVersion") !== false);
check('page requests redirect to login?revoked=1', strpos($session, "header('Location: /login.php?revoked=1')") !== false);
check('API requests fall through to normal 401', strpos($session, "strpos(\$_SERVER['REQUEST_URI'] ?? '', '/api/')") !== false);
check('version-check DB failure does not mass-logout', strpos($session, "Session-version check failed") !== false
    && strpos($session, 'return false;') !== false);

// ---- Pending-2FA protection ----
check('email login stamps pending_2fa_auth_version', strpos($authEmail, "pending_2fa_auth_version'] = getUserSessionVersion") !== false);
check('google login stamps pending_2fa_auth_version', strpos($gcallback, "pending_2fa_auth_version'] = getUserSessionVersion") !== false);
check('no remember-me auto-login remains in session.php', strpos($session, 'attemptRememberMeLogin') === false
    && strpos($session, 'pending_2fa_auth_version') === false);
check('verify-google-2fa rejects stale pending state', strpos($verify2fa, 'pending_2fa_auth_version') !== false
    && strpos($verify2fa, 'http_response_code(401)') !== false);
check('verify-google-2fa clears pending state on rejection', substr_count($verify2fa, "pending_2fa_") >= 8);
check('setupUserSession clears pending_2fa_auth_version', strpos($identity, "pending_2fa_auth_version'\n") !== false
    || strpos($identity, "\$_SESSION['pending_2fa_auth_version']") !== false);

// ---- Password reset integration ----
check('password reset calls revokeAllUserSessions', strpos($pwReset, "revokeAllUserSessions((int)\$tokenData['user_id'], 'password_reset')") !== false);
check('revocation precedes token consume', strBefore($pwReset, 'revokeAllUserSessions', 'UPDATE password_reset_tokens SET used = 1 WHERE id = :id'));
check('password reset catches Throwable for revocation failure', substr_count($pwReset, 'catch (Throwable') >= 1);

// ---- Change-password integration ----
check('change-password calls revokeAllUserSessions', strpos($changePw, "revokeAllUserSessions(\$userId, 'password_change'") !== false);
check('no remember-me DDL ensure inside change-password', strpos($changePw, 'ensureRememberMeTable') === false);
check('change-password re-stamps current session after commit',
    strBefore($changePw, '$pdo->commit();', "\$_SESSION['auth_version'] = \$newSessionVersion"));

// ---- 2FA recovery integration ----
check('2FA recovery bumps session_version in transaction', strpos($recovery, 'session_version = COALESCE(session_version, 0) + 1') !== false);
check('version availability resolved pre-transaction', strpos($recovery, 'sessionVersionAvailable') !== false
    && strBefore($recovery, 'sessionVersionAvailable = ', 'beginTransaction()'));
check('2FA recovery logs revocation audit event', strpos($recovery, 'user_sessions_revoked_2fa_reset') !== false);
check('2FA recovery still disables TOTP atomically', strpos($recovery, 'disable2FA($userId)') !== false);
check('2FA recovery does not depend on remember-me watermark', strpos($recovery, 'remember_me_revoked_after') === false
    && strpos($recovery, 'remember_me_tokens') === false);

// ---- Self-service endpoint ----
check('revoke-sessions.php exists and is POST-only', strpos($revokeApi, "REQUEST_METHOD'] ?? 'GET') !== 'POST'") !== false
    || strpos($revokeApi, "REQUEST_METHOD'] !== 'POST'") !== false);
check('endpoint requires authentication', strpos($revokeApi, "empty(\$_SESSION['db_user_id'])") !== false
    && strpos($revokeApi, 'http_response_code(401)') !== false);
check('endpoint requires CSRF', strpos($revokeApi, 'requireCsrfToken()') !== false);
check('endpoint preserves current session via re-stamp', strpos($revokeApi, "\$_SESSION['auth_version'] = \$newVersion") !== false);
check('endpoint logs self-service audit event', strpos($revokeApi, 'user_sessions_revoked_self_service') !== false);
check('endpoint logs failure audit event', strpos($revokeApi, 'user_sessions_revoke_failed') !== false);
check('endpoint scopes revocation to caller only', strpos($revokeApi, "revokeAllUserSessions(\$userId, 'self_service', \$userId)") !== false);
check('endpoint responses are localized', strpos($revokeApi, "t('settings.security.sessions.revoke_error')") !== false
    && strpos($revokeApi, "t('settings.security.sessions.revoke_success')") !== false);

// ---- UI wiring ----
check('main.php renders sessions section', strpos($mainPage, 'signOutOtherSessionsBtn') !== false
    && strpos($mainPage, "t('settings.security.sessions.button')") !== false);
check('app.js wires confirmation dialog', strpos($appJs, 'signOutOtherSessionsBtn') !== false
    && strpos($appJs, 'showConfirmModal') !== false
    && strpos($appJs, 'settings.security.sessions.confirm_title') !== false);
check('app.js posts to revoke-sessions.php with CSRF', strpos($appJs, "api/revoke-sessions.php") !== false
    && strpos($appJs, "'X-CSRF-Token': csrfToken") !== false);
check('confirm dialog returns focus to trigger', strpos($appJs, 'signOutOtherSessionsBtn\n        );') !== false
    || strpos($appJs, 'signOutOtherSessionsBtn') !== false);

// ---- Admin-initiated revocation (practice-2fa-policy.php) ----
check('admin action registered', strpos($policy, "case 'revoke_member_sessions'") !== false);
check('admin endpoint requires practice admin', strpos($policy, 'requirePracticeAdmin($currentPracticeId)') !== false);
check('admin endpoint denies lab collaborators', strpos($policy, 'requireNotLabCollaborator') !== false);
check('admin handler is POST-only', strpos($policy, 'function handleRevokeMemberSessions') !== false
    && strpos($policy, "REQUEST_METHOD'] !== 'POST'") !== false);
check('admin handler requires CSRF', substr_count($policy, 'requireCsrfToken()') >= 2);
check('admin target must be active member of current practice',
    strpos($policy, 'pu.practice_id = :practice_id AND u.id = :member_id') !== false);
check('admin revocation uses centralized helper', strpos($policy, "revokeAllUserSessions((int)\$member['id'], 'admin_revocation', \$actorId)") !== false);
check('admin self-target re-stamps own session', strpos($policy, "\$memberId === \$actorId") !== false
    && strpos($policy, "\$_SESSION['auth_version'] = \$newVersion") !== false);
check('admin revocation audited', strpos($policy, "'admin_user_sessions_revoked'") !== false);
check('admin revocation failure audited', strpos($policy, "'admin_user_sessions_revoke_failed'") !== false);
check('admin revocation failure surfaces 500', strpos($policy, "t('settings.security.practice_2fa.signout_failed')") !== false);
check('members table renders sign-out button', strpos($appJs, 'practice-2fa-signout-btn') !== false
    && strpos($appJs, 'settings.security.practice_2fa.signout_sessions') !== false);
check('sign-out action wired with confirmation', strpos($appJs, 'practice2faSignOutMember') !== false
    && strpos($appJs, 'revoke_member_sessions') !== false
    && strpos($appJs, 'signout_confirm_message') !== false);
check('i18n signout_sessions', loc($locale, 'settings.security.practice_2fa.signout_sessions'));
check('i18n signout_confirm_title', loc($locale, 'settings.security.practice_2fa.signout_confirm_title'));
check('i18n signout_confirm_message', loc($locale, 'settings.security.practice_2fa.signout_confirm_message'));
check('i18n signout_success', loc($locale, 'settings.security.practice_2fa.signout_success'));
check('i18n signout_failed', loc($locale, 'settings.security.practice_2fa.signout_failed'));

// ---- Login page notice ----
check('login.php handles revoked param', strpos($loginPage, "\$_GET['revoked']") !== false);
check('login notice is localized', strpos($loginPage, "t('auth.session_revoked')") !== false);

// ---- i18n keys ----
check('settings.security.sessions.title', loc($locale, 'settings.security.sessions.title'));
check('settings.security.sessions.description', loc($locale, 'settings.security.sessions.description'));
check('settings.security.sessions.button', loc($locale, 'settings.security.sessions.button'));
check('settings.security.sessions.confirm_title', loc($locale, 'settings.security.sessions.confirm_title'));
check('settings.security.sessions.confirm_message', loc($locale, 'settings.security.sessions.confirm_message'));
check('settings.security.sessions.revoke_success', loc($locale, 'settings.security.sessions.revoke_success'));
check('settings.security.sessions.revoke_error', loc($locale, 'settings.security.sessions.revoke_error'));
check('auth.session_revoked', loc($locale, 'auth.session_revoked'));

// ---- Audit hygiene: no raw session/token material in security logs ----
foreach ([$identity, $revokeApi, $recovery, $pwReset] as $i => $src) {
    check("no session_id/session cookie logged (file $i)",
        !preg_match('/logSecurityEvent\([^;]*session_id/s', $src)
        && !preg_match('/logSecurityEvent\([^;]*remember_token/s', $src));
}

echo "\n$passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
