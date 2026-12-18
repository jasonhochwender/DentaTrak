<?php
// Load bootstrap to set environment variables early
require_once __DIR__ . '/api/bootstrap.php';

// Suppress deprecation notices
error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);

// Load appConfig FIRST to establish database connection
require_once __DIR__ . '/api/appConfig.php';
require_once __DIR__ . '/api/asset-url.php';
require_once __DIR__ . '/api/brand-assets.php';
// Then load session
require_once __DIR__ . '/api/session.php';
require_once __DIR__ . '/api/security-headers.php';
setSecurityHeaders();

require_once __DIR__ . '/api/unified-identity.php';
require_once __DIR__ . '/partials/auth-background.php';

// ============================================
// REMEMBERED EMAIL (prefill only - never authenticates)
// "Remember my email" stores only the address on this browser so the form
// can pre-fill it. Legacy remember_token authentication cookies are rejected
// and cleared by the sweep in api/session.php before this point - no
// automatic sign-in exists anymore.
// ============================================
$rememberedEmail = getRememberedEmail();

// Marketing/pilot source attribution (e.g. /login.php?source=fabg). The value
// only tags the practice created during this signup session for FABG pilot
// identification - it grants nothing and changes no authorization behavior.
if (($_GET['source'] ?? '') === 'fabg') {
    $_SESSION['signup_source'] = 'fabg';
}

// Country preselection from a country-aware campaign link (/ca/, /mx/ or
// ?country=XX). Only a default - the person confirms or changes it on the
// agreement/onboarding form before the practice is created.
$signupCountryParam = strtoupper(trim((string)($_GET['country'] ?? '')));
if (preg_match('/^[A-Z]{2}$/', $signupCountryParam)) {
    $_SESSION['signup_country'] = $signupCountryParam;
}

$signupIntent = in_array(strtolower((string)($_GET['signup'] ?? '')), ['1', 'true'], true);

// ============================================
// REDIRECT IF ALREADY LOGGED IN
// ============================================
if (!empty($_SESSION['db_user_id'])) {
    header('Location: main.php');
    exit;
}

// Get client ID for Google Sign-In
$googleClientId = $appConfig['google_client_id'];

// Check for authentication errors
$authError = isset($_GET['auth_error']) ? htmlspecialchars($_GET['auth_error']) : null;

// Check for session timeout
$sessionTimeout = isset($_GET['timeout']) && $_GET['timeout'] == '1';
$sessionExpired = isset($_GET['session_expired']) && $_GET['session_expired'] == '1';
$sessionRevoked = isset($_GET['revoked']) && $_GET['revoked'] == '1';
?><!DOCTYPE html>
<html lang="<?php echo getHtmlLang(); ?>">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <meta name="robots" content="noindex, nofollow">
  
  <!-- Google Analytics -->
  <script async src="https://www.googletagmanager.com/gtag/js?id=G-MBJDENR3H2"></script>
  <script>
    window.dataLayer = window.dataLayer || [];
    function gtag(){dataLayer.push(arguments);}
    gtag('js', new Date());
    gtag('config', 'G-MBJDENR3H2');
  </script>
  
  <title><?php echo htmlspecialchars($appConfig['appName']); ?></title>

  <!-- Favicon / App Icons -->
  <?php require __DIR__ . '/partials/brand-icons.php'; ?>

  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=Poppins:wght@400;500;600;700&family=Noto+Sans+KR:wght@400;500;600;700&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="<?= appAssetUrl('css/app.css') ?>">
  <link rel="stylesheet" href="<?= appAssetUrl('css/login.css') ?>">
  <link rel="stylesheet" href="<?= appAssetUrl('css/seasonal.css') ?>">
  
  <!-- Internationalization bootstrap -->
  <script>
    window.__i18n = <?php echo getTranslationsJsonForJs(); ?>;
  </script>
  <script src="<?= appAssetUrl('js/i18n.js') ?>"></script>
  <!-- No external Google libraries needed for server-side OAuth flow -->
  <script src="<?= appAssetUrl('js/app.js') ?>"></script>
  <?php if (!empty($_GET['notification_id'])): ?>
  <script>
    (function() {
      try {
        sessionStorage.setItem('pendingNotification', JSON.stringify({
          notification_id: <?php echo (int)$_GET['notification_id']; ?>
        }));
      } catch (e) {}
    })();
  </script>
  <?php endif; ?>
  <?php if (!empty($_GET['od_pat']) && preg_match('/^\d{1,20}$/', (string)$_GET['od_pat'])): ?>
  <script>
    (function() {
      try {
        sessionStorage.setItem('pendingOdPatient', JSON.stringify({
          pat: <?php echo json_encode((string)$_GET['od_pat']); ?>
        }));
      } catch (e) {}
    })();
  </script>
  <?php endif; ?>
  <?php if (!empty($_GET['export_id']) && preg_match('/^\d{1,20}$/', (string)$_GET['export_id'])): ?>
  <script>
    (function() {
      try {
        sessionStorage.setItem('pendingExport', JSON.stringify({
          export_id: <?php echo (int)$_GET['export_id']; ?>
        }));
      } catch (e) {}
    })();
  </script>
  <?php endif; ?>
</head>
<?php 
  // Determine environment for visual cues (seasonal_preview renders the
  // production palette so theme previews match live dentatrak.com colors)
  $currentEnv = $appConfig['current_environment'] ?? 'production';
  if ($currentEnv === 'production' || !empty($_GET['seasonal_preview'])) {
      $envClass = 'env-prod';
  } elseif ($currentEnv === 'uat') {
      $envClass = 'env-uat';
  } else {
      $envClass = 'env-dev';
  }
  $appName = $appConfig['appName'];
  $hasLogo = isset($appConfig['logo']) && !empty($appConfig['logo']);
  $baseUrl = rtrim($appConfig['baseUrl'] ?? '', '/') . '/';
  $publicUrls = $appConfig['public_urls'] ?? [];
  $hipaaUrl = $baseUrl . ($publicUrls['page_hipaa_security'] ?? 'hipaa-security.php');
