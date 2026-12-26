<?php
/**
 * Early-access request endpoint.
 *
 * Used by the country-aware onboarding flow when the selected country has
 * no configured governing agreement. It NEVER creates a practice under
 * the US BAA. It either:
 *
 *   a) records the request so the team can follow up, or
 *   b) additionally creates a clearly-flagged demo practice
 *      (practices.is_demo = 1, baa_accepted = 0) seeded with synthetic
 *      'demo_' cases so the person can explore the product with sample
 *      data only.
 */

require_once __DIR__ . '/session.php';
require_once __DIR__ . '/appConfig.php';
require_once __DIR__ . '/csrf.php';
require_once __DIR__ . '/countries.php';
require_once __DIR__ . '/country-onboarding.php';
require_once __DIR__ . '/email-sender.php';
require_once __DIR__ . '/workflow-stages.php';

header('Content-Type: application/json');

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => t('api.method_not_allowed')]);
    exit;
}

if (!isset($_SESSION['db_user_id'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => t('onboarding.baa.api.not_authenticated')]);
    exit;
}

requireCsrfToken();

$userId = (int)$_SESSION['db_user_id'];
$data = json_decode(file_get_contents('php://input'), true);
if (!is_array($data)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => t('onboarding.baa.api.invalid_json')]);
    exit;
}

$countryCode = countryNormalize($data['countryCode'] ?? '');
if ($countryCode === null) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => t('onboarding.location.api.missing_location')]);
    exit;
}

// Early access exists ONLY for countries without a configured agreement.
// If an agreement is configured, the normal acceptance endpoint must be
// used - this endpoint can never stand in for agreement acceptance.
if ($countryCode === 'US' || agreementForCountry($countryCode) !== null) {
    http_response_code(409);
    echo json_encode([
        'success' => false,
        'error_code' => 'AGREEMENT_AVAILABLE',
        'message' => t('onboarding.early_access.api.agreement_exists'),
    ]);
    exit;
}

$legalName = trim((string)($data['legalName'] ?? ''));
$practiceAddress = trim((string)($data['practiceAddress'] ?? ''));
$signerName = trim((string)($data['signerName'] ?? ''));
$stateProvince = trim((string)($data['stateProvince'] ?? ''));
$postalCode = trim((string)($data['postalCode'] ?? ''));
$timezone = trim((string)($data['timezone'] ?? ''));
$preferredLocale = trim((string)($data['preferredLocale'] ?? ''));
$wantDemo = !empty($data['wantDemo']);

// Location fields follow the same country-appropriate validation as the
// agreement path (required: the form collects them before submission).
if ($legalName === '' || $stateProvince === '' || $postalCode === '' || $timezone === '' || $preferredLocale === '') {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => t('onboarding.location.api.missing_location')]);
    exit;
}
if (!onboardingRegionValid($countryCode, $stateProvince)
    || !postalCodeValid($countryCode, $postalCode)
    || !onboardingTimezoneValid($countryCode, $timezone)
    || !isSupportedLocale($preferredLocale)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => t('onboarding.location.api.invalid_location')]);
    exit;
}

$userEmail = $_SESSION['user_email'] ?? ($_SESSION['user']['email'] ?? '');
$userName = trim((string)($_SESSION['user_name'] ?? ''));

