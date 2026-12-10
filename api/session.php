<?php
/**
 * Session management
 *
 * This file handles session timeout configuration and clears any legacy
 * remember-me authentication cookie a browser still presents - the "Remember
 * my email" checkbox only pre-fills the login form and never authenticates.
 * The actual session storage is configured in appConfig.php, which now uses the
 * shared PDO session handler instead of container-local files.
 */

// Session timeout configuration
$sessionTimeout = (int)(getenv('SESSION_TIMEOUT') ?: ($_ENV['SESSION_TIMEOUT'] ?? 3600));
$sessionTimeout = max(300, min(86400, $sessionTimeout)); // clamp between 5 min and 24 hours
$sessionWarningTime = (int)(getenv('SESSION_WARNING_TIME') ?: ($_ENV['SESSION_WARNING_TIME'] ?? 300));
$sessionWarningTime = max(60, min($sessionTimeout - 60, $sessionWarningTime)); // at least 60s, before timeout
// Absolute session ceiling (login-to-logout, regardless of activity). Finite
// and separate from the inactivity window so an extended inactivity policy
// can never produce an unbounded session. Default 24h; deployment-tunable.
$sessionAbsoluteLifetime = (int)(getenv('SESSION_ABSOLUTE_LIFETIME') ?: ($_ENV['SESSION_ABSOLUTE_LIFETIME'] ?? 86400));
$sessionAbsoluteLifetime = max(3600, min(604800, $sessionAbsoluteLifetime)); // clamp 1h - 7d
// The storage-layer expiry must outlive the LONGEST selectable inactivity
// window (12h) plus margin, not merely the deployment default: an idle user
// produces no session writes, so a too-short gc_maxlifetime silently deletes
// the row mid-window and logs them out early.
$sessionGcLifetime = max((int)($sessionTimeout * 1.5), 46800);

define('SESSION_TIMEOUT', $sessionTimeout);        // deployment inactivity default (60 minutes unless overridden)
define('SESSION_WARNING_TIME', $sessionWarningTime); // warning before timeout (default 5 minutes)
define('SESSION_ABSOLUTE_LIFETIME', $sessionAbsoluteLifetime); // finite absolute session cap
define('SESSION_GC_LIFETIME', $sessionGcLifetime);  // must exceed the max selectable inactivity window
define('UPLOAD_PING_WINDOW', $sessionTimeout);      // fallback only; enforcement uses getEffectiveSessionTimeout()

// Set GC lifetime before appConfig.php starts the session so the PDO handler picks it up
if (session_status() === PHP_SESSION_NONE) {
    ini_set('session.gc_maxlifetime', SESSION_GC_LIFETIME);
}

// Load app configuration and start the session with the shared PDO handler
require_once __DIR__ . '/appConfig.php';
require_once __DIR__ . '/session-policy.php';

// Legacy remember-me authentication cookies are no longer issued or accepted
// anywhere - "Remember my email" only pre-fills the login form. Clear the
// stale token cookie (and any selector-based DB row it references) as soon
// as a browser presents it, regardless of which page or endpoint was hit.
if (!empty($_COOKIE['remember_token'])) {
    require_once __DIR__ . '/unified-identity.php';
    if (function_exists('clearRememberMeCookie')) {
        clearRememberMeCookie();
    }
}

/**
 * Regenerates the session ID and updates last activity time
 */
function regenerateSession() {
    // Only regenerate if session is active
    if (session_status() !== PHP_SESSION_ACTIVE) {
        return;
    }
    
    // Regenerate session ID periodically
    if (!isset($_SESSION['last_regeneration']) ||
        $_SESSION['last_regeneration'] < time() - 300) {

        $oldId = session_id();

        // Update the regeneration timestamp first so it is included in the
        // new session row written by markRotated().
        $_SESSION['last_regeneration'] = time();

        // Use delete_old_session=false so the handler can manage a tightly
        // bounded 30-second rotation mapping. markRotated() makes the old id
        // expire immediately while keeping in-flight requests valid.
        @session_regenerate_id(false);

        $newId = session_id();
        if ($oldId !== $newId && $newId !== '') {
            $handler = $GLOBALS['pdoSessionHandler'] ?? null;
            if ($handler instanceof PdoSessionHandler) {
                $handler->markRotated($oldId, $newId);
            }
        }
    }
}

// Initialize or regenerate session
regenerateSession();

/**
 * Determine the authoritative inactivity reference timestamp for the session.
 * Uses the later of the server-recorded last_activity and the client-reported
 * last_user_action_at so that both full-page loads and JavaScript-tracked
 * genuine interactions keep the deadline accurate.
 *
 * @return int Unix timestamp, or 0 if neither value is set
 */