?>
<body class="login-body <?php echo $envClass; ?>">
  <!-- Animated background elements (seasonal theme or classic shapes) -->
  <?php renderAuthBackground($pdo); ?>
  
  <div class="login-wrapper">
    <!-- Left side - Branding & Features -->
    <div class="login-hero">
      <div class="hero-content">
        <?php if ($hasLogo): ?>
          <img src="<?php echo htmlspecialchars($appConfig['logo']); ?>" alt="<?php echo htmlspecialchars(t('marketing.accessibility.logo_alt')); ?>" class="hero-logo">
          <h1 class="hero-title"><?php echo htmlspecialchars($appName); ?></h1>
        <?php else: ?>
          <h1 class="hero-title hero-title--logo">
            <img src="<?php echo htmlspecialchars(brandAssetUrl('logo_inverse')); ?>" alt="<?php echo htmlspecialchars($appName); ?>" class="hero-brand-logo" width="1024" height="341">
          </h1>
        <?php endif; ?>
        
        <p class="hero-headline"><?php echo t('auth.login.headline'); ?></p>
        <p class="hero-tagline"><?php echo t('auth.login.tagline'); ?></p>
        
        <div class="hero-features">
          <div class="feature-item">
            <div class="feature-icon">
              <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/>
                <polyline points="22 4 12 14.01 9 11.01"/>
              </svg>
            </div>
            <div class="feature-text">
              <strong><?php echo t('auth.login.feature_1'); ?></strong>
            </div>
          </div>
          
          <div class="feature-item">
            <div class="feature-icon">
              <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/>
                <circle cx="12" cy="12" r="3"/>
              </svg>
            </div>
            <div class="feature-text">
              <strong><?php echo t('auth.login.feature_2'); ?></strong>
            </div>
          </div>
        </div>
      </div>
      
      <div class="hero-footer">
        <div class="trust-badges">
          <a href="<?= $hipaaUrl ?>" class="trust-item trust-link" aria-label="<?php echo htmlspecialchars(t('auth.login.hipaa_compliant') . ' - ' . t('marketing.hipaa.title')); ?>">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="currentColor"><path d="M12 1L3 5v6c0 5.55 3.84 10.74 9 12 5.16-1.26 9-6.45 9-12V5l-9-4z"/></svg>
            <?php echo t('auth.login.hipaa_compliant'); ?>
          </a>
        </div>
      </div>
    </div>
    
    <!-- Right side - Sign In Form -->
    <div class="login-container">
      <div class="login-card">
        <?php
        // Global language selector (hidden until a second locale is enabled)
        echo renderLanguageSelector('api/set-session-locale.php', getResolvedLocale(), false);
        ?>
        <div class="login-card-header">
          <h2><?php echo t($signupIntent ? 'auth.login.signup_title' : 'auth.login.title'); ?></h2>
          <p><?php echo t($signupIntent ? 'auth.login.signup_subtitle' : 'auth.login.subtitle'); ?></p>
        </div>
        
        <?php if ($sessionTimeout): ?>
          <div class="auth-error" style="background: #fef3c7; border-color: #fcd34d; color: #92400e;">
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
              <circle cx="12" cy="12" r="10"/>
              <polyline points="12 6 12 12 16 14"/>
            </svg>
            <p><?php echo t('auth.login.session_timeout'); ?></p>
          </div>
        <?php elseif ($sessionExpired): ?>
          <div class="auth-error" style="background: #eff6ff; border-color: #bfdbfe; color: #1e40af;">
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
              <circle cx="12" cy="12" r="10"/>
              <polyline points="12 6 12 12 16 14"/>
            </svg>
            <p>Your session has ended. Please sign in again to continue.</p>
          </div>
        <?php elseif ($sessionRevoked): ?>
          <div class="auth-error" style="background: #eff6ff; border-color: #bfdbfe; color: #1e40af;">
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
              <circle cx="12" cy="12" r="10"/>
              <polyline points="12 6 12 12 16 14"/>
            </svg>
            <p><?php echo t('auth.session_revoked'); ?></p>
          </div>
        <?php elseif ($authError): ?>
          <div class="auth-error">
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
              <circle cx="12" cy="12" r="10"/>
              <line x1="12" y1="8" x2="12" y2="12"/>
              <line x1="12" y1="16" x2="12.01" y2="16"/>
            </svg>
            <p><?php echo $authError; ?></p>
          </div>
        <?php endif; ?>
        
        <?php if (isset($_GET['oauth_status']) && $_GET['oauth_status'] === 'initiated'): ?>
          <div class="auth-status">
            <div class="auth-status-spinner"></div>
            <p><?php echo t('auth.login.google_redirect'); ?></p>
          </div>
        <?php endif; ?>
        
        <div class="google-signin-wrapper">
          <a href="api/oauth-start.php" class="google-signin-btn" id="googleSignInBtn">
            <img src="images/google-logo.svg" alt="<?php echo htmlspecialchars(t('auth.sso.google_logo_alt')); ?>" class="google-logo">
            <span><?php echo t('auth.sso.continue_with_google'); ?></span>
          </a>
        </div>
        
        <div class="login-divider">
          <span><?php echo t('auth.login.or'); ?></span>
        </div>
        
        <!-- Progressive Email Authentication -->
        <div class="email-signin-toggle"<?php echo $signupIntent ? ' style="display: none;"' : ''; ?>>
          <button type="button" id="showEmailSignIn" class="email-toggle-btn">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
              <path d="M4 4h16c1.1 0 2 .9 2 2v12c0 1.1-.9 2-2 2H4c-1.1 0-2-.9-2-2V6c0-1.1.9-2 2-2z"/>
              <polyline points="22,6 12,13 2,6"/>
            </svg>
            <span class="email-toggle-text"><?php echo t('auth.login.sign_in_with_email'); ?></span>
          </button>
        </div>
        
        <!-- Step 1: Email Entry -->
        <div id="emailEntryForm" class="email-signin-form" style="<?php echo ($rememberedEmail || $signupIntent) ? 'display: block;' : 'display: none;'; ?>">
          <form id="emailCheckForm" class="email-form">
            <div class="form-group">
              <label for="checkEmail"><?php echo t('auth.login.email_label'); ?></label>
              <input type="email" id="checkEmail" name="email" required placeholder="<?php echo t('auth.login.email_placeholder'); ?>" autocomplete="username" value="<?php echo htmlspecialchars($rememberedEmail ?? '', ENT_QUOTES); ?>">
            </div>
            <!-- Remember My Email Checkbox (prefill only - never authenticates) -->
            <div class="remember-me-wrapper">
              <label class="remember-me-label">
                <input type="checkbox" id="rememberMe" name="rememberMe" class="remember-me-checkbox"<?php echo $rememberedEmail ? ' checked' : ''; ?>>
                <span class="remember-me-checkmark"></span>
                <span class="remember-me-text"><?php echo t('auth.login.remember_me'); ?></span>
              </label>
            </div>
            <div id="emailCheckError" class="form-error" style="display: none;"></div>
            <button type="submit" class="email-submit-btn" id="emailContinueBtn"><?php echo t('auth.login.continue'); ?></button>
          </form>
        </div>
        
        <!-- Step 2a: Password Login (for users with password auth) -->
        <div id="passwordLoginForm" class="email-signin-form" style="display: none;">
          <div class="user-greeting" id="loginGreeting"></div>
          <form id="emailLoginForm" class="email-form">
            <!-- Username field for password managers: rendered but visually
                 hidden (type="hidden" inputs are ignored by browsers when
                 saving/filling credentials). Carries the email chosen in
                 step 1 into this form so the saved credential is complete. -->
            <input type="email" id="loginEmail" name="username" autocomplete="username" readonly tabindex="-1" aria-hidden="true" class="pm-username-field">
            <div class="form-group">
              <label for="loginPassword"><?php echo t('auth.login.password_label'); ?></label>
              <div class="password-input-wrapper">
                <input type="password" id="loginPassword" name="password" required placeholder="<?php echo t('auth.login.password_placeholder'); ?>" autocomplete="current-password">
                <button type="button" class="password-toggle-btn" aria-label="<?php echo t('auth.login.show_password'); ?>" data-target="loginPassword">
                  <svg class="icon-show" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>
                  <svg class="icon-hide" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"/><line x1="1" y1="1" x2="23" y2="23"/></svg>
                </button>
              </div>
            </div>
            <div id="loginError" class="form-error" style="display: none;"></div>
            <button type="submit" class="email-submit-btn" id="loginSubmitBtn"><?php echo t('auth.login.sign_in'); ?></button>
            <div class="forgot-password-link">
              <a href="forgot-password.php" class="link-btn"><?php echo t('auth.login.forgot_password'); ?></a>
            </div>
          </form>
          
          <!-- Two-Factor Authentication Input (shown when 2FA is required) -->
          <div id="twoFactorLoginForm" class="two-factor-login" style="display: none;">
            <div class="two-factor-header">
              <svg width="32" height="32" viewBox="0 0 24 24" fill="none" stroke="#3b82f6" stroke-width="2">
                <rect x="3" y="11" width="18" height="11" rx="2" ry="2"/>
                <path d="M7 11V7a5 5 0 0 1 10 0v4"/>
              </svg>
              <h3><?php echo t('auth.login.two_factor_title'); ?></h3>
              <p><?php echo t('auth.login.two_factor_subtitle'); ?></p>
            </div>
            <div class="two-factor-input-group">
              <input type="text" id="login2FACode" maxlength="6" pattern="[0-9]*" inputmode="numeric" placeholder="<?php echo t('auth.login.two_factor_placeholder'); ?>" autocomplete="one-time-code">
            </div>
            <div id="twoFactorLoginError" class="form-error" style="display: none;"></div>
            <button type="button" id="verify2FALoginBtn" class="email-submit-btn"><?php echo t('auth.login.verify_and_sign_in'); ?></button>
            <button type="button" id="cancel2FALogin" class="link-btn" style="margin-top: 20px;">← <?php echo t('auth.login.back_to_login'); ?></button>
            <div style="margin-top: 12px; text-align: center;">
              <a href="2fa-recovery.php" class="link-btn" id="lostAuthenticatorLink"><?php echo t('auth.2fa_recovery.lost_authenticator'); ?></a>
            </div>
          </div>
          <div class="email-form-footer">
            <button type="button" id="changeEmailBtn" class="link-btn">← <?php echo t('auth.login.use_different_email'); ?></button>
          </div>
        </div>
        
        <!-- Step 2b: Google Only Account -->
        <div id="googleOnlyForm" class="email-signin-form" style="display: none;">
          <div class="user-greeting" id="googleOnlyGreeting"></div>
          <div class="google-only-notice">
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
              <circle cx="12" cy="12" r="10"/>
              <line x1="12" y1="16" x2="12" y2="12"/>
              <line x1="12" y1="8" x2="12.01" y2="8"/>
            </svg>
            <p><?php echo t('auth.login.google_only_notice'); ?></p>
          </div>
          <div class="google-signin-wrapper">
            <a href="api/oauth-start.php" class="google-signin-btn" id="googleOnlySignInBtn">
              <img src="images/google-logo.svg" alt="<?php echo htmlspecialchars(t('auth.sso.google_logo_alt')); ?>" class="google-logo">
              <span><?php echo t('auth.sso.continue_with_google'); ?></span>
            </a>
          </div>
          <div class="or-divider"><span><?php echo t('auth.login.or'); ?></span></div>
          <button type="button" id="setupPasswordBtn" class="email-toggle-btn secondary">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
              <rect x="3" y="11" width="18" height="11" rx="2" ry="2"/>
              <path d="M7 11V7a5 5 0 0 1 10 0v4"/>
            </svg>
            <span><?php echo t('auth.login.set_up_password_for_account'); ?></span>
          </button>
          <div class="email-form-footer">
            <button type="button" id="changeEmailBtn2" class="link-btn">← <?php echo t('auth.login.use_different_email'); ?></button>
          </div>
        </div>
        
        <!-- Step 2c: New User Registration -->
        <div id="emailRegisterForm" class="email-signin-form" style="display: none;">
          <div class="user-greeting"><?php echo t('auth.login.create_account'); ?></div>
          <form id="emailRegForm" class="email-form">
            <!-- Same password-manager username field as the login form -->
            <input type="email" id="regEmail" name="username" autocomplete="username" readonly tabindex="-1" aria-hidden="true" class="pm-username-field">
            <div class="form-row">
              <div class="form-group half">
                <label for="regFirstName"><?php echo t('auth.login.first_name'); ?></label>
                <input type="text" id="regFirstName" name="firstName" placeholder="<?php echo t('auth.login.first_name_placeholder'); ?>" autocomplete="given-name">
              </div>
              <div class="form-group half">
                <label for="regLastName"><?php echo t('auth.login.last_name'); ?></label>
                <input type="text" id="regLastName" name="lastName" placeholder="<?php echo t('auth.login.last_name_placeholder'); ?>" autocomplete="family-name">
              </div>
            </div>
            <div class="form-group">
              <label for="regPassword"><?php echo t('auth.login.password_label'); ?></label>
              <div class="password-input-wrapper">
                <input type="password" id="regPassword" name="password" required placeholder="<?php echo t('auth.login.create_password_placeholder'); ?>" autocomplete="new-password">
                <button type="button" class="password-toggle-btn" aria-label="<?php echo t('auth.login.show_password'); ?>" data-target="regPassword">
                  <svg class="icon-show" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>
                  <svg class="icon-hide" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"/><line x1="1" y1="1" x2="23" y2="23"/></svg>
                </button>
              </div>
              <div class="password-requirements">
                <span class="req" id="reqLength">✗ <?php echo t('auth.registration.password_requirements.length'); ?></span>
                <span class="req" id="reqUpper">✗ <?php echo t('auth.registration.password_requirements.upper'); ?></span>
                <span class="req" id="reqNumber">✗ <?php echo t('auth.registration.password_requirements.number'); ?></span>
                <span class="req" id="reqSpecial">✗ <?php echo t('auth.registration.password_requirements.special'); ?></span>
              </div>
            </div>
            <div class="form-group">
              <label for="regConfirmPassword"><?php echo t('auth.login.confirm_password_label'); ?></label>
              <div class="password-input-wrapper">
                <input type="password" id="regConfirmPassword" name="confirmPassword" required placeholder="<?php echo t('auth.login.confirm_password_placeholder'); ?>" autocomplete="new-password">
                <button type="button" class="password-toggle-btn" aria-label="<?php echo t('auth.login.show_password'); ?>" data-target="regConfirmPassword">
                  <svg class="icon-show" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>
                  <svg class="icon-hide" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"/><line x1="1" y1="1" x2="23" y2="23"/></svg>
                </button>
              </div>
              <div id="passwordMatch" class="password-match"></div>
            </div>
            <div id="registerError" class="form-error" style="display: none;"></div>
            <button type="submit" class="email-submit-btn" id="registerBtn" disabled><?php echo t('auth.registration.create_account'); ?></button>
          </form>
          <div class="email-form-footer">
            <button type="button" id="changeEmailBtn3" class="link-btn">← <?php echo t('auth.login.use_different_email'); ?></button>
          </div>
        </div>
        
        <!-- Password Setup Form (for Google-only users) -->
        <div id="passwordSetupForm" class="email-signin-form" style="display: none;">
          <div class="user-greeting"><?php echo t('auth.login.set_up_password'); ?></div>
          <div class="setup-notice">
            <p><?php echo t('auth.login.verification_link_notice'); ?></p>
          </div>
          <form id="requestPasswordSetupForm" class="email-form">
            <input type="hidden" id="setupEmail" name="email">
            <div id="setupError" class="form-error" style="display: none;"></div>
            <button type="submit" class="email-submit-btn"><?php echo t('auth.login.send_verification_link'); ?></button>
          </form>
          <div class="email-form-footer">
            <button type="button" id="backToGoogleOnly" class="link-btn">← <?php echo t('auth.login.back'); ?></button>
          </div>
        </div>
        
        <!-- Immediate Password Setup (for verified Google users) -->
        <div id="immediatePasswordSetup" class="email-signin-form" style="display: none;">
          <div class="user-greeting"><?php echo t('auth.login.set_your_password'); ?></div>
          <form id="immediateSetupForm" class="email-form">
            <input type="hidden" id="immediateSetupToken" name="token">
            <div class="form-group">
              <label for="newPassword"><?php echo t('auth.login.new_password_label'); ?></label>
              <div class="password-input-wrapper">
                <input type="password" id="newPassword" name="password" required placeholder="<?php echo t('auth.login.create_password_placeholder'); ?>" autocomplete="new-password">
                <button type="button" class="password-toggle-btn" aria-label="<?php echo t('auth.login.show_password'); ?>" data-target="newPassword">
                  <svg class="icon-show" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>
                  <svg class="icon-hide" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"/><line x1="1" y1="1" x2="23" y2="23"/></svg>
                </button>
              </div>
              <div class="password-requirements">
                <span class="req" id="newReqLength">✗ <?php echo t('auth.registration.password_requirements.length'); ?></span>
                <span class="req" id="newReqUpper">✗ <?php echo t('auth.registration.password_requirements.upper'); ?></span>
                <span class="req" id="newReqNumber">✗ <?php echo t('auth.registration.password_requirements.number'); ?></span>
                <span class="req" id="newReqSpecial">✗ <?php echo t('auth.registration.password_requirements.special'); ?></span>
              </div>
            </div>
            <div class="form-group">
              <label for="confirmNewPassword"><?php echo t('auth.login.confirm_new_password_label'); ?></label>
              <div class="password-input-wrapper">
                <input type="password" id="confirmNewPassword" name="confirmPassword" required placeholder="<?php echo t('auth.login.confirm_password_placeholder'); ?>" autocomplete="new-password">
                <button type="button" class="password-toggle-btn" aria-label="<?php echo t('auth.login.show_password'); ?>" data-target="confirmNewPassword">
                  <svg class="icon-show" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>
                  <svg class="icon-hide" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"/><line x1="1" y1="1" x2="23" y2="23"/></svg>
                </button>
              </div>
              <div id="newPasswordMatch" class="password-match"></div>
            </div>
            <div id="immediateSetupError" class="form-error" style="display: none;"></div>
            <button type="submit" class="email-submit-btn" id="setPasswordBtn" disabled><?php echo t('auth.login.set_password_button'); ?></button>
          </form>
          <div class="email-form-footer">
            <button type="button" id="backFromImmediate" class="link-btn">← <?php echo t('auth.login.back'); ?></button>
          </div>
        </div>
        
        <div class="login-benefits">
          <div class="benefit-item">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
              <polyline points="20 6 9 17 4 12"/>
            </svg>
            <span><?php echo t('auth.login.benefit_1'); ?></span>
          </div>
          <div class="benefit-item">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
              <polyline points="20 6 9 17 4 12"/>
            </svg>
            <span><?php echo t('auth.login.benefit_2'); ?></span>
          </div>
        </div>
        
        <p class="login-disclaimer">
          <?php echo t($signupIntent ? 'auth.login.signup_disclaimer' : 'auth.login.disclaimer', ['privacy' => '<a href="privacy.php" id="privacyLink" class="legal-link">' . t('auth.login.privacy_policy') . '</a>', 'terms' => '<a href="terms.php" id="termsLink" class="legal-link">' . t('auth.login.terms_of_use') . '</a>']); ?>
        </p>
      </div>
      
      <div class="login-copyright">
        &copy; <?php echo date('Y') . ' ' . htmlspecialchars($appName) . '. ' . t('common.all_rights_reserved'); ?>
      </div>
    </div>
  </div>

  </div>
