<?php
/**
 * BAA (Business Associate Agreement) Acceptance Page
 * 
 * This is a full-screen blocking page that requires users to accept the BAA
 * before they can access any PHI-related features of the application.
 */

require_once __DIR__ . '/api/bootstrap.php';
require_once __DIR__ . '/api/session.php';
require_once __DIR__ . '/api/appConfig.php';
require_once __DIR__ . '/api/csrf.php';
require_once __DIR__ . '/api/security-headers.php';
require_once __DIR__ . '/api/plan-entitlements.php';
require_once __DIR__ . '/api/billing-bypass.php';
require_once __DIR__ . '/api/asset-url.php';
require_once __DIR__ . '/api/country-onboarding.php';

setSecurityHeaders();

// Generate CSRF token
$csrfToken = generateCsrfToken();

// Country preselection for the country-aware agreement flow. An explicit
// ?country=XX campaign parameter (from /ca/, /mx/ or a shared signup link)
// is remembered for the session; absent that, the Google load balancer's
// geo header may supply an estimate. Either way it only PRESELECTS the
// form's country field - the person must confirm or change it before
// submission.
$requestCountry = signupCountryFromRequest();
if ($requestCountry !== null) {
    $_SESSION['signup_country'] = $requestCountry;
}
$signupCountry = $_SESSION['signup_country'] ?? signupCountryEstimate();

// Region preselection for reload-driven country changes: when the person
// switches to a region whose agreement differs (e.g. CA -> QC needs the
// French package), the JS reloads with ?region= so the correct document
// renders server-side.
$requestRegion = isset($_GET['region']) ? trim((string)$_GET['region']) : '';

// Check if user is logged in
if (!isset($_SESSION['user']) || !isset($_SESSION['db_user_id'])) {
    header('Location: ' . $loginUrl);
    exit;
}

$userId = $_SESSION['db_user_id'];
$userEmail = $_SESSION['user_email'] ?? '';
$userName = $_SESSION['user_name'] ?? '';

// Determine whether this page is creating a new Practice or updating an
// existing one. Three cases are handled:
// 1. Explicit ?new=1 from the practice chooser/switcher -> new Practice.
// 2. User has no Practice memberships at all -> initial new-Practice onboarding.
// 3. User has at least one Practice membership -> update the current practice
//    if current_practice_id is set; otherwise require practice selection first.
//
// current_practice_id is intentionally left untouched on this page, so a
// partially completed or abandoned form does not orphan the session.
$practiceStmt = $pdo->prepare("SELECT 1 FROM practice_users WHERE user_id = :user_id LIMIT 1");
$practiceStmt->execute(['user_id' => $userId]);
$hasNoPractices = !$practiceStmt->fetch();
$isCreatingNewPractice = (isset($_GET['new']) && $_GET['new'] === '1') || $hasNoPractices;

// A Cancel action can safely return the user to whichever practice they
// were already on - this only applies when they already had a valid
// practice (i.e. they are creating an ADDITIONAL practice), never for a
// brand new user with nothing to cancel back to.
$cancelReturnPracticeId = null;
if ($isCreatingNewPractice && !empty($_SESSION['current_practice_id'])) {
    $cancelReturnPracticeId = (int)$_SESSION['current_practice_id'];
}

// Check if user already has a practice with accepted BAA. When explicitly
// creating a new practice, treat this as if there were no current
// practice for display purposes only - $_SESSION['current_practice_id']
// itself is not modified.
$hasBaaAccepted = false;
$practiceId = $isCreatingNewPractice ? null : ($_SESSION['current_practice_id'] ?? null);
$existingPracticeName = '';
$existingPracticeAddress = '';
$existingCountry = null;
$existingRegion = '';
$existingPostal = '';
$existingTimezone = '';

if ($practiceId) {
    try {
        $stmt = $pdo->prepare("SELECT baa_accepted, practice_name, practice_address, country_code, state_province, postal_code, timezone FROM practices WHERE id = :id");
        $stmt->execute(['id' => $practiceId]);
        $practice = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($practice) {
            if ($practice['baa_accepted']) {
                $hasBaaAccepted = true;
            }
            // Pre-populate form with existing practice data
            $existingPracticeName = $practice['practice_name'] ?? '';
            $existingPracticeAddress = $practice['practice_address'] ?? '';
            $existingCountry = countryNormalize($practice['country_code'] ?? '');
            $existingRegion = $practice['state_province'] ?? '';
            $existingPostal = $practice['postal_code'] ?? '';
            $existingTimezone = $practice['timezone'] ?? '';
        }
    } catch (PDOException $e) {
        // Column might not exist yet - try without BAA columns
        try {
            $stmt = $pdo->prepare("SELECT practice_name FROM practices WHERE id = :id");
            $stmt->execute(['id' => $practiceId]);
            $practice = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($practice) {
                $existingPracticeName = $practice['practice_name'] ?? '';
            }
        } catch (PDOException $e2) {
            // Ignore
        }
    }
}

// If BAA is already accepted, redirect to main
if ($hasBaaAccepted) {
    header('Location: main.php');
    exit;
}

// When creating an ADDITIONAL practice, check the user's own practice-count
// entitlement before showing the onboarding form. A subscription (and its
// practice-count limit) belongs to the subscription owner's account, not to
// any single practice — see api/plan-entitlements.php. This is a UX
// short-circuit only; api/accept-baa.php independently re-checks and is the
// authoritative enforcement point.
$entitlementBlocked = false;
$entitlement = null;
$upgradeUrl = null;
if ($isCreatingNewPractice) {
    $entitlementEmail = $_SESSION['user_email'] ?? ($_SESSION['user']['email'] ?? '');
    $entitlement = evaluatePracticeCreationEntitlement($pdo, $userId, $entitlementEmail);
    $entitlementBlocked = !$entitlement['allowed'];
}