function getSessionInactivityReference() {
    $lastActivity = $_SESSION['last_activity'] ?? 0;
    $lastUserAction = $_SESSION['last_user_action_at'] ?? 0;
    return max($lastActivity, $lastUserAction);
}

/**
 * Fully expire a session due to inactivity: destroy the PHP session.
 * The remembered-email cookie (prefill only) is intentionally left alone -
 * it is not an authentication artifact and may remain across sign-outs.
 * Any legacy remember_token cookie was already cleared by the sweep above.
 */
function expireInactivitySession() {
    session_unset();
    session_destroy();
}

/**
 * The session's effective inactivity window, resolved per request from the
 * centralized policy (practice default -> member preference within the
 * practice maximum). Falls back to the deployment SESSION_TIMEOUT when no
 * user/practice context exists (pre-auth, pending 2FA, missing schema).
 */
function getEffectiveSessionTimeout() {
    $pdo = $GLOBALS['pdo'] ?? null;
    if (!$pdo instanceof PDO || empty($_SESSION['db_user_id'])) {
        return SESSION_TIMEOUT;
    }
    return SessionTimeoutPolicy::resolve(
        $pdo,
        (int)$_SESSION['db_user_id'],
        isset($_SESSION['current_practice_id']) ? (int)$_SESSION['current_practice_id'] : null
    );
}

/**
 * Absolute session age cap: login-to-logout regardless of activity.
 * @return int Seconds since the session was created
 */
function getSessionAbsoluteAge() {
    // Sessions predating the absolute-lifetime stamp are stamped lazily at
    // their first post-feature request so they are not force-expired en masse.
    // Anonymous sessions carry no stamp - the absolute cap only applies to
    // authenticated sessions.
    if (empty($_SESSION['db_user_id'])) {
        return 0;
    }
    if (empty($_SESSION['session_created_at'])) {
        $_SESSION['session_created_at'] = time();
    }
    return time() - (int)$_SESSION['session_created_at'];
}

/**
 * Check if session has timed out due to inactivity
 * @return bool True if session is still valid, false if timed out
 */
function checkSessionTimeout() {
    // session-status.php is the client-visible status endpoint and handles
    // its own timeout enforcement so it can return a JSON reason to the client.
    $currentScript = basename($_SERVER['SCRIPT_NAME'] ?? '');
    if ($currentScript === 'session-status.php') {
        return true;
    }

    // Finite absolute lifetime applies even to continuously-active sessions.
    if (getSessionAbsoluteAge() > SESSION_ABSOLUTE_LIFETIME) {
        expireInactivitySession();
        return false;
    }

    $lastReference = getSessionInactivityReference();
    if ($lastReference > 0) {
        $inactiveTime = time() - $lastReference;

        if ($inactiveTime > getEffectiveSessionTimeout()) {
            // Session has timed out - destroy it. The user must complete a
            // full credential login again; nothing restores access silently.
            expireInactivitySession();
            return false;
        }
    }

    return true;
}

/**
 * Get remaining session time in seconds
 * @return int Seconds remaining before timeout
 */
function getSessionTimeRemaining() {
    $lastReference = getSessionInactivityReference();
    $timeout = getEffectiveSessionTimeout();
    if ($lastReference <= 0) {
        $remaining = $timeout;
    } else {
        $remaining = max(0, $timeout - (time() - $lastReference));
    }
    // The absolute cap can expire an otherwise-active session sooner than
    // the inactivity window would.
    $absoluteRemaining = SESSION_ABSOLUTE_LIFETIME - getSessionAbsoluteAge();
    return max(0, min($remaining, $absoluteRemaining));
}

// Check for session timeout (only for logged-in users)
if (!empty($_SESSION['db_user_id']) && !checkSessionTimeout()) {
    // Session timed out - redirect to login if this is a page request (not API)
    $isApiRequest = strpos($_SERVER['REQUEST_URI'] ?? '', '/api/') !== false;
    if (!$isApiRequest) {
        $loginRedirect = '/login.php?timeout=1';
        if (!empty($_GET['notification_id'])) {
            $loginRedirect .= '&notification_id=' . urlencode($_GET['notification_id']);
        }
        header('Location: ' . $loginRedirect);
        exit;
    }
}

/**
 * Whether the current authenticated session predates an account-wide
 * revocation. Sessions are stamped with the user's session generation at
 * login ($_SESSION['auth_version']); revokeAllUserSessions() increments
 * users.session_version, so any session with an older stamp is invalid.
 * Sessions predating this feature carry no stamp and read as version 0 -
 * they stay valid until the user's first revocation event.
 */