</div>

<!-- Legal modals -->
<div class="modal" id="termsModal" role="dialog" aria-modal="true" aria-labelledby="termsModalTitle" tabindex="-1">
  <div class="modal-content" role="document">
    <div class="modal-header">
      <h2 class="modal-title" id="termsModalTitle"><?php echo htmlspecialchars(t('legal.terms.modal_title')); ?></h2>
      <button type="button" class="btn-close" aria-label="<?php echo htmlspecialchars(t('common.close')); ?>">&times;</button>
    </div>
    <div class="modal-body" id="termsModalBody">
      <?php require_once __DIR__ . '/partials/legal-terms.php'; ?>
    </div>
  </div>
</div>

<div class="modal" id="privacyModal" role="dialog" aria-modal="true" aria-labelledby="privacyModalTitle" tabindex="-1">
  <div class="modal-content" role="document">
    <div class="modal-header">
      <h2 class="modal-title" id="privacyModalTitle"><?php echo htmlspecialchars(t('legal.privacy.modal_title')); ?></h2>
      <button type="button" class="btn-close" aria-label="<?php echo htmlspecialchars(t('common.close')); ?>">&times;</button>
    </div>
    <div class="modal-body" id="privacyModalBody">
      <?php require_once __DIR__ . '/partials/legal-privacy.php'; ?>
    </div>
  </div>
