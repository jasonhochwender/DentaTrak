<?php
/**
 * Accept BAA (Business Associate Agreement) API Endpoint
 *
 * This endpoint handles the acceptance of the BAA for a practice.
 * It records all required fields and marks the practice as having accepted the BAA.
 */

require_once __DIR__ . '/session.php';
require_once __DIR__ . '/appConfig.php';
require_once __DIR__ . '/practice-trial.php';
require_once __DIR__ . '/practice-security.php';
require_once __DIR__ . '/user-manager.php';
require_once __DIR__ . '/csrf.php';
require_once __DIR__ . '/subscription-owner.php';
require_once __DIR__ . '/plan-entitlements.php';
require_once __DIR__ . '/billing-bypass.php';
require_once __DIR__ . '/countries.php';
require_once __DIR__ . '/country-onboarding.php';
require_once __DIR__ . '/scale-subscription-addons.php';
require_once __DIR__ . '/email-sender.php';
require_once __DIR__ . '/welcome-email.php';
require_once __DIR__ . '/dev-tools-access.php';
require_once __DIR__ . '/schema-helpers.php';
require_once __DIR__ . '/practice-creation-policy.php';
require_once __DIR__ . '/legal-docs.php';
require_once __DIR__ . '/marketing/PracticeRegistrationSync.php';

// Start session if not already started
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

header('Content-Type: application/json');

// Check if user is logged in
if (!isset($_SESSION['db_user_id'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => t('onboarding.baa.api.not_authenticated')]);
    exit;
}

$userId = $_SESSION['db_user_id'];

// Only accept POST requests
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => t('onboarding.baa.api.method_not_allowed')]);
    exit;
}

// Validate CSRF token
requireCsrfToken();

// Get JSON data from request
$jsonData = file_get_contents('php://input');
$data = json_decode($jsonData, true);

if (!$data) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => t('onboarding.baa.api.invalid_json')]);
    exit;
}

// Validate required fields
$requiredFields = ['legalName', 'practiceAddress', 'signerName', 'signerTitle', 'authorizedToBind'];
$missingFields = [];

foreach ($requiredFields as $field) {
    if (!isset($data[$field]) || (is_string($data[$field]) && trim($data[$field]) === '')) {
        $missingFields[] = $field;
    }
}

if (!empty($missingFields)) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'message' => t('onboarding.baa.api.missing_fields', ['fields' => implode(', ', $missingFields)])
    ]);
    exit;
}

// Validate authorization checkbox
if ($data['authorizedToBind'] !== true) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'message' => t('onboarding.baa.api.must_authorize')
    ]);
    exit;
}

// Resolve whether this is a new-practice creation before validating
// practice-creation specific fields.
$practiceId = $_SESSION['current_practice_id'] ?? null;
$creatingNew = !empty($data['new']) || !$practiceId;

// Account classification and authority checks are only required when
// creating a new Practice through self-service BAA acceptance. Existing
// BAA updates are limited to the practice's legal/address information.
if ($creatingNew) {
    $validOrgTypes = ['dental_practice', 'dso', 'lab', 'other'];
    $organizationType = $data['organizationType'] ?? '';

    if (!in_array($organizationType, $validOrgTypes, true)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => t('onboarding.baa.api.organization_type_required')]);
        exit;
    }

    if ($organizationType === 'other' && empty($data['organizationTypeOther'])) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => t('onboarding.baa.api.organization_type_other_required')]);
        exit;
    }

    // Organization type validation for self-service creation happens here.
    // The authoritative approval check for laboratories is performed later,
    // after the schema has been verified, using the durable
    // users.lab_practice_creation_approved flag and the super-user list.
}

// Sanitize inputs
$legalName = trim($data['legalName']);
$practiceAddress = trim($data['practiceAddress']);
$signerName = trim($data['signerName']);
$signerTitle = trim($data['signerTitle']);

/* ------------------------------------------------------------------ */
/* Country / location fields (country-aware onboarding)                 */
/*                                                                      */
/* The person must explicitly confirm the practice country - it drives  */
/* which governing agreement applies. The US BAA only ever applies to   */
/* country_code=US; every other country requires its own configured     */
/* agreement, otherwise signup is refused and the early-access path is  */
/* offered instead.                                                     */
/* ------------------------------------------------------------------ */
$countryCode = countryNormalize($data['countryCode'] ?? '');
$stateProvince = trim((string)($data['stateProvince'] ?? ''));
$postalCode = trim((string)($data['postalCode'] ?? ''));
$timezone = trim((string)($data['timezone'] ?? ''));
$preferredLocale = trim((string)($data['preferredLocale'] ?? ''));
$submittedAgreementId = trim((string)($data['agreementId'] ?? ''));

