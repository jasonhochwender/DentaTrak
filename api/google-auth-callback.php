<?php
/**
 * Google OAuth 2.0 Login Callback Handler
 * 
 * This file handles the callback from Google's OAuth 2.0 flow for LOGIN ONLY.
 * This uses only openid, email, profile scopes - NO Drive access.
 * Drive authorization is handled separately via google-drive-callback.php.
 */

// Disable error display in production
ini_set('display_errors', 0);
// Only log real errors, not notices or warnings
error_reporting(E_ERROR | E_PARSE);

// Include configuration first (it handles session start)
require_once __DIR__ . '/appConfig.php';
require_once __DIR__ . '/user-manager.php';
require_once __DIR__ . '/redirect-uris.php';
require_once __DIR__ . '/unified-identity.php';
require_once __DIR__ . '/totp.php';

// Simple log function that only logs actual errors
function logMsg($message, $isError = false) {
    if ($isError) {
        error_log('[AUTH-CALLBACK] ERROR: ' . $message);
    }
}

// Log the start of process (disabled to avoid noisy logs)
// logMsg('Auth callback started. Session ID: ' . session_id());

// Check for required parameters
// ---- one-time Gmail-send admin setup (state-gated; login untouched) ----
if (isset($_GET['state']) && str_starts_with($_GET['state'], 'gmail_setup_')) {
    $nonce = substr($_GET['state'], strlen('gmail_setup_'));
    $nf = sys_get_temp_dir() . '/gmail_setup_nonce';
    $expect = @file_get_contents($nf);
    if (!$expect || !hash_equals(trim($expect), $nonce) || empty($_GET['code'])) {
        http_response_code(403); exit('invalid setup state');
    }
    @unlink($nf);
    $tok = json_decode(file_get_contents('https://oauth2.googleapis.com/token', false,
        stream_context_create(['http' => ['method' => 'POST', 'header' => 'Content-Type: application/x-www-form-urlencoded',
        'content' => http_build_query([
            'code' => $_GET['code'],
            'client_id' => $appConfig['google_client_id'],
            'client_secret' => $appConfig['google_client_secret'],
            'redirect_uri' => rtrim($appConfig['baseUrl'], '/') . '/api/google-auth-callback.php',
            'grant_type' => 'authorization_code'])]])) ?: '{}', true);
    $rt  = $tok['refresh_token'] ?? null;
    $idt = $tok['id_token'] ?? '';
    $claim = $idt ? json_decode(base64_decode(strtr(explode('.', $idt)[1] ?? '', '-_', '+/')), true) : null;
    $granted = strtolower((string)($claim['email'] ?? ''));
    $sessEmail = strtolower((string)($_SESSION['user_email'] ?? ''));
    if (!$rt) { http_response_code(502); exit('no refresh token - re-run the setup link'); }
    if ($granted === '' || $granted !== $sessEmail) {
        http_response_code(403);
        exit('wrong account: authorized ' . htmlspecialchars($granted ?: 'unknown') . '; expected your DentaTrak account');
    }
    $meta = json_decode(file_get_contents(
        'http://metadata.google.internal/computeMetadata/v1/instance/service-accounts/default/token',
        false, stream_context_create(['http' => ['header' => 'Metadata-Flavor: Google']])), true);
    $smUrl = 'https://secretmanager.googleapis.com/v1/projects/dtk-prod-core/secrets/dtk-prod-gmail-refresh-token:addVersion';
    $r = file_get_contents($smUrl, false, stream_context_create(['http' => [
        'method' => 'POST',
        'header' => 'Authorization: Bearer ' . ($meta['access_token'] ?? '') . "\r\nContent-Type: application/json",
        'content' => json_encode(['payload' => ['data' => base64_encode($rt)]]),
        'ignore_errors' => true]]));
    echo strpos((string)$r, '"name"') !== false
        ? '<h1>Gmail authorized</h1><p>Refresh token stored for ' . htmlspecialchars($granted) . '. This tab can be closed.</p>'
        : '<h1>Secret write failed</h1><p>' . htmlspecialchars(substr((string)$r, 0, 200)) . '</p>';
    exit;
}
// ---- end gmail setup branch ----
$code = $_GET['code'] ?? null;
if (!$code) {
    logMsg('No authorization code received', true);
    header('Location: ../login.php?error=no_code');
    exit;
}

// Exchange code for token
// logMsg('Exchanging code for token');
$tokenUrl = 'https://oauth2.googleapis.com/token';
$tokenParams = [
    'code'          => $code,
    'client_id'     => $appConfig['google_client_id'],
    'client_secret' => $appConfig['google_client_secret'],
    // Use the redirect URI from our central configuration
    // This ensures it matches what's in Google Cloud Console
    'redirect_uri'  => $redirectUri,
    'grant_type'    => 'authorization_code'
];

$ch = curl_init();
curl_setopt($ch, CURLOPT_URL, $tokenUrl);
curl_setopt($ch, CURLOPT_POST, true);
curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($tokenParams));
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
// LOCAL DEVELOPMENT ONLY: disable SSL verification to avoid missing/invalid cacert.pem issues
// Do NOT use this in production; instead configure a valid CA bundle in php.ini (curl.cainfo)
curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 0);