</div>

<script src="<?= appAssetUrl('js/app.js') ?>"></script>
<script>
// Progressive Email Authentication JavaScript
document.addEventListener('DOMContentLoaded', function() {
  
  // ============================================
  // PASSWORD VISIBILITY TOGGLE
  // Toggles password field between masked and visible states
  // Security: Never logs or stores password values
  // ============================================
  function initPasswordToggle() {
    const toggleButtons = document.querySelectorAll('.password-toggle-btn');
    
    toggleButtons.forEach(function(btn) {
      btn.addEventListener('click', function() {
        const targetId = this.getAttribute('data-target');
        const passwordInput = document.getElementById(targetId);
        
        if (!passwordInput) return;
        
        // Toggle between password and text input types
        const isCurrentlyPassword = passwordInput.type === 'password';
        passwordInput.type = isCurrentlyPassword ? 'text' : 'password';
        
        // Update button state and ARIA label for accessibility
        this.classList.toggle('is-visible', isCurrentlyPassword);
        this.setAttribute('aria-label', isCurrentlyPassword ? t('auth.login.hide_password') : t('auth.login.show_password'));
      });
      
      // Handle keyboard activation (Enter and Space)
      btn.addEventListener('keydown', function(e) {
        if (e.key === 'Enter' || e.key === ' ') {
          e.preventDefault();
          this.click();
        }
      });
    });
  }
  
  // Initialize password toggles
  initPasswordToggle();
  
  // Form elements
  const showEmailSignInBtn = document.getElementById('showEmailSignIn');
  const emailEntryForm = document.getElementById('emailEntryForm');
  const passwordLoginForm = document.getElementById('passwordLoginForm');
  const googleOnlyForm = document.getElementById('googleOnlyForm');
  const emailRegisterForm = document.getElementById('emailRegisterForm');
  const passwordSetupForm = document.getElementById('passwordSetupForm');
  const immediatePasswordSetup = document.getElementById('immediatePasswordSetup');
  
  // Form inputs
  const emailCheckForm = document.getElementById('emailCheckForm');
  const emailLoginForm = document.getElementById('emailLoginForm');
  const emailRegForm = document.getElementById('emailRegForm');
  const requestPasswordSetupForm = document.getElementById('requestPasswordSetupForm');
  const immediateSetupForm = document.getElementById('immediateSetupForm');
  
  // Error elements
  const emailCheckError = document.getElementById('emailCheckError');
  const loginError = document.getElementById('loginError');
  const registerError = document.getElementById('registerError');
  const setupError = document.getElementById('setupError');
  const immediateSetupError = document.getElementById('immediateSetupError');
  
  // Buttons
  const emailContinueBtn = document.getElementById('emailContinueBtn');
  const registerBtn = document.getElementById('registerBtn');
  const setPasswordBtn = document.getElementById('setPasswordBtn');
  
  // Password validation elements for registration
  const regPassword = document.getElementById('regPassword');
  const regConfirmPassword = document.getElementById('regConfirmPassword');
  const reqLength = document.getElementById('reqLength');
  const reqUpper = document.getElementById('reqUpper');
  const reqNumber = document.getElementById('reqNumber');
  const reqSpecial = document.getElementById('reqSpecial');
  const passwordMatch = document.getElementById('passwordMatch');
  
  // Password validation elements for immediate setup
  const newPassword = document.getElementById('newPassword');
  const confirmNewPassword = document.getElementById('confirmNewPassword');
  const newReqLength = document.getElementById('newReqLength');
  const newReqUpper = document.getElementById('newReqUpper');
  const newReqNumber = document.getElementById('newReqNumber');
  const newReqSpecial = document.getElementById('newReqSpecial');
  const newPasswordMatch = document.getElementById('newPasswordMatch');
  
  // State
  let currentEmail = '';
  let currentFlow = '';
  let lastEnteredPassword = ''; // Store password for potential reuse in registration
  const signupIntent = <?php echo $signupIntent ? 'true' : 'false'; ?>;
  let beginRegistrationTracked = false;

  function trackAuthEvent(name, params) {
    if (typeof window.gtag === 'function') {
      window.gtag('event', name, params || {});
    }
  }

  if (signupIntent) {
    document.getElementById('googleSignInBtn')?.addEventListener('click', function() {
      trackAuthEvent('begin_registration', { method: 'google' });
    }, { once: true });
  }
  
  // Resend verification email function
  function resendVerificationEmail(email) {
    fetch('api/email-verification.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ action: 'resend', email: email }),
      credentials: 'same-origin'
    })
    .then(response => response.json())
    .then(data => {
      alert(data.message || t('auth.login.resend_success'));
    })
    .catch(error => {
      alert(t('auth.login.resend_failed'));
    });
  }
  
  // Helper function to get cookie value
  function getCookie(name) {
    const value = `; ${document.cookie}`;
    const parts = value.split(`; ${name}=`);
    if (parts.length === 2) return parts.pop().split(';').shift();
    return null;
  }
  
  // Helper function to set cookie value
  function setCookie(name, value, days) {
    let expires = '';
    if (days) {
      const date = new Date();
      date.setTime(date.getTime() + (days * 24 * 60 * 60 * 1000));
      expires = '; expires=' + date.toUTCString();
    }
    document.cookie = name + '=' + (value || '') + expires + '; path=/; SameSite=Lax';
  }
  
  // Helper function to delete cookie
  function deleteCookie(name) {
    document.cookie = name + '=; expires=Thu, 01 Jan 1970 00:00:00 UTC; path=/; SameSite=Lax';
  }
  
  // Hide all forms
  function hideAllForms() {
    emailEntryForm.style.display = 'none';
    passwordLoginForm.style.display = 'none';
    googleOnlyForm.style.display = 'none';
    emailRegisterForm.style.display = 'none';
    passwordSetupForm.style.display = 'none';
    immediatePasswordSetup.style.display = 'none';
  }
  
  // Reset to email entry
  function resetToEmailEntry() {
    hideAllForms();
    emailEntryForm.style.display = 'block';
    document.getElementById('checkEmail').value = currentEmail;
    document.getElementById('checkEmail').focus();
    emailCheckError.style.display = 'none';
  }
  
  // Unchecking "Remember my email" clears the remembered address on this
  // browser immediately (the cookie is also cleared server-side on any
  // login submitted with the box unchecked).
  document.getElementById('rememberMe')?.addEventListener('change', function(e) {
    if (!e.target.checked) {
      deleteCookie('remembered_email');
    }
  });

  // Check if user prefers email login and auto-expand if so - or if a
  // remembered email is prefilled (the form is already expanded server-side).
  const loginPreference = getCookie('login_preference');
  const hasRememberedEmail = !!(document.getElementById('checkEmail')?.value);
  if ((loginPreference === 'email' || hasRememberedEmail) && showEmailSignInBtn && emailEntryForm) {
    emailEntryForm.style.display = 'block';
    showEmailSignInBtn.innerHTML = `
      <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
        <polyline points="18 15 12 9 6 15"/>
      </svg>
      <span class="email-toggle-text">` + t('auth.login.hide_email_sign_in') + `</span>
    `;
  }
  
  // Toggle email sign-in form
  if (showEmailSignInBtn) {
    showEmailSignInBtn.addEventListener('click', function() {
      if (emailEntryForm.style.display === 'none' && 
          passwordLoginForm.style.display === 'none' && 
          googleOnlyForm.style.display === 'none' &&
          emailRegisterForm.style.display === 'none') {
        hideAllForms();
        emailEntryForm.style.display = 'block';
        document.getElementById('checkEmail').focus();
        showEmailSignInBtn.innerHTML = `
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
            <polyline points="18 15 12 9 6 15"/>
          </svg>
          <span>Hide email sign-in</span>
        `;
      } else {
        hideAllForms();
        currentEmail = '';
        currentFlow = '';
        showEmailSignInBtn.innerHTML = `
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
            <path d="M4 4h16c1.1 0 2 .9 2 2v12c0 1.1-.9 2-2 2H4c-1.1 0-2-.9-2-2V6c0-1.1.9-2 2-2z"/>
            <polyline points="22,6 12,13 2,6"/>
          </svg>
          <span class="email-toggle-text">` + t('auth.login.sign_in_with_email') + `</span>
        `;
      }
    });
  }
  
  // Step 1: Email check form submission
  if (emailCheckForm) {
    emailCheckForm.addEventListener('submit', function(e) {
      e.preventDefault();
      
      const email = document.getElementById('checkEmail').value.trim();
      emailCheckError.style.display = 'none';
      emailContinueBtn.disabled = true;
      emailContinueBtn.textContent = t('auth.login.checking');
      
      fetch('api/check-email.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ email: email }),
        credentials: 'same-origin'
      })
      .then(response => response.json())
      .then(data => {
        emailContinueBtn.disabled = false;
        emailContinueBtn.textContent = t('auth.login.continue');
        
        if (!data.success) {
          emailCheckError.textContent = data.message || t('auth.errors.generic');
          emailCheckError.style.display = 'block';
          return;
        }
        
        currentEmail = email;
        currentFlow = data.flow;
        hideAllForms();
        
        if (data.flow === 'login') {
          // User has password auth - show password login
          document.getElementById('loginEmail').value = email;
          const greeting = data.first_name ? t('auth.login.welcome_back', {name: data.first_name}) : t('auth.login.welcome_back_no_name');
          document.getElementById('loginGreeting').textContent = greeting;
          passwordLoginForm.style.display = 'block';
          document.getElementById('loginPassword').focus();
        } else if (data.flow === 'google_only') {
          // User has Google only - show Google options
          const greeting = data.first_name ? t('auth.login.hi_user', {name: data.first_name}) : t('auth.login.welcome');
          document.getElementById('googleOnlyGreeting').textContent = greeting;
          googleOnlyForm.style.display = 'block';
        } else if (data.flow === 'register') {
          // New user - show registration
          document.getElementById('regEmail').value = email;
          // Pre-fill password if user previously entered one (e.g., from failed login attempt)
          if (lastEnteredPassword) {
            document.getElementById('regPassword').value = lastEnteredPassword;
            validatePasswordRequirements();
            updateRegisterButton();
          }
          emailRegisterForm.style.display = 'block';
          if (!beginRegistrationTracked) {
            beginRegistrationTracked = true;
            trackAuthEvent('begin_registration', { method: 'email' });
          }
          // Focus on first name if password is pre-filled, otherwise focus on first name anyway
          document.getElementById('regFirstName').focus();
        }
      })
      .catch(error => {
        emailContinueBtn.disabled = false;
        emailContinueBtn.textContent = t('auth.login.continue');
        emailCheckError.textContent = t('auth.errors.generic');
        emailCheckError.style.display = 'block';
      });
    });
  }
  
  // "Use a different email" buttons
  document.getElementById('changeEmailBtn')?.addEventListener('click', resetToEmailEntry);
  document.getElementById('changeEmailBtn2')?.addEventListener('click', resetToEmailEntry);
  document.getElementById('changeEmailBtn3')?.addEventListener('click', resetToEmailEntry);
  
  // "Set up a password" button for Google-only users
  document.getElementById('setupPasswordBtn')?.addEventListener('click', function() {
    document.getElementById('setupEmail').value = currentEmail;
    hideAllForms();
    passwordSetupForm.style.display = 'block';
  });
  
  // Back to Google-only form
  document.getElementById('backToGoogleOnly')?.addEventListener('click', function() {
    hideAllForms();
    googleOnlyForm.style.display = 'block';
  });
  
  // Back from immediate setup
  document.getElementById('backFromImmediate')?.addEventListener('click', function() {
    hideAllForms();
    googleOnlyForm.style.display = 'block';
  });
  
  // Request password setup form
  if (requestPasswordSetupForm) {
    requestPasswordSetupForm.addEventListener('submit', function(e) {
      e.preventDefault();
      
      const email = document.getElementById('setupEmail').value;
      setupError.style.display = 'none';
      
      fetch('api/request-password-setup.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ action: 'request', email: email }),
        credentials: 'same-origin'
      })
      .then(response => response.json())
      .then(data => {
        if (data.immediate_setup && data.token) {
          // User is verified via Google session - allow immediate setup
          document.getElementById('immediateSetupToken').value = data.token;
          hideAllForms();
          immediatePasswordSetup.style.display = 'block';
          newPassword.focus();
        } else {
          // Show success message
          setupError.style.background = '#f0fdf4';
          setupError.style.borderColor = '#bbf7d0';
          setupError.style.color = '#16a34a';
          setupError.textContent = data.message || t('auth.login.verify_email_message');
          setupError.style.display = 'block';
        }
      })
      .catch(error => {
        setupError.textContent = t('auth.errors.generic');
        setupError.style.display = 'block';
      });
    });
  }
  
  // Password validation
  function validatePasswordRequirements() {
    const password = regPassword.value;
    let allValid = true;
    
    // Length check
    if (password.length >= 8) {
      reqLength.textContent = '✓ ' + t('auth.registration.password_requirements.length');
      reqLength.classList.add('valid');
    } else {
      reqLength.textContent = '✗ ' + t('auth.registration.password_requirements.length');
      reqLength.classList.remove('valid');
      allValid = false;
    }
    
    // Uppercase check
    if (/[A-Z]/.test(password)) {
      reqUpper.textContent = '✓ ' + t('auth.registration.password_requirements.upper');
      reqUpper.classList.add('valid');
    } else {
      reqUpper.textContent = '✗ ' + t('auth.registration.password_requirements.upper');
      reqUpper.classList.remove('valid');
      allValid = false;
    }
    
    // Number check
    if (/[0-9]/.test(password)) {
      reqNumber.textContent = '✓ ' + t('auth.registration.password_requirements.number');
      reqNumber.classList.add('valid');
    } else {
      reqNumber.textContent = '✗ ' + t('auth.registration.password_requirements.number');
      reqNumber.classList.remove('valid');
      allValid = false;
    }
    
    // Special character check
    if (/[!@#$%^&*()_+\-=\[\]{};':"\\|,.<>\/?]/.test(password)) {
      reqSpecial.textContent = '✓ ' + t('auth.registration.password_requirements.special');
      reqSpecial.classList.add('valid');
    } else {
      reqSpecial.textContent = '✗ ' + t('auth.registration.password_requirements.special');
      reqSpecial.classList.remove('valid');
      allValid = false;
    }
    
    return allValid;
  }
  
  function checkPasswordMatch() {
    const password = regPassword.value;
    const confirm = regConfirmPassword.value;
    
    if (confirm.length === 0) {
      passwordMatch.textContent = '';
      passwordMatch.className = 'password-match';
      return false;
    }
    
    if (password === confirm) {
      passwordMatch.textContent = '✓ ' + t('auth.registration.match_yes');
      passwordMatch.className = 'password-match match';
      return true;
    } else {
      passwordMatch.textContent = '✗ ' + t('auth.registration.match_no');
      passwordMatch.className = 'password-match no-match';
      return false;
    }
  }
  
  function updateRegisterButton() {
    const passwordValid = validatePasswordRequirements();
    const passwordsMatch = checkPasswordMatch();
    const emailValid = regEmail && regEmail.value.includes('@');
    
    registerBtn.disabled = !(passwordValid && passwordsMatch && emailValid);
  }
  
  if (regPassword) {
    regPassword.addEventListener('input', function() {
      validatePasswordRequirements();
      checkPasswordMatch();
      updateRegisterButton();
    });
  }
  
  if (regConfirmPassword) {
    regConfirmPassword.addEventListener('input', function() {
      checkPasswordMatch();
      updateRegisterButton();
    });
  }
  
  const regEmail = document.getElementById('regEmail');
  if (regEmail) {
    regEmail.addEventListener('input', updateRegisterButton);
  }
  
  // Handle login form submission
  const loginSubmitBtn = document.getElementById('loginSubmitBtn');
  
  if (emailLoginForm) {
    emailLoginForm.addEventListener('submit', function(e) {
      e.preventDefault();
      
      const email = document.getElementById('loginEmail').value;
      const password = document.getElementById('loginPassword').value;
      
      // Store password in case user needs to register instead
      lastEnteredPassword = password;
      
      loginError.style.display = 'none';
      
      // Show loading state
      if (loginSubmitBtn) {
        loginSubmitBtn.disabled = true;
        loginSubmitBtn.textContent = t('auth.login.signing_in');
      }
      
      // Get Remember Me checkbox value
      const rememberMe = document.getElementById('rememberMe')?.checked || false;
      
      fetch('api/auth-email.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
          action: 'login',
          email: email,
          password: password,
          rememberMe: rememberMe
        }),
        credentials: 'same-origin'
      })
      .then(response => response.json())
      .then(data => {
        if (data.success) {
          lastEnteredPassword = ''; // Clear stored password on successful login
          // Save preference for email login (expires in 30 days)
          setCookie('login_preference', 'email', 30);
          var redirectUrl = data.redirect || 'main.php';
          // Let the browser offer to save the credential, then navigate.
          offerPasswordSave(email, password).then(function() {
            window.location.href = redirectUrl;
          }, function() {
            window.location.href = redirectUrl;
          });
        } else if (data.requires_2fa) {
          // ============================================
          // TWO-FACTOR AUTHENTICATION REQUIRED
          // Show 2FA input field for users with 2FA enabled
          // ============================================
          if (loginSubmitBtn) {
            loginSubmitBtn.disabled = false;
            loginSubmitBtn.textContent = t('auth.login.sign_in');
          }
          
          // Show 2FA input section
          show2FAInput(email, password, rememberMe, data.message);
        } else {
          // Reset button state on error
          if (loginSubmitBtn) {
            loginSubmitBtn.disabled = false;
            loginSubmitBtn.textContent = t('auth.login.sign_in');
          }
          
          // Check if verification is required
          if (data.requires_verification) {
            loginError.innerHTML = (data.message || 'Please verify your email.') + 
              '<br><a href="#" class="resend-verification-link" style="color: #3b82f6;">Resend verification email</a>';
            loginError.style.display = 'block';
            
            // Add click handler for resend link
            const resendLink = loginError.querySelector('.resend-verification-link');
            if (resendLink) {
              resendLink.addEventListener('click', function(e) {
                e.preventDefault();
                resendVerificationEmail(data.email || email);
              });
            }
          } else {
            loginError.textContent = data.message || t('auth.errors.login_failed');
            loginError.style.display = 'block';
          }
        }
      })
      .catch(error => {
        // Reset button state on error
        if (loginSubmitBtn) {
          loginSubmitBtn.disabled = false;
          loginSubmitBtn.textContent = t('auth.login.sign_in');
        }
        loginError.textContent = t('auth.errors.generic');
        loginError.style.display = 'block';
      });
    });
  }
  
  // Handle registration form submission
  if (emailRegForm) {
    emailRegForm.addEventListener('submit', function(e) {
      e.preventDefault();
      
      const firstName = document.getElementById('regFirstName').value;
      const lastName = document.getElementById('regLastName').value;
      const email = document.getElementById('regEmail').value;
      const password = document.getElementById('regPassword').value;
      const confirmPassword = document.getElementById('regConfirmPassword').value;
      
      registerError.style.display = 'none';
      
      fetch('api/auth-email.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
          action: 'register',
          firstName: firstName,
          lastName: lastName,
          email: email,
          password: password,
          confirmPassword: confirmPassword
        }),
        credentials: 'same-origin'
      })
      .then(response => response.json())
      .then(data => {
        if (data.success) {
          trackAuthEvent('sign_up', { method: 'email' });
          // Clear stored password on successful registration
          lastEnteredPassword = '';
          // Offer the new credential to the browser's password manager
          // (fire-and-forget - the user proceeds to the sign-in form).
          offerPasswordSave(email, password);

          if (data.requires_verification) {
            // Show verification required message
            hideAllForms();
            document.getElementById('loginEmail').value = email;
            document.getElementById('loginGreeting').textContent = t('auth.login.check_email');
            passwordLoginForm.style.display = 'block';
            loginError.style.display = 'block';
            loginError.style.background = '#eff6ff';
            loginError.style.borderColor = '#bfdbfe';
            loginError.style.color = '#1d4ed8';
            loginError.innerHTML = (data.message || t('auth.login.verify_email_message')) + 
              '<br><a href="#" class="resend-verification-link" style="color: #3b82f6; margin-top: 8px; display: inline-block;">' + t('auth.login.resend_verification') + '</a>';
            
            // Add click handler for resend link
            const resendLink = loginError.querySelector('.resend-verification-link');
            if (resendLink) {
              resendLink.addEventListener('click', function(e) {
                e.preventDefault();
                resendVerificationEmail(email);
              });
            }
          } else {
            // Show success and switch to password login form (for linked accounts)
            hideAllForms();
            document.getElementById('loginEmail').value = email;
            const greeting = t('auth.login.account_created');
            document.getElementById('loginGreeting').textContent = greeting;
            passwordLoginForm.style.display = 'block';
            loginError.style.display = 'block';
            loginError.style.background = '#f0fdf4';
            loginError.style.borderColor = '#bbf7d0';
            loginError.style.color = '#16a34a';
            loginError.textContent = data.message || t('auth.login.account_created');
            document.getElementById('loginPassword').focus();
          }
        } else {
          registerError.textContent = data.message || t('auth.errors.registration_failed');
          if (data.errors && data.errors.length > 0) {
            registerError.textContent = data.errors.join('. ');
          }
          registerError.style.display = 'block';
        }
      })
      .catch(error => {
        registerError.textContent = t('auth.errors.generic');
        registerError.style.display = 'block';
      });
    });
  }
  
  // Password validation for immediate setup
  function validateNewPasswordRequirements() {
    const password = newPassword.value;
    let allValid = true;
    
    if (password.length >= 8) {
      newReqLength.textContent = '✓ ' + t('auth.registration.password_requirements.length');
      newReqLength.classList.add('valid');
    } else {
      newReqLength.textContent = '✗ ' + t('auth.registration.password_requirements.length');
      newReqLength.classList.remove('valid');
      allValid = false;
    }
    
    if (/[A-Z]/.test(password)) {
      newReqUpper.textContent = '✓ ' + t('auth.registration.password_requirements.upper');
      newReqUpper.classList.add('valid');
    } else {
      newReqUpper.textContent = '✗ ' + t('auth.registration.password_requirements.upper');
      newReqUpper.classList.remove('valid');
      allValid = false;
    }
    
    if (/[0-9]/.test(password)) {
      newReqNumber.textContent = '✓ ' + t('auth.registration.password_requirements.number');
      newReqNumber.classList.add('valid');
    } else {
      newReqNumber.textContent = '✗ ' + t('auth.registration.password_requirements.number');
      newReqNumber.classList.remove('valid');
      allValid = false;
    }
    
    if (/[!@#$%^&*()_+\-=\[\]{};':"\\|,.<>\/?]/.test(password)) {
      newReqSpecial.textContent = '✓ ' + t('auth.registration.password_requirements.special');
      newReqSpecial.classList.add('valid');
    } else {
      newReqSpecial.textContent = '✗ ' + t('auth.registration.password_requirements.special');
      newReqSpecial.classList.remove('valid');
      allValid = false;
    }
    
    return allValid;
  }
  
  function checkNewPasswordMatch() {
    const password = newPassword.value;
    const confirm = confirmNewPassword.value;
    
    if (confirm.length === 0) {
      newPasswordMatch.textContent = '';
      newPasswordMatch.className = 'password-match';
      return false;
    }
    
    if (password === confirm) {
      newPasswordMatch.textContent = '✓ ' + t('auth.registration.match_yes');
      newPasswordMatch.className = 'password-match match';
      return true;
    } else {
      newPasswordMatch.textContent = '✗ ' + t('auth.registration.match_no');
      newPasswordMatch.className = 'password-match no-match';
      return false;
    }
  }
  
  function updateSetPasswordButton() {
    const passwordValid = validateNewPasswordRequirements();
    const passwordsMatch = checkNewPasswordMatch();
    setPasswordBtn.disabled = !(passwordValid && passwordsMatch);
  }
  
  if (newPassword) {
    newPassword.addEventListener('input', function() {
      validateNewPasswordRequirements();
      checkNewPasswordMatch();
      updateSetPasswordButton();
    });
  }
  
  if (confirmNewPassword) {
    confirmNewPassword.addEventListener('input', function() {
      checkNewPasswordMatch();
      updateSetPasswordButton();
    });
  }
  
  // Handle immediate password setup form
  if (immediateSetupForm) {
    immediateSetupForm.addEventListener('submit', function(e) {
      e.preventDefault();
      
      const token = document.getElementById('immediateSetupToken').value;
      const password = newPassword.value;
      
      immediateSetupError.style.display = 'none';
      setPasswordBtn.disabled = true;
      setPasswordBtn.textContent = t('auth.login.set_password_loading');
      
      fetch('api/request-password-setup.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
          action: 'complete',
          token: token,
          password: password
        }),
        credentials: 'same-origin'
      })
      .then(response => response.json())
      .then(data => {
        setPasswordBtn.textContent = t('auth.login.set_password_button');
        
        if (data.success) {
          // Offer the newly set credential to the browser's password manager
          offerPasswordSave(currentEmail, password);
          // Show success and switch to password login
          hideAllForms();
          document.getElementById('loginEmail').value = currentEmail;
          document.getElementById('loginGreeting').textContent = t('auth.login.password_set');
          passwordLoginForm.style.display = 'block';
          loginError.style.display = 'block';
          loginError.style.background = '#f0fdf4';
          loginError.style.borderColor = '#bbf7d0';
          loginError.style.color = '#16a34a';
          loginError.textContent = data.message || t('auth.login.password_set');
          document.getElementById('loginPassword').focus();
        } else {
          setPasswordBtn.disabled = false;
          immediateSetupError.textContent = data.message || t('auth.errors.set_password_failed');
          immediateSetupError.style.display = 'block';
        }
      })
      .catch(error => {
        setPasswordBtn.disabled = false;
        setPasswordBtn.textContent = t('auth.login.set_password_button');
        immediateSetupError.textContent = t('auth.errors.generic');
        immediateSetupError.style.display = 'block';
      });
    });
  }
});