// Build the upgrade call-to-action target. Upgrading uses the SAME in-app
// Billing/Checkout flow as the Billing menu item (api/create-checkout-session.php
// via the billing modal) - there is no separate upgrade path. Because this
// page can be reached from the practice chooser with no practice selected,
// route through select-practice.php first so main.php has a valid practice
// context and doesn't bounce back to the chooser.
if ($entitlementBlocked && !empty($entitlement['upgrade_target'])) {
    $upgradePracticeId = $cancelReturnPracticeId;
    if (!$upgradePracticeId) {
        try {
            $stmt = $pdo->prepare("
                SELECT practice_id
                FROM practice_users
                WHERE user_id = :user_id AND is_owner = 1
                ORDER BY practice_id ASC
                LIMIT 1
            ");
            $stmt->execute(['user_id' => $userId]);
            $ownedId = $stmt->fetchColumn();
            $upgradePracticeId = $ownedId ? (int)$ownedId : null;
        } catch (PDOException $e) {
            $upgradePracticeId = null;
        }
    }
    $upgradeUrl = $upgradePracticeId
        ? 'api/select-practice.php?practice_id=' . $upgradePracticeId . '&redirect=1&billing=1'
        : 'main.php?billing=1';
}

// Determine environment for visual cues
$envValue = $appConfig['environment'] ?? 'production';
$envClass = ($envValue === 'production') ? 'env-prod' : 'env-dev';
$appName = $appConfig['appName'] ?? 'Dental Case Manager';
$loginUrl = rtrim($appConfig['baseUrl'] ?? '', '/') . '/login.php';

// Current BAA version (the built-in US agreement - unchanged for US practices)
$baaVersion = usBaaAgreement()['version'];

// Country selection for the location section. The preselect comes from the
// signup campaign parameter, then the load-balancer geo estimate, then the
// practice's stored country; the person must still confirm it.
$formCountry = $existingCountry ?? $signupCountry ?? 'US';
if ($requestRegion !== '') {
    $existingRegion = $requestRegion;
}

// Per-country client configuration: region options + labels, postal labels
// + examples, timezone choices, preferred-locale default, and whether a
// governing agreement is configured. Built server-side so label strings
// stay translatable and no client-side guesswork is needed.
$allCountries = countryList();
$enabledLocales = [];
foreach (getSupportedLocales() as $locCode => $locMeta) {
    if (!empty($locMeta['enabled'])) {
        $enabledLocales[$locCode] = $locMeta['nativeName'] ?? $locMeta['name'] ?? $locCode;
    }
}

$countryClientConfig = [
    'locales' => $enabledLocales,
    'countries' => [],
];
$locationCountryKeys = array_merge(['US', 'CA', 'MX'], array_keys($allCountries));
$locationCountryKeys = array_values(array_unique($locationCountryKeys));
foreach ($locationCountryKeys as $cc) {
    $regions = onboardingRegions($cc)['options'];
    $agreement = agreementForCountry($cc, $cc === 'CA' ? $existingRegion : null);
    $countryClientConfig['countries'][$cc] = [
        'regions'         => $regions,
        'regionLabel'     => t('onboarding.location.region_' . strtolower($cc), [], t('onboarding.location.region_other')),
        'postalLabel'     => t('onboarding.location.postal_' . strtolower($cc), [], t('onboarding.location.postal_other')),
        'postalExample'   => t('onboarding.location.postal_example_' . strtolower($cc), [], t('onboarding.location.postal_example_other')),
        'timezones'       => onboardingTimezones($cc),
        'defaultLocale'   => onboardingDefaultLocale($cc),
        'agreement'       => $agreement === null ? null : [
            'id' => $agreement['id'], 'version' => $agreement['version'], 'builtin' => $agreement['builtin'],
        ],
    ];
}
// Generic fallback used for countries not enumerated above.
$countryClientConfig['fallback'] = [
    'regions'         => [],
    'regionLabel'     => t('onboarding.location.region_other'),
    'postalLabel'     => t('onboarding.location.postal_other'),
    'postalExample'   => t('onboarding.location.postal_example_other'),
    'timezones'       => onboardingTimezones(null),
    'defaultLocale'   => 'en-US',
    'agreement'       => null,
];

// Server-rendered agreement panel for a configured non-US agreement.
// Region-aware: Quebec resolves a dedicated French package; if it is not
// configured the person gets the early-access path instead of silently
// receiving English documents.
$nonUsAgreement = ($formCountry !== 'US') ? agreementForCountry($formCountry, $existingRegion) : null;

// Document language for the rendered package: Quebec always uses French;
// elsewhere the practice's selected preferred locale chooses the package's
// French variant when the file exists.
$agreementDocLanguage = 'en';
if ($formCountry === 'CA' && strtoupper($existingRegion) === 'QC') {
    $agreementDocLanguage = 'fr';
} elseif ($formCountry === 'MX') {
    $agreementDocLanguage = 'es';
} else {
    $reqLocale = $_SESSION['signup_locale'] ?? ($existingPracticeLocale ?? '');
    if (substr((string)$reqLocale, 0, 2) === 'fr') {
        $agreementDocLanguage = 'fr';
    }
}
if ($nonUsAgreement !== null) {
    $alternatePartial = $nonUsAgreement['partial_path'];
    if ($agreementDocLanguage !== 'en' && strpos($alternatePartial, '-fr') === false) {
        $frPath = preg_replace('/\.php$/', '-fr.php', $alternatePartial);
        if (is_file(__DIR__ . '/' . $frPath)) {
            $nonUsAgreement['partial_path'] = $frPath;
        }
    }
}

$analyticsSignupMethod = $_SESSION['analytics_signup_method'] ?? null;
unset($_SESSION['analytics_signup_method']);
?>
<!DOCTYPE html>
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
      <?php if ($analyticsSignupMethod === 'google'): ?>
      gtag('event', 'sign_up', { method: 'google' });
      <?php endif; ?>
    </script>
    
    <meta name="csrf-token" content="<?php echo htmlspecialchars($csrfToken); ?>">
    <title><?php echo t('onboarding.baa.title'); ?> - <?php echo htmlspecialchars($appName); ?></title>

    <!-- Favicon / App Icons -->
    <?php require __DIR__ . '/partials/brand-icons.php'; ?>
    <link rel="stylesheet" href="<?= appAssetUrl('css/app.css') ?>">
    <link rel="stylesheet" href="<?= appAssetUrl('css/toast.css') ?>">
    <style>
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }
        
        body {
            font-family: 'Inter', 'Noto Sans KR', -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif;
            background: linear-gradient(135deg, #1e3a5f 0%, #2d5a87 50%, #1e3a5f 100%);
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 20px;
        }
        
        .baa-container {
            background: white;
            border-radius: 16px;
            box-shadow: 0 25px 50px -12px rgba(0, 0, 0, 0.4);
            max-width: 800px;
            width: 100%;
            max-height: 95vh;
            display: flex;
            flex-direction: column;
            overflow: hidden;
        }
        
        .baa-header {
            background: linear-gradient(135deg, #1e3a5f 0%, #2d5a87 100%);
            color: white;
            padding: 32px;
            text-align: center;
        }
        
        .baa-header h1 {
            font-size: 1.75rem;
            font-weight: 700;
            margin-bottom: 8px;
        }
        
        .baa-header p {
            opacity: 0.9;
            font-size: 0.95rem;
        }
        
        .baa-header .shield-icon {
            width: 64px;
            height: 64px;
            background: rgba(255,255,255,0.15);
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            margin: 0 auto 16px;
        }
        
        .baa-header .shield-icon svg {
            width: 32px;
            height: 32px;
        }
        
        .baa-content {
            flex: 1;
            overflow-y: auto;
            padding: 32px;
        }
        
        .baa-intro {
            background: #f0f9ff;
            border: 1px solid #bae6fd;
            border-radius: 8px;
            padding: 16px;
            margin-bottom: 24px;
        }
        
        .baa-intro p {
            color: #0369a1;
            font-size: 0.9rem;
            line-height: 1.6;
        }
        
        .form-section {
            margin-bottom: 24px;
        }
        
        .form-section-title {
            font-size: 1rem;
            font-weight: 600;
            color: #1e293b;
            margin-bottom: 16px;
            padding-bottom: 8px;
            border-bottom: 2px solid #e2e8f0;
        }
        
        .form-group {
            margin-bottom: 16px;
        }
        
        .form-group label {
            display: block;
            font-weight: 500;
            color: #374151;
            margin-bottom: 6px;
            font-size: 0.9rem;
        }
        
        .form-group label .required {
            color: #dc2626;
        }
        
        .form-group input[type="text"],
        .form-group textarea {
            width: 100%;
            padding: 12px 14px;
            border: 1px solid #d1d5db;
            border-radius: 8px;
            font-size: 0.95rem;
            transition: border-color 0.2s, box-shadow 0.2s;
        }
        
        .form-group input[type="text"]:focus,
        .form-group textarea:focus {
            outline: none;
            border-color: #2563eb;
            box-shadow: 0 0 0 3px rgba(37, 99, 235, 0.1);
        }
        
        .form-group textarea {
            resize: vertical;
            min-height: 80px;
        }
        
        .form-group .help-text {
            font-size: 0.8rem;
            color: #6b7280;
            margin-top: 4px;
        }
        
        .baa-terms {
            background: #f8fafc;
            border: 1px solid #e2e8f0;
            border-radius: 8px;
            padding: 20px;
            max-height: 300px;
            overflow-y: auto;
            margin-bottom: 24px;
            font-size: 0.85rem;
            line-height: 1.7;
            color: #475569;
        }
        
        .baa-terms h3 {
            font-size: 1rem;
            color: #1e293b;
            margin: 16px 0 8px;
        }
        
        .baa-terms h3:first-child {
            margin-top: 0;
        }
        
        .baa-terms ul {
            margin: 8px 0;
            padding-left: 24px;
        }
        
        .baa-terms li {
            margin: 4px 0;
        }
        
        .checkbox-group {
            display: flex;
            align-items: flex-start;
            gap: 12px;
            padding: 16px;
            background: #fef3c7;
            border: 1px solid #fcd34d;
            border-radius: 8px;
            margin-bottom: 24px;
        }
        
        .checkbox-group input[type="checkbox"] {
            width: 20px;
            height: 20px;
            margin-top: 2px;
            cursor: pointer;
        }
        
        .checkbox-group label {
            font-size: 0.9rem;
            color: #92400e;
            cursor: pointer;
            line-height: 1.5;
        }

        .consent-note {
            font-size: 0.8rem;
            color: #64748b;
            margin: -8px 0 12px 32px;
            line-height: 1.5;
        }

        #consentSection .checkbox-group {
            background: #eff6ff;
            border-color: #bfdbfe;
        }

        #consentSection .checkbox-group label {
            color: #1e40af;
        }

        .baa-footer {
            padding: 24px 32px;
            background: #f8fafc;
            border-top: 1px solid #e2e8f0;
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 16px;
        }
        
        .baa-version {
            font-size: 0.8rem;
            color: #64748b;
        }
        
        .baa-actions {
            display: flex;
            gap: 12px;
        }
        
        .btn {
            padding: 12px 24px;
            border-radius: 8px;
            font-weight: 600;
            font-size: 0.95rem;
            cursor: pointer;
            transition: all 0.2s;
            border: none;
        }
        
        .btn-secondary {
            background: #e2e8f0;
            color: #475569;
        }
        
        .btn-secondary:hover {
            background: #cbd5e1;
        }
        
        .btn-primary {
            background: linear-gradient(135deg, #2563eb 0%, #1d4ed8 100%);
            color: white;
            box-shadow: 0 4px 14px rgba(37, 99, 235, 0.3);
        }
        
        .btn-primary:hover:not(:disabled) {
            transform: translateY(-1px);
            box-shadow: 0 6px 20px rgba(37, 99, 235, 0.4);
        }
        
        .btn-primary:disabled {
            opacity: 0.5;
            cursor: not-allowed;
        }
        
        .error-message {
            background: #fef2f2;
            border: 1px solid #fecaca;
            color: #dc2626;
            padding: 12px 16px;
            border-radius: 8px;
            margin-bottom: 16px;
            font-size: 0.9rem;
            display: none;
        }
        
        .success-message {
            background: #f0fdf4;
            border: 1px solid #bbf7d0;
            color: #16a34a;
            padding: 12px 16px;
            border-radius: 8px;
            margin-bottom: 16px;
            font-size: 0.9rem;
            display: none;
        }
        
        .loading-overlay {
            position: fixed;
            top: 0;
            left: 0;
            right: 0;
            bottom: 0;
            background: rgba(0,0,0,0.5);
            display: none;
            align-items: center;
            justify-content: center;
            z-index: 1000;
        }
        
        .loading-spinner {
            background: white;
            padding: 32px;
            border-radius: 12px;
            text-align: center;
        }
        
        .spinner {
            width: 40px;
            height: 40px;
            border: 4px solid #e2e8f0;
            border-top-color: #2563eb;
            border-radius: 50%;
            animation: spin 1s linear infinite;
            margin: 0 auto 16px;
        }
        
        @keyframes spin {
            to { transform: rotate(360deg); }
        }
        
        @media (max-width: 640px) {
            .baa-header {
                padding: 24px;
            }
            
            .baa-content {
                padding: 20px;
            }
            
            .baa-footer {
                flex-direction: column;
                padding: 20px;
            }
            
            .baa-actions {
                width: 100%;
                flex-direction: column;
            }
            
            .btn {
                width: 100%;
                text-align: center;
            }
        }
    </style>
</head>
<body class="<?php echo $envClass; ?>">
    <!-- Toast Container for notifications -->
    <div id="toastContainer" class="toast-container"></div>
    
    <div class="loading-overlay" id="loadingOverlay">
        <div class="loading-spinner">
            <div class="spinner"></div>
            <p><?php echo t('onboarding.baa.processing_agreement'); ?></p>
        </div>
    </div>
    
    <div class="baa-container">
        <div style="display: flex; justify-content: flex-end; margin-bottom: 8px;">
            <?php echo renderLanguageSelector('api/save-user-language.php', getResolvedLocale(), false, $csrfToken); ?>
        </div>
        <div class="baa-header">
            <div class="shield-icon">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/>
                </svg>
            </div>
            <h1 id="baaHeaderTitle"><?php
                // Non-US practices never see the HIPAA BAA named as their
                // agreement - the title follows the resolved agreement.
                echo $formCountry === 'US'
                    ? t('onboarding.baa.title')
                    : t('onboarding.location.agreement_title', [], 'Practice setup');
            ?></h1>
            <p id="baaHeaderSub"><?php echo $formCountry === 'US' ? t('onboarding.baa.hipaa_compliance_requirement') : t('onboarding.location.agreement_subtitle', [], 'Practice setup'); ?></p>
        </div>
        
        <div class="baa-content">
            <?php if ($entitlementBlocked): ?>
            <div class="baa-intro" style="background: #fef3c7; border-color: #fcd34d;">
                <p style="color: #92400e;">
                    <strong>Your <?php echo htmlspecialchars($entitlement['plan_name']); ?> plan <?php echo $entitlement['max_practices'] === null ? 'includes 5 practices' : 'allows ' . (int)$entitlement['max_practices'] . ' owned practice' . ($entitlement['max_practices'] === 1 ? '' : 's'); ?>.</strong>
                    You already own <?php echo (int)$entitlement['current_count']; ?>.<?php echo !empty($entitlement['upgrade_target']) ? ' To create another practice, upgrade your plan.' : ''; ?>
                </p>
            </div>

            <?php if ($entitlement['upgrade_target'] === 'control'): ?>
            <p style="margin: 24px 0; color: #374151; line-height: 1.6;">
                Upgrade to <strong>Control</strong> to own up to <?php echo getMaxOwnedPractices('control'); ?> practices under one account, plus advanced analytics and Recommendations.
            </p>
            <?php elseif ($entitlement['upgrade_target'] === 'scale'): ?>
            <p style="margin: 24px 0; color: #374151; line-height: 1.6;">
                Upgrade to <strong>Scale</strong> for 5 included practices under one account, with everything in Control plus support for additional practices as your organization grows.
            </p>
            <?php else: ?>
            <p style="margin: 24px 0; color: #374151; line-height: 1.6;">
                Your <?php echo htmlspecialchars($entitlement['plan_name']); ?> plan <?php echo $entitlement['max_practices'] === null ? 'includes 5 practices with additional practices billed separately' : 'supports up to ' . (int)$entitlement['max_practices'] . ' practices'; ?>. Please contact DentaTrak if you need additional practices.
            </p>
            <?php endif; ?>
            <?php else: ?>
            <div class="baa-intro">
                <p id="baaIntroText"><?php echo t('onboarding.baa.welcome_user', ['name' => htmlspecialchars($userName ?: 'there')]); ?> <?php echo $formCountry === 'US' ? t('onboarding.baa.intro_text') : t('onboarding.location.intro_text', [], t('onboarding.baa.intro_text')); ?></p>
                <?php if ($isCreatingNewPractice): ?>
                <p id="baaCreateIntro"><?php echo $formCountry === 'US' ? t('onboarding.practice.create_practice_intro') : t('onboarding.location.create_practice_intro', [], t('onboarding.practice.create_practice_intro')); ?></p>
                <?php endif; ?>
            </div>
            
            <div id="errorMessage" class="error-message"></div>
            <div id="successMessage" class="success-message"></div>
            
            <form id="baaForm" novalidate>
                <div class="form-section" id="orgTypeSection">
                    <div class="form-section-title"><?php echo t('onboarding.baa.organization_information_title', [], 'Organization Information'); ?></div>

                    <div class="form-group">
                        <label for="organizationType"><?php echo t('onboarding.baa.organization_type_label', [], 'Organization type'); ?> <span class="required">*</span></label>
                        <select id="organizationType" name="organizationType" style="width: 100%; padding: 12px 14px; border: 1px solid #d1d5db; border-radius: 8px; font-size: 0.95rem;">
                            <option value=""><?php echo t('onboarding.baa.organization_type_placeholder', [], 'Select an organization type'); ?></option>
                            <option value="dental_practice"><?php echo t('onboarding.baa.organization_type_dental_practice', [], 'Dental Practice'); ?></option>
                            <option value="dso"><?php echo t('onboarding.baa.organization_type_dso', [], 'DSO or Practice Management Organization'); ?></option>
                            <option value="lab"><?php echo t('onboarding.baa.organization_type_lab', [], 'Dental Laboratory'); ?></option>
                            <option value="other"><?php echo t('onboarding.baa.organization_type_other', [], 'Other'); ?></option>
                        </select>
                    </div>

                    <div class="form-group" id="otherOrgGroup" style="display: none;">
                        <label for="organizationTypeOther"><?php echo t('onboarding.baa.organization_type_other_label', [], 'Please describe your organization'); ?> <span class="required">*</span></label>
                        <input type="text" id="organizationTypeOther" name="organizationTypeOther" placeholder="<?php echo t('onboarding.baa.organization_type_other_placeholder', [], 'Briefly describe your organization'); ?>">
                    </div>

                    <div class="form-group" id="labNotice" style="display: none; background: #f0f9ff; border: 1px solid #bae6fd; border-radius: 8px; padding: 12px; color: #0369a1; font-size: 0.9rem; line-height: 1.5;">
                        <?php echo t('onboarding.baa.lab_participation_notice', [], 'Dental laboratories currently participate through invitations from subscribing dental practices. If you believe your organization needs an approved partnership arrangement, please contact support@dentatrak.com.'); ?>
                    </div>
                </div>

                <div class="form-section">
                    <div class="form-section-title"><?php echo t('onboarding.baa.practice_information_title', [], 'Practice Information'); ?></div>
                    
                    <div class="form-group">
                        <label for="legalName"><?php echo t('onboarding.baa.practice_name_label'); ?> <span class="required">*</span></label>
                        <input type="text" id="legalName" name="legalName" placeholder="<?php echo t('onboarding.baa.practice_name_placeholder', [], "Enter your practice's legal name"); ?>" value="<?php echo htmlspecialchars($existingPracticeName); ?>">
                        <p class="help-text"><?php echo t('onboarding.baa.legal_name_help'); ?></p>
                    </div>
                    
                    <div class="form-group">
                        <label for="practiceAddress"><?php echo t('onboarding.baa.practice_address_label'); ?> <span class="required">*</span></label>
                        <textarea id="practiceAddress" name="practiceAddress" placeholder="<?php echo t('onboarding.baa.practice_address_placeholder'); ?>"><?php echo htmlspecialchars($existingPracticeAddress); ?></textarea>
                        <p class="help-text"><?php echo t('onboarding.location.address_help', [], 'Street address and city'); ?></p>
                    </div>
                </div>

                <div class="form-section">
                    <div class="form-section-title"><?php echo t('onboarding.location.section_title', [], 'Practice Location'); ?></div>

                    <div class="form-group">
                        <label for="practiceCountry"><?php echo t('onboarding.location.country_label', [], 'Country'); ?> <span class="required">*</span></label>
                        <select id="practiceCountry" name="practiceCountry" style="width: 100%; padding: 12px 14px; border: 1px solid #d1d5db; border-radius: 8px; font-size: 0.95rem;">
                            <?php foreach ($allCountries as $cc => $cname): ?>
                            <option value="<?php echo $cc; ?>"<?php echo $cc === $formCountry ? ' selected' : ''; ?>><?php echo htmlspecialchars($cname); ?></option>
                            <?php endforeach; ?>
                        </select>
                        <p class="help-text"><?php echo t('onboarding.location.country_help', [], 'Confirm the country where this practice is located. It determines the governing agreement.'); ?></p>
                    </div>

                    <div class="form-group" id="regionSelectGroup">
                        <label for="practiceRegion" id="practiceRegionLabel"><?php echo t('onboarding.location.region_us', [], 'State'); ?> <span class="required">*</span></label>
                        <select id="practiceRegion" name="practiceRegion" style="width: 100%; padding: 12px 14px; border: 1px solid #d1d5db; border-radius: 8px; font-size: 0.95rem;"></select>
                        <input type="text" id="practiceRegionText" name="practiceRegionText" style="display: none; width: 100%; padding: 12px 14px; border: 1px solid #d1d5db; border-radius: 8px; font-size: 0.95rem;" value="<?php echo htmlspecialchars($existingRegion); ?>">
                    </div>

                    <div class="form-group">
                        <label for="practicePostal" id="practicePostalLabel"><?php echo t('onboarding.location.postal_us', [], 'ZIP code'); ?> <span class="required">*</span></label>
                        <input type="text" id="practicePostal" name="practicePostal" value="<?php echo htmlspecialchars($existingPostal); ?>" placeholder="">
                        <p class="help-text" id="practicePostalHelp"></p>
                    </div>

                    <div class="form-group">
                        <label for="practiceLocale"><?php echo t('onboarding.location.locale_label', [], 'Preferred language'); ?> <span class="required">*</span></label>
                        <select id="practiceLocale" name="practiceLocale" style="width: 100%; padding: 12px 14px; border: 1px solid #d1d5db; border-radius: 8px; font-size: 0.95rem;">
                            <?php foreach ($enabledLocales as $locCode => $locName): ?>
                            <option value="<?php echo htmlspecialchars($locCode); ?>"><?php echo htmlspecialchars($locName); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="form-group">
                        <label for="practiceTimezone"><?php echo t('onboarding.location.timezone_label', [], 'Time zone'); ?> <span class="required">*</span></label>
                        <select id="practiceTimezone" name="practiceTimezone" style="width: 100%; padding: 12px 14px; border: 1px solid #d1d5db; border-radius: 8px; font-size: 0.95rem;"></select>
                    </div>
                </div>

                <div class="form-section">
                    <div class="form-section-title"><?php echo t('onboarding.baa.authorized_signer_title', [], 'Authorized Signer'); ?></div>
                    
                    <div class="form-group">
                        <label for="signerName"><?php echo t('onboarding.baa.signer_name_label'); ?> <span class="required">*</span></label>
                        <input type="text" id="signerName" name="signerName" placeholder="<?php echo t('onboarding.baa.signer_name_placeholder'); ?>">
                    </div>
                    
                    <div class="form-group">
                        <label for="signerTitle"><?php echo t('onboarding.baa.signer_title_label'); ?> <span class="required">*</span></label>
                        <input type="text" id="signerTitle" name="signerTitle" placeholder="<?php echo t('onboarding.baa.signer_title_placeholder'); ?>">
                    </div>
                </div>
                
                <div class="form-section" id="usAgreementSection">
                    <div class="form-section-title"><?php echo t('onboarding.baa.terms_title'); ?></div>

                    <div class="baa-terms">
                        <h3>1. Purpose</h3>
                        <p>This Business Associate Agreement ("Agreement") establishes the terms under which <?php echo htmlspecialchars($appName); ?> ("Business Associate") will handle Protected Health Information ("PHI") on behalf of your practice ("Covered Entity").</p>
                        
                        <h3>2. Definitions</h3>
                        <p>Terms used in this Agreement shall have the same meaning as defined in the HIPAA Rules (45 CFR Parts 160 and 164).</p>
                        
                        <h3>3. Obligations of Business Associate</h3>
                        <p>Business Associate agrees to:</p>
                        <ul>
                            <li>Not use or disclose PHI other than as permitted or required by this Agreement or as required by law</li>
                            <li>Use appropriate safeguards to prevent unauthorized use or disclosure of PHI</li>
                            <li>Report any unauthorized use or disclosure of PHI</li>
                            <li>Ensure subcontractors agree to the same restrictions</li>
                            <li>Make PHI available to individuals as required by HIPAA</li>
                            <li>Make records available to the Secretary of HHS for compliance review</li>
                            <li>Return or destroy PHI upon termination of this Agreement</li>
                        </ul>
                        
                        <h3>4. Permitted Uses and Disclosures</h3>
                        <p>Business Associate may use or disclose PHI:</p>
                        <ul>
                            <li>To perform services as specified in the Terms of Service</li>
                            <li>For proper management and administration of Business Associate</li>
                            <li>To provide data aggregation services</li>
                            <li>As required by law</li>
                        </ul>
                        
                        <h3>5. Security</h3>
                        <p>Business Associate maintains a signed Business Associate Agreement with Google Cloud Platform, where your data is stored. Business Associate implements industry-standard security measures including encryption in transit and at rest.</p>
                        
                        <h3>6. Breach Notification</h3>
                        <p>Business Associate will notify Covered Entity of any breach of unsecured PHI without unreasonable delay and no later than 60 days after discovery.</p>
                        
                        <h3>7. Term and Termination</h3>
                        <p>This Agreement is effective upon acceptance and continues until terminated. Upon termination, Business Associate will return or destroy all PHI, or if infeasible, extend protections indefinitely.</p>
                        
                        <h3>8. Governing Law</h3>
                        <p>This Agreement shall be governed by the laws of the State of Georgia and interpreted to permit compliance with HIPAA.</p>
                    </div>
                </div>

                <div class="form-section" id="customAgreementSection" style="display: none;">
                    <div class="form-section-title"><?php echo t('onboarding.baa.terms_title'); ?></div>
                    <div class="baa-terms" id="customAgreementBody">
                        <?php
                        // Configured non-US agreement document (env-provided
                        // partial). Only rendered when one is configured for
                        // the currently preselected country; JS re-selects the
                        // correct panel if the person changes country.
                        if ($nonUsAgreement !== null && !$nonUsAgreement['builtin']) {
                            include $nonUsAgreement['partial_path'];
                        }
                        ?>
                    </div>
                </div>

                <div class="form-section" id="earlyAccessSection" style="display: none;">
                    <div class="form-section-title"><?php echo t('onboarding.early_access.section_title', [], 'Early access'); ?></div>
                    <div class="baa-intro" style="background: #fef3c7; border-color: #fcd34d;">
                        <p style="color: #92400e;" id="earlyAccessNotice"><?php echo t('onboarding.early_access.notice', [], 'An approved practice agreement for the selected country is not available yet. Submit an early-access request and we will contact you as soon as it is ready.'); ?></p>
                    </div>
                    <div class="baa-intro">
                        <p><?php echo t('onboarding.early_access.demo_notice', [], 'You can also explore DentaTrak right away with a demo practice containing only sample data - no real patient cases.'); ?></p>
                    </div>
                </div>

                <div class="checkbox-group">
                    <input type="checkbox" id="authorizedToBind" name="authorizedToBind">
                    <label for="authorizedToBind">
                        <strong><?php echo t('onboarding.baa.authorized_to_bind_label'); ?></strong> <?php echo t('onboarding.baa.authorized_to_bind_text'); ?>
                    </label>
                </div>

                <div id="consentSection" style="display: none;">
                    <div class="consent-note" id="consentSeparationNote"><?php echo t('onboarding.consent.separation_note', [], 'Consent notices below are recorded separately from acceptance of the agreement.'); ?></div>

                    <div class="checkbox-group" id="privacyAckGroup">
                        <input type="checkbox" id="privacyAck" name="privacyAck">
                        <label for="privacyAck"><?php echo t('onboarding.consent.privacy_ack', [], 'I acknowledge that I have reviewed the privacy notice.'); ?></label>
                    </div>

                    <div class="checkbox-group" id="sensitiveConsentGroup" style="display: none;">
                        <input type="checkbox" id="sensitiveConsent" name="sensitiveConsent">
                        <label for="sensitiveConsent"><?php echo t('onboarding.consent.sensitive_data', [], 'I expressly consent to the processing of sensitive personal data as described in the privacy notice.'); ?></label>
                    </div>

                    <div id="quebecFields" style="display: none;">
                        <div class="consent-note"><?php echo t('onboarding.consent.quebec_language', [], 'You have been offered this agreement in French and English and choose to proceed in the selected language.'); ?></div>
                        <div class="form-grid">
                            <div class="form-group">
                                <label for="privacyOfficerName" id="privacyOfficerNameLabel"><?php echo t('onboarding.consent.officer_name_label', [], 'Privacy officer name'); ?></label>
                                <input type="text" id="privacyOfficerName" name="privacyOfficerName" maxlength="200" autocomplete="off">
                            </div>
                            <div class="form-group">
                                <label for="privacyOfficerEmail" id="privacyOfficerEmailLabel"><?php echo t('onboarding.consent.officer_email_label', [], 'Privacy officer email'); ?></label>
                                <input type="email" id="privacyOfficerEmail" name="privacyOfficerEmail" maxlength="200" autocomplete="off">
                            </div>
                        </div>
                    </div>
                </div>

            </form>
            <?php endif; ?>
        </div>
        
        <div class="baa-footer" data-entitlement-blocked="<?php echo $entitlementBlocked ? '1' : '0'; ?>">
            <div class="baa-version"><?php echo $entitlementBlocked ? '' : t('onboarding.baa.version_label', ['version' => htmlspecialchars($baaVersion)]); ?></div>
            <div class="baa-actions">
                <?php if ($entitlementBlocked): ?>
                    <?php if ($cancelReturnPracticeId): ?>
                    <a href="api/select-practice.php?practice_id=<?php echo $cancelReturnPracticeId; ?>&redirect=1" class="btn btn-secondary"><?php echo t('onboarding.baa.back_to_practice'); ?></a>
                    <?php else: ?>
                    <a href="main.php" class="btn btn-secondary"><?php echo t('onboarding.baa.back_to_dashboard'); ?></a>
                    <?php endif; ?>
                    <?php if (!empty($entitlement['upgrade_target']) && $upgradeUrl): ?>
                    <a href="<?php echo htmlspecialchars($upgradeUrl); ?>" class="btn btn-primary" id="upgradeBtn"><?php echo t('billing.upgrade.to_control', ['plan' => htmlspecialchars(getPlanDisplayName($entitlement['upgrade_target']))]); ?></a>
                    <?php else: ?>
                    <a href="mailto:feedback@dentatrak.com?subject=Practice%20limit%20reached" class="btn btn-primary" id="upgradeBtn"><?php echo t('onboarding.baa.contact_support'); ?></a>
                    <?php endif; ?>
                <?php elseif ($cancelReturnPracticeId): ?>
                <a href="api/select-practice.php?practice_id=<?php echo $cancelReturnPracticeId; ?>&redirect=1" class="btn btn-secondary"><?php echo t('common.cancel'); ?></a>
                <?php else: ?>
                <button type="button" class="btn btn-secondary" onclick="window.location.href='api/logout.php'"><?php echo t('onboarding.baa.sign_out'); ?></button>
                <?php endif; ?>
                <?php if (!$entitlementBlocked): ?>
                <button type="submit" form="baaForm" class="btn btn-primary" id="acceptBtn" disabled><?php echo t('onboarding.baa.accept_agreement'); ?></button>
                <button type="button" class="btn btn-primary" id="demoBtn" style="display: none;"><?php echo t('onboarding.early_access.demo_button', [], 'Try the demo with sample data'); ?></button>
                <button type="button" class="btn btn-secondary" id="earlyAccessBtn" style="display: none;"><?php echo t('onboarding.early_access.request_button', [], 'Request early access'); ?></button>
                <?php endif; ?>
            </div>
        </div>
    </div>
    
    <script src="<?= appAssetUrl('js/toast.js') ?>"></script>
    <?php require_once __DIR__ . '/api/auth-timeout-script.php'; ?>
    <script>
        var IS_CREATING_NEW_PRACTICE = <?php echo $isCreatingNewPractice ? 'true' : 'false'; ?>;
        var ENTITLEMENT_BLOCKED = <?php echo $entitlementBlocked ? 'true' : 'false'; ?>;
        document.addEventListener('DOMContentLoaded', function() {
            // Initialize Toast system
            if (typeof Toast !== 'undefined') {
                Toast.init();
            }
            if (ENTITLEMENT_BLOCKED) {
                // No form rendered in this state - nothing else to wire up.
                return;
            }
            const form = document.getElementById('baaForm');
            const acceptBtn = document.getElementById('acceptBtn');
            const authorizedCheckbox = document.getElementById('authorizedToBind');
            const errorMessage = document.getElementById('errorMessage');
            const successMessage = document.getElementById('successMessage');
            const loadingOverlay = document.getElementById('loadingOverlay');
            
            const organizationType = document.getElementById('organizationType');
            const organizationTypeOther = document.getElementById('organizationTypeOther');
            const otherOrgGroup = document.getElementById('otherOrgGroup');
            const labNotice = document.getElementById('labNotice');

            /* ---------------------------------------------------------- *
             * Country-aware onboarding
             * ---------------------------------------------------------- */
            const COUNTRY_CONFIG = <?php echo json_encode($countryClientConfig, JSON_UNESCAPED_UNICODE); ?>;
            const INITIAL_COUNTRY = <?php echo json_encode($formCountry); ?>;
            const EXISTING_REGION = <?php echo json_encode($existingRegion); ?>;
            const EXISTING_TIMEZONE = <?php echo json_encode($existingTimezone); ?>;
            const CONFIGURED_AGREEMENT_COUNTRY = <?php echo json_encode($nonUsAgreement ? $formCountry : null); ?>;
            const EARLY_ACCESS_NOTICE = <?php echo json_encode(t('onboarding.early_access.notice', [], 'An approved practice agreement for the selected country is not available yet. Submit an early-access request and we will contact you as soon as it is ready.')); ?>;
            const QUEBEC_NOTICE = <?php echo json_encode(t('onboarding.early_access.quebec_notice', [], 'DentaTrak is not yet available to practices located in Quebec. You can request early access and we will contact you when Quebec becomes available, or explore the demo with sample data only - no real patient information.')); ?>;

            const countrySelect = document.getElementById('practiceCountry');
            const regionSelect = document.getElementById('practiceRegion');
            const regionText = document.getElementById('practiceRegionText');
            const regionLabel = document.getElementById('practiceRegionLabel');
            const postalInput = document.getElementById('practicePostal');
            const postalLabel = document.getElementById('practicePostalLabel');
            const postalHelp = document.getElementById('practicePostalHelp');
            const localeSelect = document.getElementById('practiceLocale');
            const timezoneSelect = document.getElementById('practiceTimezone');
            const usAgreementSection = document.getElementById('usAgreementSection');
            const customAgreementSection = document.getElementById('customAgreementSection');
            const earlyAccessSection = document.getElementById('earlyAccessSection');
            const checkboxGroup = document.querySelector('.checkbox-group');
            const demoBtn = document.getElementById('demoBtn');
            const earlyAccessBtn = document.getElementById('earlyAccessBtn');
            const versionLabel = document.querySelector('.baa-version');
            const requiredMark = ' <span class="required">*</span>';

            let localeDirty = false;
            let timezoneDirty = false;

            function countryConfig(code) {
                return COUNTRY_CONFIG.countries[code] || COUNTRY_CONFIG.fallback;
            }

            function regionValue() {
                return regionSelect.style.display === 'none' ? regionText.value.trim() : regionSelect.value;
            }

            function browserTimezone() {
                try { return Intl.DateTimeFormat().resolvedOptions().timeZone || ''; } catch (e) { return ''; }
            }

            function populateTimezoneSelect(cfg, preferred) {
                const zones = cfg.timezones.slice();
                const detected = browserTimezone();
                if (detected && zones.indexOf(detected) === -1) {
                    zones.unshift(detected);
                }
                timezoneSelect.innerHTML = '';
                zones.forEach(function (tz) {
                    const opt = document.createElement('option');
                    opt.value = tz;
                    opt.textContent = tz.replace(/_/g, ' ');
                    timezoneSelect.appendChild(opt);
                });
                const target = preferred || detected || cfg.timezones[0];
                if (zones.indexOf(target) !== -1) {
                    timezoneSelect.value = target;
                }
            }

            function applyCountry(code, opts) {
                opts = opts || {};
                const cfg = countryConfig(code);
                const agreement = cfg.agreement;

                // Region: select when the country has a bundled list, free text otherwise.
                regionLabel.innerHTML = cfg.regionLabel + requiredMark;
                if (cfg.regions && Object.keys(cfg.regions).length) {
                    regionSelect.innerHTML = '';
                    Object.keys(cfg.regions).forEach(function (rc) {
                        const opt = document.createElement('option');
                        opt.value = rc;
                        opt.textContent = cfg.regions[rc];
                        regionSelect.appendChild(opt);
                    });
                    regionSelect.style.display = '';
                    regionText.style.display = 'none';
                    if (opts.region && cfg.regions[opts.region]) {
                        regionSelect.value = opts.region;
                    }
                } else {
                    regionSelect.style.display = 'none';
                    regionText.style.display = '';
                    if (opts.region) {
                        regionText.value = opts.region;
                    }
                }

                // Postal code label + format example.
                postalLabel.innerHTML = cfg.postalLabel + requiredMark;
                postalHelp.textContent = cfg.postalExample || '';

                // Time zone + language defaults (only while untouched).
                if (!timezoneDirty || opts.timezone) {
                    populateTimezoneSelect(cfg, opts.timezone);
                }
                if (!localeDirty) {
                    // The country's locale default wins over the session
                    // fallback - a fresh session's en-US is not a real
                    // choice. A manually selected locale (localeDirty) is
                    // preserved across country changes.
                    localeSelect.value = cfg.defaultLocale;
                }

                // Agreement panels: the US BAA never appears for non-US
                // practices; countries without a configured agreement get
                // the early-access panel instead of an accept button.
                const isUs = !!agreement && agreement.builtin === true;
                const hasAgreement = !!agreement;

                // Header + intro never present the US HIPAA BAA as the
                // governing agreement for a non-US practice.
                const headerTitle = document.getElementById('baaHeaderTitle');
                const headerSub = document.getElementById('baaHeaderSub');
                const introText = document.getElementById('baaIntroText');
                if (headerTitle) {
                    headerTitle.textContent = isUs
                        ? <?php echo json_encode(t('onboarding.baa.title')); ?>
                        : <?php echo json_encode(t('onboarding.location.agreement_title', [], 'Practice setup')); ?>;
                }
                if (headerSub) {
                    headerSub.textContent = isUs
                        ? <?php echo json_encode(t('onboarding.baa.hipaa_compliance_requirement')); ?>
                        : <?php echo json_encode(t('onboarding.location.agreement_subtitle', [], 'Practice setup')); ?>;
                }
                if (introText) {
                    const welcomePrefix = <?php echo json_encode(t('onboarding.baa.welcome_user', ['name' => htmlspecialchars($userName ?: 'there')])); ?> + ' ';
                    introText.textContent = welcomePrefix + (isUs
                        ? <?php echo json_encode(t('onboarding.baa.intro_text')); ?>
                        : <?php echo json_encode(t('onboarding.location.intro_text', [], t('onboarding.baa.intro_text'))); ?>);
                }
                const createIntro = document.getElementById('baaCreateIntro');
                if (createIntro) {
                    createIntro.textContent = isUs
                        ? <?php echo json_encode(t('onboarding.practice.create_practice_intro')); ?>
                        : <?php echo json_encode(t('onboarding.location.create_practice_intro', [], t('onboarding.practice.create_practice_intro'))); ?>;
                }

                usAgreementSection.style.display = isUs ? '' : 'none';
                customAgreementSection.style.display = (!isUs && hasAgreement) ? '' : 'none';
                earlyAccessSection.style.display = hasAgreement ? 'none' : '';
                const earlyNotice = document.getElementById('earlyAccessNotice');
                if (earlyNotice) {
                    // Quebec is excluded from self-service launch: the
                    // confirmed practice province drives this message, not
                    // the visitor's IP or browser country.
                    earlyNotice.textContent = (!hasAgreement && code === 'CA'
                        && regionValue().toUpperCase() === 'QC')
                        ? QUEBEC_NOTICE : EARLY_ACCESS_NOTICE;
                }

                // Consent notices: shown for every non-US configured
                // agreement (consent stays separate from contract
                // acceptance); Mexico adds the sensitive-data declaration;
                // Quebec adds the language-choice note + privacy officer.
                const consentSection = document.getElementById('consentSection');
                const sensitiveConsentGroup = document.getElementById('sensitiveConsentGroup');
                const quebecFields = document.getElementById('quebecFields');
                if (consentSection) {
                    consentSection.style.display = (!isUs && hasAgreement) ? '' : 'none';
                }
                if (sensitiveConsentGroup) {
                    sensitiveConsentGroup.style.display = (code === 'MX' && hasAgreement) ? '' : 'none';
                }
                if (quebecFields) {
                    quebecFields.style.display = (code === 'CA' && regionValue().toUpperCase() === 'QC' && hasAgreement) ? '' : 'none';
                }
                if (checkboxGroup) {
                    checkboxGroup.style.display = hasAgreement ? '' : 'none';
                }
                acceptBtn.style.display = hasAgreement ? '' : 'none';
                if (demoBtn) demoBtn.style.display = hasAgreement ? 'none' : '';
                if (earlyAccessBtn) earlyAccessBtn.style.display = hasAgreement ? 'none' : '';
                if (versionLabel) {
                    versionLabel.textContent = hasAgreement
                        ? <?php echo json_encode(t('onboarding.location.agreement_version', [], t('onboarding.baa.version_label'))); ?>.replace('{version}', agreement.version)
                        : '';
                }
                updateAcceptButton();
            }

            countrySelect.addEventListener('change', function () {
                const code = this.value;
                const cfg = countryConfig(code);
                // A configured non-US agreement is server-rendered for one
                // specific country - reload so the correct document renders.
                if (cfg.agreement && !cfg.agreement.builtin && code !== CONFIGURED_AGREEMENT_COUNTRY) {
                    const params = new URLSearchParams(window.location.search);
                    params.set('country', code);
                    window.location.search = params.toString();
                    return;
                }
                applyCountry(code, {});
            });

            // For Canada the selected region decides which agreement
            // document is correct (Quebec needs the French package; if the
            // owner has not configured it the person must see early access,
            // not the English package). Reload so the server renders the
            // right panel instead of trusting a client-side swap. In every
            // other country the region never changes the agreement, so the
            // form must be left exactly as it is.
            regionSelect.addEventListener('change', function () {
                if (countrySelect.value !== 'CA') {
                    return;
                }
                const params = new URLSearchParams(window.location.search);
                params.set('country', 'CA');
                params.set('region', this.value);
                window.location.search = params.toString();
            });
            regionText.addEventListener('change', function () { applyCountry(countrySelect.value, {}); });

            ['privacyAck', 'sensitiveConsent'].forEach(function (id) {
                const el = document.getElementById(id);
                if (el) el.addEventListener('change', updateAcceptButton);
            });

            localeSelect.addEventListener('change', function () { localeDirty = true; });
            timezoneSelect.addEventListener('change', function () { timezoneDirty = true; });
            regionText.addEventListener('input', function () { this.style.borderColor = ''; this.style.boxShadow = ''; });

            function updateAcceptButton() {
                const orgOk = !IS_CREATING_NEW_PRACTICE || (organizationType.value && (organizationType.value !== 'other' || organizationTypeOther.value.trim()));
                let consentOk = true;
                const consentSection = document.getElementById('consentSection');
                if (consentSection && consentSection.style.display !== 'none') {
                    consentOk = document.getElementById('privacyAck').checked;
                    const sensitiveGroup = document.getElementById('sensitiveConsentGroup');
                    if (sensitiveGroup && sensitiveGroup.style.display !== 'none') {
                        consentOk = consentOk && document.getElementById('sensitiveConsent').checked;
                    }
                }
                acceptBtn.disabled = !(authorizedCheckbox.checked && orgOk && consentOk);
            }

            // Show/hide lab notice and other description based on selection
            organizationType.addEventListener('change', function() {
                labNotice.style.display = (this.value === 'lab') ? 'block' : 'none';
                otherOrgGroup.style.display = (this.value === 'other') ? 'block' : 'none';
                if (this.value !== 'other') {
                    organizationTypeOther.value = '';
                }
                updateAcceptButton();
            });

            organizationTypeOther.addEventListener('input', updateAcceptButton);

            // Enable/disable accept button based on checkboxes and organization type
            authorizedCheckbox.addEventListener('change', updateAcceptButton);

            // Initial render for the resolved preselection (campaign URL
            // country > load-balancer estimate > stored/US default). The
            // person still confirms or changes it before submitting.
            applyCountry(INITIAL_COUNTRY, {
                region: EXISTING_REGION,
                timezone: EXISTING_TIMEZONE
            });

            // Clear error highlighting when users interact with fields
            const fieldIds = ['legalName', 'practiceAddress', 'signerName', 'signerTitle', 'organizationType', 'organizationTypeOther', 'practiceCountry', 'practiceRegion', 'practiceRegionText', 'practicePostal', 'practiceTimezone', 'practiceLocale'];
            fieldIds.forEach(fieldId => {
                const field = document.getElementById(fieldId);
                if (!field) return;
                field.addEventListener('input', function() {
                    this.style.borderColor = '';
                    this.style.boxShadow = '';
                });
                field.addEventListener('focus', function() {
                    this.style.borderColor = '';
                    this.style.boxShadow = '';
                });
                field.addEventListener('change', function() {
                    this.style.borderColor = '';
                    this.style.boxShadow = '';
                });
            });

            // Form validation with enhanced feedback
            function validateForm() {
                const fields = [
                    { id: 'legalName', name: t('onboarding.baa.practice_name_label'), value: document.getElementById('legalName').value.trim() },
                    { id: 'practiceAddress', name: t('onboarding.baa.practice_address_label'), value: document.getElementById('practiceAddress').value.trim() },
                    { id: 'practiceCountry', name: t('onboarding.location.country_label'), value: countrySelect.value },
                    { id: (regionSelect.style.display === 'none' ? 'practiceRegionText' : 'practiceRegion'), name: countryConfig(countrySelect.value).regionLabel, value: regionValue() },
                    { id: 'practicePostal', name: countryConfig(countrySelect.value).postalLabel, value: postalInput.value.trim() },
                    { id: 'practiceTimezone', name: t('onboarding.location.timezone_label'), value: timezoneSelect.value },
                    { id: 'practiceLocale', name: t('onboarding.location.locale_label'), value: localeSelect.value },
                    { id: 'signerName', name: t('onboarding.baa.signer_name_label'), value: document.getElementById('signerName').value.trim() },
                    { id: 'signerTitle', name: t('onboarding.baa.signer_title_label'), value: document.getElementById('signerTitle').value.trim() }
                ];

                if (IS_CREATING_NEW_PRACTICE) {
                    fields.push({ id: 'organizationType', name: t('onboarding.baa.organization_type_label', [], 'Organization type'), value: organizationType.value });
                    if (organizationType.value === 'other') {
                        fields.push({ id: 'organizationTypeOther', name: t('onboarding.baa.organization_type_other_label', [], 'Organization description'), value: organizationTypeOther.value.trim() });
                    }
                }

                // Clear previous error styles
                fields.forEach(field => {
                    const element = document.getElementById(field.id);
                    element.style.borderColor = '';
                    element.style.boxShadow = '';
                });

                // Check each required field
                for (const field of fields) {
                    if (!field.value) {
                        // Highlight the empty field
                        const element = document.getElementById(field.id);
                        element.style.borderColor = '#dc2626';
                        element.style.boxShadow = '0 0 0 3px rgba(220, 38, 38, 0.1)';
                        element.focus();

                        return {
                            title: t('onboarding.baa.required_field_title'),
                            message: t('onboarding.baa.required_field_message', {field: field.name})
                        };
                    }
                }

                // Check authorization checkbox (only when an agreement is
                // being accepted - the early-access panel has none)
                if (checkboxGroup.style.display !== 'none' && !authorizedCheckbox.checked) {
                    return {
                        title: t('onboarding.baa.authorization_required_title'),
                        message: t('onboarding.baa.authorization_required_message')
                    };
                }

                return null;
            }

            function isQuebecSelected() {
                return countrySelect.value === 'CA' && regionValue().toUpperCase() === 'QC';
            }

            function collectConsentFlags() {
                const consentSection = document.getElementById('consentSection');
                if (!consentSection || consentSection.style.display === 'none') return null;
                const flags = {
                    privacy_acknowledged: document.getElementById('privacyAck').checked,
                    language_choice: localeSelect.value
                };
                if (document.getElementById('sensitiveConsentGroup').style.display !== 'none') {
                    flags.sensitive_declared = document.getElementById('sensitiveConsent').checked;
                }
                if (isQuebecSelected()) {
                    const on = document.getElementById('privacyOfficerName').value.trim();
                    const oe = document.getElementById('privacyOfficerEmail').value.trim();
                    if (on) flags.privacy_officer_name = on;
                    if (oe) flags.privacy_officer_email = oe;
                }
                return flags;
            }

            function collectLocationData() {
                const cfg = countryConfig(countrySelect.value);
                return {
                    legalName: document.getElementById('legalName').value.trim(),
                    practiceAddress: document.getElementById('practiceAddress').value.trim(),
                    signerName: document.getElementById('signerName').value.trim(),
                    signerTitle: document.getElementById('signerTitle').value.trim(),
                    countryCode: countrySelect.value,
                    stateProvince: regionValue(),
                    postalCode: postalInput.value.trim(),
                    timezone: timezoneSelect.value,
                    preferredLocale: localeSelect.value,
                    agreementId: cfg.agreement ? cfg.agreement.id : null,
                    agreementVersion: cfg.agreement ? cfg.agreement.version : null,
                    consentFlags: collectConsentFlags()
                };
            }

            function collectOrgTypeData() {
                if (!IS_CREATING_NEW_PRACTICE) return {};
                return {
                    organizationType: organizationType.value,
                    organizationTypeOther: organizationType.value === 'other' ? organizationTypeOther.value.trim() : null
                };
            }

            // Early-access request / sample-data demo for countries without
            // a configured agreement. Never creates a practice under the US
            // BAA - it only records the request and optionally seeds a
            // clearly-flagged demo practice.
            async function submitEarlyAccess(wantDemo) {
                const validationError = validateForm();
                if (validationError) {
                    if (typeof Toast !== 'undefined') {
                        Toast.error(validationError.title, validationError.message);
                    } else {
                        errorMessage.textContent = validationError.message;
                        errorMessage.style.display = 'block';
                    }
                    return;
                }
                errorMessage.style.display = 'none';
                loadingOverlay.style.display = 'flex';
                const data = collectLocationData();
                Object.assign(data, collectOrgTypeData());
                data.wantDemo = !!wantDemo;
                data.new = IS_CREATING_NEW_PRACTICE;
                try {
                    const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';
                    const response = await fetch('api/early-access.php', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf },
                        body: JSON.stringify(data)
                    });
                    const result = await response.json();
                    loadingOverlay.style.display = 'none';
                    if (result.success && result.demo_created) {
                        if (typeof Toast !== 'undefined') {
                            Toast.success(t('onboarding.early_access.demo_ready_title'), t('onboarding.early_access.demo_ready_message'));
                        }
                        setTimeout(function () { window.location.href = 'main.php'; }, 1200);
                    } else if (result.success) {
                        if (typeof Toast !== 'undefined') {
                            Toast.success(t('onboarding.early_access.received_title'), t('onboarding.early_access.received_message'));
                        } else {
                            successMessage.textContent = t('onboarding.early_access.received_message');
                            successMessage.style.display = 'block';
                        }
                        if (demoBtn) demoBtn.disabled = true;
                        if (earlyAccessBtn) earlyAccessBtn.disabled = true;
                    } else {
                        if (typeof Toast !== 'undefined') {
                            Toast.error(t('common.error'), result.message || t('common.unknown_error'));
                        } else {
                            errorMessage.textContent = result.message || t('common.unknown_error');
                            errorMessage.style.display = 'block';
                        }
                    }
                } catch (err) {
                    loadingOverlay.style.display = 'none';
                    if (typeof Toast !== 'undefined') {
                        Toast.error(t('common.error'), t('common.unknown_error'));
                    }
                }
            }

            if (demoBtn) demoBtn.addEventListener('click', function () { submitEarlyAccess(true); });
            if (earlyAccessBtn) earlyAccessBtn.addEventListener('click', function () { submitEarlyAccess(false); });

            // Form submission
            form.addEventListener('submit', async function(e) {
                e.preventDefault();

                const validationError = validateForm();
                if (validationError) {
                    if (typeof Toast !== 'undefined') {
                        Toast.error(validationError.title, validationError.message);
                    } else {
                        errorMessage.textContent = validationError.message;
                        errorMessage.style.display = 'block';
                    }
                    successMessage.style.display = 'none';
                    return;
                }

                errorMessage.style.display = 'none';
                loadingOverlay.style.display = 'flex';
                acceptBtn.disabled = true;

                const data = collectLocationData();
                data.authorizedToBind = authorizedCheckbox.checked;
                data.new = IS_CREATING_NEW_PRACTICE;

                if (IS_CREATING_NEW_PRACTICE) {
                    data.organizationType = organizationType.value;
                    if (organizationType.value === 'other') {
                        data.organizationTypeOther = organizationTypeOther.value.trim();
                    }
                }
                
                try {
                    const csrfToken = document.querySelector('meta[name="csrf-token"]')?.content || '';
                    const response = await fetch('api/accept-baa.php', {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/json',
                            'X-CSRF-Token': csrfToken
                        },
                        body: JSON.stringify(data)
                    });
                    
                    const result = await response.json();
                    
                    if (result.success) {
                        if (typeof Toast !== 'undefined') {
                            Toast.success(t('onboarding.baa.accepted_toast_title'), t('onboarding.baa.accepted_toast_message'));
                        } else {
                            successMessage.textContent = t('onboarding.baa.accepted_toast_message');
                            successMessage.style.display = 'block';
                        }
                        
                        setTimeout(function() {
                            window.location.href = 'main.php';
                        }, 1500);
                    } else {
                        if (typeof Toast !== 'undefined') {
                            Toast.error(t('common.error'), result.message || t('common.unknown_error'));
                        } else {
                            errorMessage.textContent = result.message || t('common.unknown_error');
                            errorMessage.style.display = 'block';
                        }
                        loadingOverlay.style.display = 'none';
                        acceptBtn.disabled = !authorizedCheckbox.checked;
                    }
                } catch (error) {
                    console.error('Error:', error);
                    if (typeof Toast !== 'undefined') {
                        Toast.error(t('onboarding.baa.network_error_title'), t('onboarding.baa.network_error_message'));
                    } else {
                        errorMessage.textContent = t('onboarding.baa.network_error_message');
                        errorMessage.style.display = 'block';
                    }
                    loadingOverlay.style.display = 'none';
                    acceptBtn.disabled = !authorizedCheckbox.checked;
                }
            });
        });
    </script>
</body>
</html>