$response = curl_exec($ch);
$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
$curlError = curl_error($ch);

// Log HTTP code and raw response for debugging (only on error to keep logs clean)
if ($curlError || $httpCode < 200 || $httpCode >= 300) {
    logMsg('Token HTTP code: ' . $httpCode);
    if ($curlError) {
        logMsg('cURL error during token exchange: ' . $curlError);
    }
    logMsg('Token raw response: ' . $response);
}

// Parse token response
$tokenData = json_decode($response, true);
if (!$tokenData || isset($tokenData['error'])) {
    $error = isset($tokenData['error']) ? $tokenData['error'] : 'token_exchange_failed';
    logMsg('Token error: ' . $error);
    // If Google provided more details, log them too
    if (isset($tokenData['error_description'])) {
        logMsg('Token error description: ' . $tokenData['error_description']);
    }
    header('Location: ../login.php?error=' . urlencode($error));
    exit;
}

// Get access token
$accessToken = $tokenData['access_token'];

// Store LOGIN token for user info retrieval
$_SESSION['google_login_token'] = $tokenData;

// Also store as Drive token since we now request Drive scope during login
// This allows users to use Drive backup without a separate authorization step
$_SESSION['google_drive_token'] = $tokenData;
if (isset($tokenData['refresh_token'])) {
    $_SESSION['google_drive_refresh_token'] = $tokenData['refresh_token'];
}
$_SESSION['google_drive_connected'] = true;

// Get user info
$userInfoUrl = 'https://www.googleapis.com/oauth2/v3/userinfo';
$ch = curl_init();
curl_setopt($ch, CURLOPT_URL, $userInfoUrl);
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_HTTPHEADER, ['Authorization: Bearer ' . $accessToken]);
// LOCAL DEVELOPMENT ONLY: disable SSL verification for this call as well
curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 0);

$userInfoResponse = curl_exec($ch);

// Parse user info
$userInfo = json_decode($userInfoResponse, true);
if (!$userInfo || isset($userInfo['error'])) {
    $error = isset($userInfo['error']) ? $userInfo['error'] : 'user_info_failed';
    logMsg('User info error: ' . $error);
    header('Location: ../login.php?error=' . urlencode($error));
    exit;
}

// Normalize the profile picture URL
$pictureUrl = $userInfo['picture'] ?? '';
if (!empty($pictureUrl)) {
    // If Google ever returns an http URL, upgrade it to https to avoid mixed-content issues
    if (strpos($pictureUrl, 'http://') === 0) {
        $pictureUrl = 'https://' . substr($pictureUrl, 7);
    }
}
// logMsg('User info picture URL: ' . ($pictureUrl ?: '[none]'));

// Prepare user data for unified identity system
$googleData = [
    'sub'     => $userInfo['sub'] ?? '',
    'id'      => $userInfo['sub'] ?? '',
    'name'    => $userInfo['name'] ?? '',
    'email'   => $userInfo['email'] ?? '',
    'picture' => $pictureUrl
];

// Use unified identity system to authenticate/create user
// This ensures no duplicate users are created and properly links auth methods
$authResult = authenticateWithGoogle($googleData);

if (!$authResult['success']) {
    logMsg('Unified identity auth failed: ' . ($authResult['message'] ?? 'Unknown error'), true);
    header('Location: ../index.php?error=' . urlencode($authResult['message'] ?? 'auth_failed'));
    exit;
}

$dbUser = $authResult['user'];
$isNewUser = $authResult['is_new_user'] ?? false;

// ============================================
// TWO-FACTOR AUTHENTICATION CHECK
// Security: If 2FA is enabled, redirect to 2FA verification page
// ============================================
try {
    $twoFAStatus = get2FAStatus($dbUser['id']);
} catch (Exception $e) {
    $twoFAStatus = ['enabled' => false];
}

if ($twoFAStatus['enabled']) {
    // Store pending 2FA data in session
    $_SESSION['pending_2fa_user_id'] = $dbUser['id'];
    $_SESSION['pending_2fa_auth_method'] = 'google';
    $_SESSION['pending_2fa_user_data'] = [
        'id'      => $dbUser['google_id'] ?? '',
        'name'    => trim(($dbUser['first_name'] ?? '') . ' ' . ($dbUser['last_name'] ?? '')),
        'email'   => $dbUser['email'] ?? '',
        'picture' => $dbUser['profile_picture'] ?? $pictureUrl
    ];
    $_SESSION['pending_2fa_db_user'] = $dbUser;
    $_SESSION['pending_2fa_timestamp'] = time();
    // Session generation at pending creation - a revocation after this
    // point must not let this challenge mint a valid session.
    $_SESSION['pending_2fa_auth_version'] = getUserSessionVersion($dbUser['id']);

    // A lost-authenticator recovery in progress returns to the reset page:
    // this fresh Google sign-in IS the identity proof for Google-only
    // accounts (the token alone is never sufficient).
    if (!empty($_SESSION['2fa_recovery_token'])) {
        header('Location: ../2fa-reset.php?token=' . urlencode($_SESSION['2fa_recovery_token']));
        exit;
    }

    // Redirect to login page with 2FA flag
    header('Location: ../login.php?require_2fa=google');
    exit;
}