// Modal functionality for Privacy Policy and Terms of Service
const privacyLink = document.getElementById('privacyLink');
const termsLink = document.getElementById('termsLink');
const privacyModal = document.getElementById('privacyModal');
const termsModal = document.getElementById('termsModal');

let activeModal = null;
let modalOpener = null;

function getFocusable(modal) {
  return Array.from(modal.querySelectorAll(
    'button, [href], input, select, textarea, [tabindex]:not([tabindex="-1"])'
  )).filter(function(el) {
    return el.offsetParent !== null && !el.disabled && el.tabIndex >= 0;
  });
}

function openModal(modal, opener) {
  if (!modal) return;
  activeModal = modal;
  modalOpener = opener || document.activeElement;
  modal.classList.add('active');
  document.body.style.overflow = 'hidden';
  modal.setAttribute('tabindex', '-1');
  modal.focus({ preventScroll: true });
  modal.addEventListener('keydown', trapFocus);
}

function closeModal(modal) {
  if (!modal) return;
  modal.classList.remove('active');
  document.body.style.overflow = '';
  modal.removeEventListener('keydown', trapFocus);
  activeModal = null;
  if (modalOpener && typeof modalOpener.focus === 'function') {
    modalOpener.focus({ preventScroll: true });
  }
  modalOpener = null;
}