try {
    // Record the request (schema created by migration 2026_11_29_practice_international_signup).
    $ins = $pdo->prepare("
        INSERT INTO early_access_requests
            (user_id, email, name, practice_name, country_code, state_province,
             postal_code, locale, timezone, message, status, created_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'new', UTC_TIMESTAMP())
    ");
    $ins->execute([
        $userId ?: null,
        $userEmail,
        $signerName !== '' ? $signerName : ($userName !== '' ? $userName : null),
        $legalName,
        $countryCode,
        $stateProvince,
        $postalCode,
        $preferredLocale,
        $timezone,
        null,
    ]);
    $requestId = (int)$pdo->lastInsertId();

    $demoPracticeId = null;

    if ($wantDemo) {
        // Demo practice: real practices row flagged is_demo + no BAA, so
        // the app gates it separately (see main.php) and create-case.php
        // refuses real case writes. Sample cases carry the standard
        // 'demo_' case-id marker used by manage-demo-data.php.
        $practiceUuid = sprintf(
            '%04x%04x-%04x-%04x-%04x-%04x%04x%04x',
            mt_rand(0, 0xffff), mt_rand(0, 0xffff), mt_rand(0, 0xffff),
            mt_rand(0, 0x0fff) | 0x4000, mt_rand(0, 0x3fff) | 0x8000,
            mt_rand(0, 0xffff), mt_rand(0, 0xffff), mt_rand(0, 0xffff)
        );
        $demoName = $legalName;

        $pdo->beginTransaction();
        try {
            $pdo->prepare("
                INSERT INTO practices (
                    practice_id, practice_name, legal_name, display_name, practice_address,
                    country_code, state_province, postal_code, timezone,
                    agreement_type, is_demo, baa_accepted, created_by, default_locale
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'early_access', 1, 0, ?, ?)
            ")->execute([
                $practiceUuid, $demoName, $legalName, $demoName, $practiceAddress,
                $countryCode, $stateProvince, $postalCode, $timezone,
                $userId, $preferredLocale,
            ]);
            $demoPracticeId = (int)$pdo->lastInsertId();

            $pdo->prepare("
                INSERT INTO practice_users (practice_id, user_id, role, is_owner)
                VALUES (?, ?, 'admin', TRUE)
            ")->execute([$demoPracticeId, $userId]);

            // Demo run record + seeded sample cases (synthetic names only).
            $activeCount = 8;
            $historicalCount = 4;
            $pdo->prepare("
                INSERT INTO demo_generation_runs
                    (practice_id, dataset_size, created_by_user_id, created_by_email,
                     created_at, active_case_count, historical_case_count, status)
                VALUES (?, 'early_access', ?, ?, UTC_TIMESTAMP(), ?, ?, 'completed')
            ")->execute([$demoPracticeId, $userId, $userEmail, $activeCount, $historicalCount]);
            $runId = (int)$pdo->lastInsertId();

            seedEarlyAccessDemoCases($pdo, $demoPracticeId, $runId, $userId, $timezone);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        $pdo->prepare("UPDATE early_access_requests SET demo_practice_id = ? WHERE id = ?")
            ->execute([$demoPracticeId, $requestId]);

        // Record Terms acceptance + account classification the same way
        // the agreement path does, so the demo user lands in the app
        // instead of bouncing to accept-terms.php.
        $orgType = in_array($data['organizationType'] ?? '', ['dental_practice', 'dso', 'lab', 'other'], true)
            ? $data['organizationType'] : null;
        $orgOther = ($orgType === 'other' && !empty($data['organizationTypeOther']))
            ? trim((string)$data['organizationTypeOther']) : null;
        try {
            $pdo->prepare("
                UPDATE users
                SET organization_type = COALESCE(:ot, organization_type),
                    organization_type_other = :oto,
                    terms_accepted_version = '2026-09-01',
                    terms_accepted_at = COALESCE(terms_accepted_at, NOW())
                WHERE id = :uid
            ")->execute(['ot' => $orgType, 'oto' => $orgOther, 'uid' => $userId]);
            if ($orgType !== null) {
                $pdo->prepare("UPDATE practices SET organization_type = ? WHERE id = ?")
                    ->execute([$orgType, $demoPracticeId]);
            }
        } catch (Throwable $e) { /* classification columns unavailable */ }

        if ($preferredLocale !== '') {
            try {
                $pdo->prepare("UPDATE users SET locale = ? WHERE id = ?")->execute([$preferredLocale, $userId]);
                $_SESSION['resolved_locale'] = $preferredLocale;
            } catch (Throwable $e) { /* locale column unavailable */ }
        }

        // Point the session at the demo practice - main.php lets is_demo
        // practices through the BAA gate with a sample-data banner.
        $_SESSION['current_practice_id'] = $demoPracticeId;
        $_SESSION['practice_name'] = $demoName;
        $_SESSION['needs_practice_setup'] = false;
        unset($_SESSION['signup_country']);
    }

    // Team notification (best-effort - a mail failure must not fail intake).
    try {
        $lines = [
            "Early-access request #{$requestId}",
            "Name: " . ($signerName ?: $userName ?: '-'),
            "Email: {$userEmail}",
            "Practice: {$legalName}",
            "Country: {$countryCode}",
            "Region: {$stateProvince}",
            "Postal: {$postalCode}",
            "Locale: {$preferredLocale}",
            "Timezone: {$timezone}",
            "Demo practice: " . ($demoPracticeId ? "#{$demoPracticeId}" : 'not requested'),
        ];
        sendAppEmail(
            $appConfig['support_email'] ?? 'support@dentatrak.com',
            "[DentaTrak] Early-access request ({$countryCode})" . ($demoPracticeId ? ' + demo' : ''),
            '<pre style="font-family:inherit">' . htmlspecialchars(implode("\n", $lines), ENT_QUOTES, 'UTF-8') . '</pre>',
            implode("\n", $lines)
        );
    } catch (Throwable $e) {
        error_log('[early-access] notification email failed: ' . $e->getMessage());
    }

    echo json_encode([
        'success' => true,
        'request_id' => $requestId,
        'demo_created' => $demoPracticeId !== null,
        'demo_practice_id' => $demoPracticeId,
    ]);
} catch (PDOException $e) {
    error_log('[early-access] ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => t('onboarding.early_access.api.failed')]);
}

/**
 * Seed a small deterministic-feeling sample dataset into cases_cache for
 * an early-access demo practice. All names are synthetic and every
 * case_id carries the 'demo_' marker the demo lifecycle tooling expects.
 */
function seedEarlyAccessDemoCases(PDO $pdo, int $practiceId, int $runId, int $userId, string $timezone): void {
    $tz = 'UTC';
    try {
        new DateTimeZone($timezone);
        $tz = $timezone;
    } catch (Throwable $e) { /* keep UTC */ }
    $now = new DateTimeImmutable('now', new DateTimeZone($tz));

    $patients = [
        ['Avery', 'Sample'], ['Jordan', 'Example'], ['Riley', 'Demo'],
        ['Morgan', 'Test'], ['Casey', 'Preview'], ['Taylor', 'Mock'],
        ['Jamie', 'Specimen'], ['Drew', 'Placeholder'], ['Alex', 'Trial'],
        ['Robin', 'Illustration'], ['Sam', 'Fictional'], ['Lee', 'Practice'],
    ];
    $types = ['Crown', 'Bridge', 'Implant Crown', 'Veneer', 'Denture', 'Inlay/Onlay'];
    // The board only renders cases whose status is a real workflow stage id.
    $activeStages = array_keys(getWorkflowStageOrder());
    $finalStage = array_pop($activeStages);
    $insert = $pdo->prepare("
        INSERT INTO cases_cache (
            case_id, patient_first_name, patient_last_name, patient_dob,
            dentist_name, case_type, tooth_shade, material, due_date,
            creation_date, last_update_date, status, notes,
            attachments_json, revisions_json, archived, practice_id,
            created_at, updated_at, status_changed_at,
            demo_generation_run_id, created_by_user_id
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, '[]', '[]', ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP(), ?, ?)
    ");

    $total = 12;
    for ($i = 0; $i < $total; $i++) {
        $archived = $i >= 8 ? 1 : 0;
        $status = $archived ? $finalStage : $activeStages[$i % count($activeStages)];
        $due = $now->modify('+' . (2 + $i) . ' days')->format('Y-m-d');
        $created = $now->modify('-' . (10 + $i) . ' days')->format('Y-m-d H:i:s');
        [$first, $last] = $patients[$i];
        $insert->execute([
            'demo_' . bin2hex(random_bytes(8)),
            $first, $last, '1980-01-01',
            'Dr. Demo',
            $types[$i % count($types)],
            'A2', 'Zirconia',
            $due, $created, $created, $status,
            'Sample case - no real patient data',
            $archived, $practiceId, $runId, $userId,
        ]);
    }
}