// Store user data in session (for backward compatibility)
$_SESSION['user'] = [
    'id'      => $dbUser['google_id'] ?? '',
    'name'    => trim(($dbUser['first_name'] ?? '') . ' ' . ($dbUser['last_name'] ?? '')),
    'email'   => $dbUser['email'] ?? '',
    'picture' => $dbUser['profile_picture'] ?? $pictureUrl
];

// Set up unified session
setupUserSession($dbUser, 'google');

// Session already set up by setupUserSession(), but keep backward-compatible fields
$_SESSION['db_user_id'] = $dbUser['id'];
$_SESSION['user_role'] = $dbUser['role'];

// Set first login flag if this is a new user
if ($isNewUser) {
    $_SESSION['first_login'] = true;
    $_SESSION['analytics_signup_method'] = 'google';
}

// Record the login activity
logUserActivity($dbUser['id'], 'login', 'User logged in via Google OAuth');

// Create a session record
createSessionRecord($dbUser['id'], session_id());

// Get user preferences and store in session
$preferences = getUserPreferences($dbUser['id']);
if ($preferences) {
    $_SESSION['user_preferences'] = $preferences;
} else {
    $preferences = [];
}

// Check if user needs to select a practice
try {
    // First check if the practice_users table exists
    $tableExists = false;
    try {
        $stmt = $pdo->query("SHOW TABLES LIKE 'practice_users'");
        $tableExists = $stmt->rowCount() > 0;
    } catch (PDOException $e) {
        logMsg("Error checking for practice_users table: " . $e->getMessage());
        $tableExists = false;
    }
    
    if (!$tableExists) {
        // Tables don't exist yet, set first-time flag
        $_SESSION['needs_practice_setup'] = true;
        $_SESSION['first_time_login'] = true;
        logMsg("Practice tables don't exist yet. User will be sent to setup page.");
    } else {
        // Resolve which practice (if any) to auto-select, or whether the
        // user needs to be sent to the existing practice chooser. Single
        // source of truth shared with the email/password login path -
        // see resolveLoginPracticeSelection() in user-manager.php.
        $practiceSelection = resolveLoginPracticeSelection($dbUser['id']);
        logMsg("Practice selection resolved: count={$practiceSelection['practice_count']}, "
            . "selected={$practiceSelection['selected_practice_id']}, "
            . "needs_selection=" . ($practiceSelection['needs_practice_selection'] ? '1' : '0'));
    }
} catch (PDOException $e) {
    logMsg("Error checking practice status: " . $e->getMessage());
    // Default to practice setup if we can't determine status
    $_SESSION['needs_practice_setup'] = true;
}

logMsg('User data saved to database: ID=' . $dbUser['id'] . ', Role=' . $dbUser['role']);

// Clear email login preference cookie when signing in with Google
// This ensures the email sign-in section doesn't auto-expand next time
setcookie('login_preference', '', [
    'expires' => time() - 3600,
    'path' => '/',
    'domain' => '',
    'secure' => false,
    'httponly' => false,
    'samesite' => 'Lax'
]);

// Determine if this flow was started in a popup window
$mode = $_SESSION['oauth_mode'] ?? 'redirect';
unset($_SESSION['oauth_mode']);

// Practice-wide 2FA: resolveLoginPracticeSelection() holds a required
// practice as pending when this session hasn't satisfied the policy - the
// user must land on the challenge/enrollment page, not main.php.
$needs2FA = !empty($_SESSION['pending_2fa_practice_id']);

if ($mode === 'popup') {
    // Return a small page whose only job is to update the opener and close itself
    ?><!DOCTYPE html>
    <html>
    <head>
        <meta charset="UTF-8">
        <title>Signing In...</title>
        <script>
        (function() {
          try {
            var destination = <?php echo $needs2FA ? "'../2fa-required.php'" :
                ((isset($_SESSION['needs_practice_setup']) && $_SESSION['needs_practice_setup']) ||
                 (isset($_SESSION['needs_practice_selection']) && $_SESSION['needs_practice_selection'])
                    ? "'../practice-setup.php'" : "'../main.php'"); ?>;
            if (window.opener && !window.opener.closed) {
              window.opener.location.href = destination;
              window.close();
            } else {
              // Fallback: just navigate this window
              window.location.href = destination;
            }
          } catch (e) {
            // If anything goes wrong, fallback to navigating this window
            window.location.href = '../main.php';
          }
        })();
        </script>
    </head>
    <body>
        <p>Completing sign-in...</p>
    </body>
    </html><?php
    exit;
}

// Determine where to redirect based on practice setup needs
if ($needs2FA) {
    header('Location: ../2fa-required.php');
} elseif (isset($_SESSION['needs_practice_setup']) && $_SESSION['needs_practice_setup'] ||
    isset($_SESSION['needs_practice_selection']) && $_SESSION['needs_practice_selection']) {
    header('Location: ../practice-setup.php');
} else {
    header('Location: ../main.php');
}
exit;