function trapFocus(e) {
  if (e.key !== 'Tab' || !activeModal) return;
  const focusable = getFocusable(activeModal);
  if (focusable.length === 0) return;
  const first = focusable[0];
  const last = focusable[focusable.length - 1];
  if (e.shiftKey) {
    if (document.activeElement === first) {
      e.preventDefault();
      last.focus();
    }
  } else {
    if (document.activeElement === last) {
      e.preventDefault();
      first.focus();
    }
  }
}

if (privacyLink && privacyModal) {
  privacyLink.addEventListener('click', function(e) {
    e.preventDefault();
    openModal(privacyModal, this);
  });
}

if (termsLink && termsModal) {
  termsLink.addEventListener('click', function(e) {
    e.preventDefault();
    openModal(termsModal, this);
  });
}

// Close modal handlers
document.querySelectorAll('.modal .btn-close, .modal .modal-close-btn').forEach(function(btn) {
  btn.addEventListener('click', function() {
    const modal = this.closest('.modal');
    closeModal(modal);
  });
});

// Close modal when clicking outside content
document.querySelectorAll('.modal').forEach(function(modal) {
  modal.addEventListener('click', function(e) {
    if (e.target === this) {
      closeModal(this);
    }
  });
});

// Close modal with Escape key
document.addEventListener('keydown', function(e) {
  if (e.key === 'Escape' && activeModal) {
    closeModal(activeModal);
  }
});