function isUserSessionRevoked() {
    if (!function_exists('getUserSessionVersion')) {
        $unifiedIdentityPath = __DIR__ . '/unified-identity.php';
        if (file_exists($unifiedIdentityPath)) {
            require_once $unifiedIdentityPath;
        }
    }
    if (!function_exists('getUserSessionVersion')) {
        return false;
    }
    try {
        return (int)($_SESSION['auth_version'] ?? 0) < getUserSessionVersion((int)$_SESSION['db_user_id']);
    } catch (Throwable $e) {
        // A transient lookup failure must not log everyone out on a DB blip.
        // The version marker persists, so the next successful check still
        // enforces the revocation.
        error_log('[session] Session-version check failed: ' . $e->getMessage());
        return false;
    }
}

// Account-wide revocation check (only for logged-in users). Runs at the same
// centralized boundary as the inactivity timeout so a revoked session fails
// on its very next request - page, API, or practice switch - regardless of
// what the client still holds.
if (!empty($_SESSION['db_user_id']) && isUserSessionRevoked()) {
    // Reuse the inactivity path: destroys the session server-side, wiping
    // identity, practice context, pending-2FA state, and other
    // security-sensitive session data.
    expireInactivitySession();
    $isApiRequest = strpos($_SERVER['REQUEST_URI'] ?? '', '/api/') !== false;
    if (!$isApiRequest) {
        header('Location: /login.php?revoked=1');
        exit;
    }
    // API requests proceed with an empty session and hit their normal
    // unauthenticated (401) path - no PHI or partial protected data.
}

// Update inactivity timestamps, but only for genuine user activity.
// Background polling, analytics, status checks, and read-only API GETs must
// NOT refresh the deadline. Page loads and mutating requests (POST/PUT/DELETE)
// are genuine. The upload keepalive endpoint is also treated as genuine because
// the user is actively uploading.
$currentScript = basename($_SERVER['SCRIPT_NAME'] ?? '');
$scriptPath = $_SERVER['SCRIPT_NAME'] ?? '';
$passiveEndpoints = ['notifications.php', 'check-updates.php'];
$requestMethod = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
$isPassive = in_array($currentScript, $passiveEndpoints) && in_array($requestMethod, ['GET', 'HEAD']);
$isApiRead = strpos($scriptPath, '/api/') !== false && in_array($requestMethod, ['GET', 'HEAD']);
$isPageLoad = strpos($scriptPath, '/api/') === false && $requestMethod === 'GET';
$isMutating = in_array($requestMethod, ['POST', 'PUT', 'DELETE', 'PATCH']);

// session-status.php performs its own timeout enforcement and its own
// timestamp updates (for activity/extend), so it must not be updated here.
$isSelfHandled = ($currentScript === 'session-status.php');

if (!$isPassive && !$isSelfHandled) {
    if ($currentScript === 'ping.php') {
        // Long-running upload keepalive. Only renew when the browser recently
        // obtained an upload signed URL; otherwise this endpoint could be used
        // as an unconditional background keepalive. The validity window tracks
        // the user's effective inactivity timeout: uploads are never cut off
        // by a shorter deployment default, and abandoned upload pings still
        // lapse at the same deadline as any other activity.
        $lastUploadPing = $_SESSION['last_upload_ping'] ?? 0;
        if ($lastUploadPing > 0 && (time() - $lastUploadPing) <= getEffectiveSessionTimeout()) {
            $_SESSION['last_activity'] = time();
            $_SESSION['last_upload_ping'] = time(); // slide the window
        }
    } elseif ($isMutating) {
        // State-changing actions such as creating/updating a case,
        // marking a notification read, changing a setting, etc.
        $_SESSION['last_activity'] = time();
        $_SESSION['last_user_action_at'] = time();
    } elseif ($isPageLoad) {
        // Navigating to an authenticated page such as main.php or admin-practices.php
        $_SESSION['last_activity'] = time();
    }
    // API read GETs (e.g. list-cases, get-case, billing status) do NOT refresh
    // the inactivity timer. The user's click/scroll/touch that triggered the
    // request will be recorded by the JS activity ping instead.
}

// Record the authenticated user's most recently observed browser/OS for the
// internal Practice Admin tools. Session-throttled (see user-environment.php);
// failures are logged and swallowed so they never interrupt normal use.
if (!empty($_SESSION['db_user_id'])) {
    $pdo = $GLOBALS['pdo'] ?? null;
    if ($pdo instanceof PDO) {
        $envPath = __DIR__ . '/user-environment.php';
        if (file_exists($envPath)) {
            require_once $envPath;
        }
        if (function_exists('maybeRecordUserEnvironment')) {
            maybeRecordUserEnvironment($pdo, (int)$_SESSION['db_user_id']);
        }
    }
}

// ============================================
// REMEMBER-ME AUTO-LOGIN REMOVED
// Persistent login tokens are no longer issued or accepted. The "Remember my
// email" option stores only an email address for login-form prefill (see
// unified-identity.php), and any legacy remember_token cookie is rejected and
// cleared by the sweep at the top of this file.
// ============================================