// New signups must supply the location block. The existing-practice BAA
// update path predates these fields, so it tolerates absence there but
// validates whatever is provided.
if ($creatingNew && ($countryCode === null || $stateProvince === '' || $postalCode === '' || $timezone === '' || $preferredLocale === '')) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => t('onboarding.location.api.missing_location')]);
    exit;
}

if ($countryCode !== null) {
    if ($stateProvince !== '' && !onboardingRegionValid($countryCode, $stateProvince)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => t('onboarding.location.api.invalid_region')]);
        exit;
    }
    if ($postalCode !== '' && !postalCodeValid($countryCode, $postalCode)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => t('onboarding.location.api.invalid_postal')]);
        exit;
    }
}
if ($timezone !== '' && !onboardingTimezoneValid($countryCode, $timezone)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => t('onboarding.location.api.invalid_timezone')]);
    exit;
}
if ($preferredLocale !== '' && !isSupportedLocale($preferredLocale)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => t('onboarding.location.api.invalid_locale')]);
    exit;
}

// Resolve the governing agreement for the confirmed country. US resolves
// to the built-in BAA. Non-US requires its configured agreement - when
// none exists the request is refused so a practice is never silently
// enrolled under the US HIPAA BAA.
$agreement = null;
if ($countryCode !== null) {
    $agreement = agreementForCountry($countryCode, $stateProvince);
    if ($agreement === null) {
        http_response_code(409);
        echo json_encode([
            'success' => false,
            'error_code' => 'AGREEMENT_NOT_AVAILABLE',
            'country' => $countryCode,
            'message' => t('onboarding.early_access.api.agreement_unavailable'),
        ]);
        exit;
    }
    // A submitted agreement id must match what is configured - prevents a
    // client from claiming acceptance of a different document.
    if ($submittedAgreementId !== '' && $submittedAgreementId !== $agreement['id']) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => t('onboarding.location.api.agreement_mismatch')]);
        exit;
    }
}

/* ------------------------------------------------------------------ */
/* Privacy consent flags (country-aware agreements)                     */
/*                                                                      */
/* Consent is kept separate from contract acceptance: a non-US package   */
/* requires its own privacy acknowledgment checkbox; Mexico additionally */
/* requires the sensitive-data declaration; Quebec additionally collects */
/* the practice's designated privacy officer (s.18.3) and records the    */
/* express language choice. The US path is unchanged - no flags needed.  */
/* ------------------------------------------------------------------ */
$consentFlags = is_array($data['consentFlags'] ?? null) ? $data['consentFlags'] : [];
if ($agreement !== null && empty($agreement['builtin'])) {
    if (empty($consentFlags['privacy_acknowledged'])) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => t('onboarding.location.api.privacy_consent_required', [], 'Privacy notice acknowledgment is required.')]);
        exit;
    }
    if ($countryCode === 'MX' && empty($consentFlags['sensitive_declared'])) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => t('onboarding.location.api.sensitive_consent_required', [], 'The sensitive-data declaration is required.')]);
        exit;
    }
    if ($countryCode === 'CA' && strtoupper($stateProvince) === 'QC'
        && empty($consentFlags['privacy_officer_name'])) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => t('onboarding.location.api.privacy_officer_required', [], 'The designated privacy officer is required.')]);
        exit;
    }
    // Only whitelisted keys are persisted as evidence.
    $consentFlags = array_intersect_key($consentFlags, array_flip([
        'privacy_acknowledged', 'sensitive_declared', 'language_choice',
        'privacy_officer_name', 'privacy_officer_title', 'privacy_officer_email',
    ]));
}
$agreementType = $agreement['id'] ?? null;

// Validate lengths
if (strlen($legalName) > 255) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => t('onboarding.baa.api.legal_name_too_long')]);
    exit;
}

if (strlen($signerName) > 255 || strlen($signerTitle) > 255) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => t('onboarding.baa.api.signer_too_long')]);
    exit;
}

// Agreement version recorded on the practice. For US this is the built-in
// BAA version (unchanged); for a configured non-US agreement it is that
// agreement's version string.
$baaVersion = $agreement['version'] ?? 'v1.0-2026-08-07';