// ============================================
// TWO-FACTOR AUTHENTICATION LOGIN FLOW
// ============================================
var pending2FACredentials = null;
var pending2FAGoogle = false; // Flag for Google sign-in 2FA

function showGoogle2FAInput() {
  // Hide all login forms, show 2FA form
  var emailForm = document.getElementById('emailLoginForm');
  var passwordLoginFormContainer = document.getElementById('passwordLoginForm');
  var googleWrapper = document.querySelector('.google-signin-wrapper');
  var emailToggle = document.querySelector('.email-signin-toggle');
  var loginDivider = document.querySelector('.login-divider');
  var twoFactorForm = document.getElementById('twoFactorLoginForm');
  var twoFactorError = document.getElementById('twoFactorLoginError');
  var codeInput = document.getElementById('login2FACode');
  var twoFactorHeader = document.querySelector('.two-factor-header p');
  var emailEntryForm = document.getElementById('emailEntryForm');
  var changeEmailBtn = document.getElementById('changeEmailBtn');
  var loginGreeting = document.getElementById('loginGreeting');
  
  // Hide all login elements
  if (emailForm) emailForm.style.display = 'none';
  if (emailEntryForm) emailEntryForm.style.display = 'none';
  if (googleWrapper) googleWrapper.style.display = 'none';
  if (emailToggle) emailToggle.style.display = 'none';
  if (loginDivider) loginDivider.style.display = 'none';
  if (changeEmailBtn) changeEmailBtn.style.display = 'none';
  if (loginGreeting) loginGreeting.style.display = 'none';
  
  // Show the password login form container (which contains the 2FA form)
  if (passwordLoginFormContainer) passwordLoginFormContainer.style.display = 'block';
  
  // Show 2FA form
  if (twoFactorForm) twoFactorForm.style.display = 'block';
  if (twoFactorHeader) twoFactorHeader.textContent = t('auth.login.google_2fa_subtitle');
  if (twoFactorError) twoFactorError.style.display = 'none';
  if (codeInput) {
    codeInput.value = '';
    codeInput.focus();
  }
}

// Check if we were redirected here for Google 2FA
// (must be after function definition)
(function checkGoogle2FA() {
  var urlParams = new URLSearchParams(window.location.search);
  if (urlParams.get('require_2fa') === 'google') {
    // Show 2FA form for server-pending 2FA (Google sign-in)
    pending2FAGoogle = true;
    showGoogle2FAInput();
    // Clean up URL
    window.history.replaceState({}, document.title, window.location.pathname);
  }
})();

// Offer the browser's credential manager the just-verified credentials so
// it can save or update the stored password. Independent of the "Remember
// my email" checkbox (which only prefills this form). The returned promise
// resolves when the browser registers the prompt or after a short timeout,
// so a redirect can never hang waiting for the user to answer the bubble.
function offerPasswordSave(email, password) {
  try {
    if (!email || !password || !('PasswordCredential' in window)
        || !navigator.credentials || !navigator.credentials.store) {
      return Promise.resolve();
    }
    var cred = new PasswordCredential({ id: email, password: password });
    return Promise.race([
      navigator.credentials.store(cred).catch(function() {}),
      new Promise(function(resolve) { setTimeout(resolve, 1500); })
    ]).catch(function() {});
  } catch (e) {
    return Promise.resolve();
  }
}

function show2FAInput(email, password, rememberMe, message) {
  // Store credentials for 2FA verification
  pending2FACredentials = { email: email, password: password, rememberMe: rememberMe };
  pending2FAGoogle = false;
  
  // Hide password form, show 2FA form
  var passwordForm = document.getElementById('emailLoginForm');
  var twoFactorForm = document.getElementById('twoFactorLoginForm');
  var twoFactorError = document.getElementById('twoFactorLoginError');
  var codeInput = document.getElementById('login2FACode');
  
  if (passwordForm) passwordForm.style.display = 'none';
  if (twoFactorForm) twoFactorForm.style.display = 'block';
  if (twoFactorError) {
    twoFactorError.textContent = message || '';
    twoFactorError.style.display = message ? 'block' : 'none';
  }
  if (codeInput) {
    codeInput.value = '';
    codeInput.focus();
  }
}

function hide2FAInput() {
  pending2FACredentials = null;
  
  var passwordForm = document.getElementById('emailLoginForm');
  var twoFactorForm = document.getElementById('twoFactorLoginForm');
  
  if (passwordForm) passwordForm.style.display = 'block';
  if (twoFactorForm) twoFactorForm.style.display = 'none';
}

// Verify 2FA code and complete login
var verify2FABtn = document.getElementById('verify2FALoginBtn');
var cancel2FABtn = document.getElementById('cancel2FALogin');
var login2FACodeInput = document.getElementById('login2FACode');
var twoFactorLoginError = document.getElementById('twoFactorLoginError');

if (verify2FABtn) {
  verify2FABtn.addEventListener('click', function() {
    // Check if this is Google 2FA or email/password 2FA
    if (!pending2FACredentials && !pending2FAGoogle) {
      hide2FAInput();
      return;
    }
    
    var code = login2FACodeInput ? login2FACodeInput.value.trim() : '';
    
    if (!code || code.length !== 6 || !/^\d+$/.test(code)) {
      if (twoFactorLoginError) {
        twoFactorLoginError.textContent = t('auth.login.2fa_invalid_code');
        twoFactorLoginError.style.display = 'block';
      }
      return;
    }
    
    verify2FABtn.disabled = true;
    verify2FABtn.textContent = t('auth.login.2fa_verifying');
    if (twoFactorLoginError) twoFactorLoginError.style.display = 'none';
    
    // Determine which API endpoint to use
    var apiUrl = pending2FAGoogle ? 'api/verify-google-2fa.php' : 'api/auth-email.php';
    var requestBody = pending2FAGoogle 
      ? { totpCode: code }
      : {
          action: 'login',
          email: pending2FACredentials.email,
          password: pending2FACredentials.password,
          rememberMe: pending2FACredentials.rememberMe,
          totpCode: code
        };
    
    // Submit 2FA code
    fetch(apiUrl, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(requestBody),
      credentials: 'same-origin'
    })
    .then(function(response) { return response.json(); })
    .then(function(data) {
      if (data.success) {
        var completedCreds = pending2FACredentials;
        pending2FACredentials = null;
        // Save email login preference if this was email 2FA (not Google 2FA)
        if (!pending2FAGoogle) {
          setCookie('login_preference', 'email', 30);
        }
        pending2FAGoogle = false;
        var redirectUrl = data.redirect || 'main.php';
        // Offer the verified password to the browser's credential manager
        // (email/password 2FA only - Google sign-in has no password here).
        var done = function() { window.location.href = redirectUrl; };
        if (completedCreds && completedCreds.email && completedCreds.password) {
          offerPasswordSave(completedCreds.email, completedCreds.password).then(done, done);
        } else {
          done();
        }
      } else {
        verify2FABtn.disabled = false;
        verify2FABtn.textContent = t('auth.login.verify_and_sign_in');
        
        if (twoFactorLoginError) {
          twoFactorLoginError.textContent = data.message || t('auth.errors.invalid_2fa');
          twoFactorLoginError.style.display = 'block';
        }
        
        // Clear the code input for retry
        if (login2FACodeInput) {
          login2FACodeInput.value = '';
          login2FACodeInput.focus();
        }
      }
    })
    .catch(function() {
      verify2FABtn.disabled = false;
      verify2FABtn.textContent = t('auth.login.verify_and_sign_in');
      
      if (twoFactorLoginError) {
        twoFactorLoginError.textContent = t('auth.errors.generic');
        twoFactorLoginError.style.display = 'block';
      }
    });
  });
}

// Cancel 2FA and go back to password form
if (cancel2FABtn) {
  cancel2FABtn.addEventListener('click', function() {
    if (pending2FAGoogle) {
      // For Google 2FA, restore the main login page elements
      pending2FAGoogle = false;
      var googleWrapper = document.querySelector('.google-signin-wrapper');
      var emailToggle = document.querySelector('.email-signin-toggle');
      var loginDivider = document.querySelector('.login-divider');
      var twoFactorForm = document.getElementById('twoFactorLoginForm');
      var passwordLoginFormContainer = document.getElementById('passwordLoginForm');
      
      if (twoFactorForm) twoFactorForm.style.display = 'none';
      if (passwordLoginFormContainer) passwordLoginFormContainer.style.display = 'none';
      if (googleWrapper) googleWrapper.style.display = 'block';
      if (emailToggle) emailToggle.style.display = 'block';
      if (loginDivider) loginDivider.style.display = 'flex';
    } else {
      hide2FAInput();
    }
  });
}

// Allow Enter key to submit 2FA code
if (login2FACodeInput) {
  login2FACodeInput.addEventListener('keydown', function(e) {
    if (e.key === 'Enter') {
      e.preventDefault();
      if (verify2FABtn) verify2FABtn.click();
    }
  });
}
</script>
</body>
</html>