try {
    // Verify that the legal/account-classification migration has been applied.
    // This endpoint does not perform DDL; it fails closed if the schema is not current.
    requireAccountClassificationSchema($pdo);

    // Check if user has a practice or needs to create one. $creatingNew is
    // true when the client explicitly signaled it (?new=1 / IS_CREATING_NEW_PRACTICE)
    // or when the user has no Practice memberships at all. It is NOT inferred
    // solely from a missing current_practice_id, because an existing member may
    // have a temporarily absent current_practice_id and should not silently
    // create another Practice.
    $practiceId = $_SESSION['current_practice_id'] ?? null;
    $practiceStmt = $pdo->prepare("SELECT 1 FROM practice_users WHERE user_id = :user_id LIMIT 1");
    $practiceStmt->execute(['user_id' => $userId]);
    $hasNoPractices = !$practiceStmt->fetch();
    $creatingNew = !empty($data['new']) || $hasNoPractices;

    // An existing member must have a selected practice to update; they cannot
    // use this endpoint as a backdoor to create an additional Practice without
    // either an explicit ?new=1 or the practice-selection flow.
    if (!$creatingNew && !$practiceId) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => t('onboarding.baa.api.missing_fields', ['fields' => 'current practice'])]);
        exit;
    }

    if ($creatingNew) {
        // A subscription belongs to the OWNER (this user), not to any one
        // practice. Every practice this user owns (practice_users.is_owner=1)
        // shares that single subscription/trial/plan - see
        // api/subscription-owner.php and api/plan-entitlements.php. The
        // limit check and the practice INSERT happen in one transaction,
        // with the owner's subscription row locked throughout, so two
        // concurrent "create practice" requests from the same owner can
        // never both succeed and exceed the plan's practice limit.
        $ownerEmailStmt = $pdo->prepare("SELECT email FROM users WHERE id = :id");
        $ownerEmailStmt->execute(['id' => $userId]);
        $ownerEmail = $ownerEmailStmt->fetchColumn() ?: '';

        // Authoritative Practice-creation policy. This centralizes the lab-
        // creation approval check, the organization-type change guard, and the
        // rejection of users.role = 'admin' as DentaTrak written approval.
        requirePracticeCreationAllowed($pdo, $appConfig, (int)$userId, $organizationType);

        // Warm lazy schemas BEFORE opening the transaction: their
        // CREATE TABLE IF NOT EXISTS would implicitly commit an open
        // transaction in MySQL (see ensurePlanOverridesSchema).
        require_once __DIR__ . '/plan-overrides.php';
        ensurePlanOverridesSchema($pdo);

        $pdo->beginTransaction();

        try {
            // Locks (and creates, on first-ever call for this owner) the
            // owner's subscription row for the duration of this transaction.
            getOrCreateSubscriptionForOwner($pdo, $userId);

            $entitlement = evaluatePracticeCreationEntitlement($pdo, $userId, $ownerEmail);

            if (!$entitlement['allowed']) {
                $pdo->rollBack();
                http_response_code(403);
                $limitText = $entitlement['max_practices'] === null ? 'unlimited' : $entitlement['max_practices'];
                echo json_encode([
                    'success'        => false,
                    'error_code'     => 'PRACTICE_LIMIT_REACHED',
                    'message'        => t('onboarding.baa.api.practice_limit_reached', ['plan' => $entitlement['plan_name'], 'max' => $limitText]),
                    'plan'           => $entitlement['plan'],
                    'plan_name'      => $entitlement['plan_name'],
                    'max_practices'  => $entitlement['max_practices'],
                    'current_count'  => $entitlement['current_count'],
                    'upgrade_target' => $entitlement['upgrade_target'],
                ]);
                exit;
            }

            $practiceUuid = sprintf(
                '%04x%04x-%04x-%04x-%04x-%04x%04x%04x',
                mt_rand(0, 0xffff), mt_rand(0, 0xffff),
                mt_rand(0, 0xffff),
                mt_rand(0, 0x0fff) | 0x4000,
                mt_rand(0, 0x3fff) | 0x8000,
                mt_rand(0, 0xffff), mt_rand(0, 0xffff), mt_rand(0, 0xffff)
            );

            // NOTE: practices.subscription_status / trial_ends_at are legacy,
            // deprecated columns (see migrate-subscription-owner.php) and are
            // deliberately left NULL for new practices. The authoritative
            // trial/subscription state now lives on the owner's single
            // `subscriptions` row (created/locked above), shared by every
            // practice this owner creates.
            $stmt = $pdo->prepare("
                INSERT INTO practices (
                    practice_id, practice_name, legal_name, display_name, practice_address,
                    baa_accepted, baa_accepted_at, baa_version, baa_accepted_by_user_id,
                    baa_signer_name, baa_signer_title, created_by, default_locale
                ) VALUES (
                    :practice_uuid, :practice_name, :legal_name, :display_name, :practice_address,
                    1, UTC_TIMESTAMP(), :baa_version, :user_id,
                    :signer_name, :signer_title, :created_by, :default_locale
                )
            ");

            $stmt->execute([
                'practice_uuid' => $practiceUuid,
                'practice_name' => $legalName, // Legacy field - keep in sync
                'legal_name' => $legalName,
                'display_name' => $legalName, // Default display name to legal name
                'practice_address' => $practiceAddress,
                'baa_version' => $baaVersion,
                'user_id' => $userId,
                'signer_name' => $signerName,
                'signer_title' => $signerTitle,
                'created_by' => $userId,
                'default_locale' => $preferredLocale !== '' ? $preferredLocale : 'en-US',
            ]);

            $practiceId = $pdo->lastInsertId();

            // Persist the confirmed country + structured location fields.
            // The person explicitly confirmed the country in the form, so it
            // wins over the conservative address-derived guess. Guarded so
            // practice creation never fails if a column is not migrated yet.
            $detectedCountry = $countryCode ?? countryFromUsAddress($practiceAddress);
            try {
                $pdo->prepare("UPDATE practices SET country_code=?, state_province=?, postal_code=?, timezone=?, agreement_type=? WHERE id=?")
                    ->execute([
                        $detectedCountry,
                        $stateProvince !== '' ? $stateProvince : null,
                        $postalCode !== '' ? $postalCode : null,
                        $timezone !== '' ? $timezone : null,
                        $agreementType,
                        $practiceId,
                    ]);
            } catch (Throwable $e) { /* location columns not present yet */ }

            // Add user to practice_users as admin/owner
            $stmt = $pdo->prepare("
                INSERT INTO practice_users (practice_id, user_id, role, is_owner)
                VALUES (:practice_id, :user_id, 'admin', TRUE)
            ");
            $stmt->execute([
                'practice_id' => $practiceId,
                'user_id' => $userId
            ]);

            // For Scale, the base price includes 5 practices. Any additional
            // owned practices must be reflected on the active Stripe
            // subscription before the local DB commit. This is the "Stripe
            // before DB" two-phase commit: if Stripe fails, we roll back the
            // DB and tell the user; if the DB commit then fails, we attempt
            // to restore the previous add-on quantity on Stripe.
            $previousAddOnQty = null;
            $newOwnedCount = $entitlement['current_count'] + 1;
            if ($entitlement['plan'] === 'scale' && $newOwnedCount > getIncludedPracticeCount('scale')) {
                try {
                    $previousAddOnQty = syncScaleAddOnQuantity($pdo, $userId, $newOwnedCount, $appConfig);
                } catch (Exception $stripeEx) {
                    error_log('[accept-baa] Stripe Scale add-on sync failed: ' . $stripeEx->getMessage());
                    $pdo->rollBack();
                    http_response_code(502);
                    echo json_encode([
                        'success'   => false,
                        'message'   => t('onboarding.baa.api.billing_update_failed'),
                        'error_code' => 'BILLING_UPDATE_FAILED',
                    ]);
                    exit;
                }
            }

            try {
                $pdo->commit();
            } catch (PDOException $commitEx) {
                if ($previousAddOnQty !== null) {
                    try {
                        restoreScaleAddOnQuantity($pdo, $userId, $previousAddOnQty, $appConfig);
                    } catch (Exception $restoreEx) {
                        error_log('[accept-baa] Failed to restore Scale add-on after commit failure: ' . $restoreEx->getMessage());
                    }
                }
                throw $commitEx;
            }
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        // Update session
        $_SESSION['current_practice_id'] = $practiceId;
        $_SESSION['practice_name'] = $legalName;
        $_SESSION['needs_practice_setup'] = false;
        $_SESSION['needs_baa_acceptance'] = false;

        // Practice-wide 2FA: if the activated practice requires 2FA and this
        // session has not satisfied it, hold the practice as pending instead
        // of leaving an authorized-looking practice context in the session.
        if (function_exists('practiceRequires2FA') &&
            function_exists('session2FASatisfied') &&
            practiceRequires2FA($practiceId) &&
            !session2FASatisfied()) {
            $_SESSION['pending_2fa_practice_id'] = (int)$practiceId;
            unset($_SESSION['current_practice_id']);
        }

        // Record account classification and Terms acceptance for the creating
        // user. This is the authoritative version record for new users.
        $termsVersion = '2026-09-01';
        $orgOther = ($organizationType === 'other' && !empty($data['organizationTypeOther']))
            ? trim($data['organizationTypeOther'])
            : null;
        $updateUser = $pdo->prepare("
            UPDATE users
            SET organization_type = :organization_type,
                organization_type_other = :organization_type_other,
                terms_accepted_version = :terms_accepted_version,
                terms_accepted_at = NOW()
            WHERE id = :user_id
        ");
        $updateUser->execute([
            'organization_type' => $organizationType,
            'organization_type_other' => $orgOther,
            'terms_accepted_version' => $termsVersion,
            'user_id' => $userId,
        ]);

        // Record the classification on the newly created Practice as well.
        $updatePractice = $pdo->prepare("
            UPDATE practices
            SET organization_type = :organization_type
            WHERE id = :practice_id
        ");
        $updatePractice->execute([
            'organization_type' => $organizationType,
            'practice_id' => $practiceId,
        ]);

        // FABG pilot attribution: if this signup session arrived via
        // ?source=fabg (captured on the signup page), durably mark the newly
        // created practice. The session value is marketing source tagging
        // only - it grants nothing and changes no billing/trial behavior.
        // Guarded so practice creation never fails if the column is absent.
        if (($_SESSION['signup_source'] ?? '') === 'fabg') {
            try {
                $fabgColumnCheck = $pdo->query("SHOW COLUMNS FROM practices LIKE 'fabg_pilot'");
                if ($fabgColumnCheck && $fabgColumnCheck->rowCount() > 0) {
                    $pdo->prepare("UPDATE practices SET fabg_pilot = 1 WHERE id = :id")
                        ->execute(['id' => $practiceId]);
                }
            } catch (PDOException $e) {
                error_log('[accept-baa] FABG pilot flag update failed: ' . $e->getMessage());
            }
        }
        unset($_SESSION['signup_source']);
        unset($_SESSION['signup_country']);

        // Per-document acceptance evidence (country-aware package): the
        // exact documents/version/language presented, signer, consent
        // flags, and request fingerprint. Guarded - never blocks signup.
        if ($agreement !== null) {
            recordAgreementAcceptances($pdo, (int)$practiceId, (int)$userId,
                $countryCode ?? 'US', $stateProvince, $agreement,
                $signerName, $signerTitle, $consentFlags, $preferredLocale);
        }

        userLog("Created new practice with BAA acceptance: {$legalName} (ID: {$practiceId})", false);

        // Send welcome email only for the very first owned practice
        if ($entitlement['current_count'] === 0) {
            sendWelcomeEmail($pdo, (int)$userId, $legalName, $appConfig, (int)$practiceId);
        }

    } else {
        // Existing-practice BAA acceptance is a protected administrator action.
        requireCurrentTermsAcceptedForApi((int)$userId);

        // Practice exists - check if BAA already accepted
        $stmt = $pdo->prepare("SELECT baa_accepted, legal_name FROM practices WHERE id = :id");
        $stmt->execute(['id' => $practiceId]);
        $practice = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($practice && $practice['baa_accepted']) {
            http_response_code(400);
            echo json_encode([
                'success' => false,
                'message' => t('onboarding.baa.api.baa_already_accepted')
            ]);
            exit;
        }

        // Update existing practice with BAA acceptance
        $stmt = $pdo->prepare("
            UPDATE practices SET
                legal_name = :legal_name,
                display_name = COALESCE(display_name, :display_name),
                practice_name = :practice_name,
                practice_address = :practice_address,
                baa_accepted = 1,
                baa_accepted_at = NOW(),
                baa_version = :baa_version,
                baa_accepted_by_user_id = :user_id,
                baa_signer_name = :signer_name,
                baa_signer_title = :signer_title
            WHERE id = :practice_id
        ");

        $stmt->execute([
            'legal_name' => $legalName,
            'display_name' => $legalName,
            'practice_name' => $legalName,
            'practice_address' => $practiceAddress,
            'baa_version' => $baaVersion,
            'user_id' => $userId,
            'signer_name' => $signerName,
            'signer_title' => $signerTitle,
            'practice_id' => $practiceId
        ]);

        // Fill country_code only when still empty - never overwrite a
        // value set by Dev Tools or an earlier detection. An explicitly
        // confirmed country from the form always wins.
        $detectedCountry = $countryCode ?? countryFromUsAddress($practiceAddress);
        if ($detectedCountry !== null) {
            try {
                $pdo->prepare("UPDATE practices SET country_code=? WHERE id=? AND (country_code IS NULL OR country_code='')")
                    ->execute([$detectedCountry, $practiceId]);
            } catch (Throwable $e) { /* country_code column not present yet */ }
        }

        // Persist structured location + agreement fields when supplied
        // (guarded for pre-migration schemas; only when the country-aware
        // form submitted them).
        if ($countryCode !== null) {
            try {
                $pdo->prepare("UPDATE practices SET state_province=?, postal_code=?, timezone=?, agreement_type=? WHERE id=?")
                    ->execute([
                        $stateProvince !== '' ? $stateProvince : null,
                        $postalCode !== '' ? $postalCode : null,
                        $timezone !== '' ? $timezone : null,
                        $agreementType,
                        $practiceId,
                    ]);
            } catch (Throwable $e) { /* location columns not present yet */ }
        }

        // Per-document acceptance evidence for the existing-practice path.
        if ($agreement !== null) {
            recordAgreementAcceptances($pdo, (int)$practiceId, (int)$userId,
                $countryCode ?? 'US', $stateProvince, $agreement,
                $signerName, $signerTitle, $consentFlags, $preferredLocale);
        }

        // Update session
        $_SESSION['practice_name'] = $legalName;
        $_SESSION['needs_baa_acceptance'] = false;

        userLog("BAA accepted for existing practice: {$legalName} (ID: {$practiceId})", false);
    }

    // Persist the preferred language: practice default_locale (shared
    // practice language) and the signing user's own locale.
    if ($preferredLocale !== '' && !empty($practiceId)) {
        try {
            $pdo->prepare("UPDATE practices SET default_locale = ? WHERE id = ?")
                ->execute([$preferredLocale, $practiceId]);
            $pdo->prepare("UPDATE users SET locale = ? WHERE id = ?")
                ->execute([$preferredLocale, $userId]);
            $_SESSION['resolved_locale'] = $preferredLocale;
        } catch (Throwable $e) { /* locale columns unavailable */ }
    }

    // Marketing CRM sync: every registered practice is represented in the
    // CRM and excluded from introductory prospecting. Runs after the
    // practice write commits; a CRM failure must never break onboarding.
    if (!empty($practiceId)) {
        try {
            $sync = new PracticeRegistrationSync($pdo, 'practice-registration');
            $sync->syncPractice((int)$practiceId);
            // The accepting user is now practice-linked: refresh their
            // user-level CRM contact too ('Signed Up' + org association).
            if (!empty($userId)) $sync->syncUser((int)$userId);
        } catch (Throwable $e) {
            error_log('[accept-baa] CRM registration sync failed for practice ' . $practiceId . ': ' . $e->getMessage());
        }
    }

    // Log the BAA acceptance in user activity
    try {
        $stmt = $pdo->prepare("
            INSERT INTO user_activity_log (user_id, activity_type, description, ip_address)
            VALUES (:user_id, 'baa_accepted', :description, :ip_address)
        ");
        $stmt->execute([
            'user_id' => $userId,
            'description' => json_encode([
                'practice_id' => $practiceId,
                'legal_name' => $legalName,
                'baa_version' => $baaVersion,
                'signer_name' => $signerName,
                'signer_title' => $signerTitle
            ]),
            'ip_address' => $_SERVER['REMOTE_ADDR'] ?? null
        ]);
    } catch (PDOException $e) {
        // Activity log failure shouldn't block BAA acceptance
        userLog("Failed to log BAA acceptance activity: " . $e->getMessage(), true);
    }

    echo json_encode([
        'success' => true,
        'message' => t('onboarding.baa.api.success'),
        'practice_id' => $practiceId,
        'legal_name' => $legalName,
        'baa_version' => $baaVersion,
        'baa_accepted_at' => date('c')
    ]);

} catch (PDOException $e) {
    userLog("Error accepting BAA: " . $e->getMessage(), true);
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => t('onboarding.baa.api.database_error')]);
}
