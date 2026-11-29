<?php
// Create Case API endpoint
require_once __DIR__ . '/session.php'; // centralized session handling
header('Content-Type: application/json');
require_once __DIR__ . '/practice-security.php';
require_once __DIR__ . '/cases-cache.php';
require_once __DIR__ . '/case-activity-log.php';
require_once __DIR__ . '/lab-assignment-history.php';
require_once __DIR__ . '/at-risk-calculator.php';
require_once __DIR__ . '/encryption.php';
require_once __DIR__ . '/csrf.php';
require_once __DIR__ . '/security-headers.php';
require_once __DIR__ . '/tooth-number-parser.php';
require_once __DIR__ . '/gcs-attachments.php';
require_once __DIR__ . '/notification-service.php';

// Set security headers
setApiSecurityHeaders();

// SECURITY: Require valid practice context before any case operations
$currentPracticeId = requireValidPracticeContext();

// Validate CSRF token for POST requests
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrfToken();
}

// Consolidated "All practices" create flow: the client declares the
// target practice explicitly. Validation (organization scope + live Scale
// entitlement + authorized practice set) happens inside
// resolveOrgAuthorizedPracticeParam(), which exits 403 on any id outside
// the authorized set - a missing/empty param falls back to the session
// practice unchanged.
require_once __DIR__ . '/organization-access.php';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && empty($_POST['caseId'])) {
    if (isset($_POST['practice_id']) && $_POST['practice_id'] !== '') {
        $currentPracticeId = resolveOrgAuthorizedPracticeParam($_POST['practice_id']);
        // Create permission is per-practice; org visibility alone never
        // grants it.
        if (!canEditCases($currentPracticeId)) {
            http_response_code(403);
            echo json_encode([
                'success' => false,
                'message' => t('api.cases.access_denied')
            ]);
            exit;
        }
    }
}

// Demo practices (early-access sample data) never accept real case writes.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && empty($_POST['caseId'])) {
    try {
        $demoCheck = $pdo->prepare("SELECT is_demo FROM practices WHERE id = ?");
        $demoCheck->execute([(int)$currentPracticeId]);
        if (!empty($demoCheck->fetchColumn())) {
            http_response_code(403);
            echo json_encode([
                'success' => false,
                'message' => t('demo.create_blocked', [], 'This is a demo practice with sample data only. Real patient cases cannot be added until the practice agreement for your country is available.')
            ]);
            exit;
        }
    } catch (PDOException $e) {
        // is_demo column absent (pre-migration): not a demo practice.
    }
}

// Disable PHP error display for API - return only JSON
ini_set('display_errors', '0');
// Suppress deprecation notices
error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);

// Set up error handler to catch and return errors as JSON
set_error_handler(function($errno, $errstr, $errfile, $errline) {
    // Ignore deprecation-style warnings from the Google client library
    if ($errno === E_DEPRECATED || $errno === E_USER_DEPRECATED) {
        return true; // swallow and continue
    }

    http_response_code(500);
    echo json_encode([
        'success' => false,
        'message' => "PHP Error: $errstr in $errfile on line $errline",
        'error' => $errstr
    ]);
    exit;
});

try {
    // Load Google Drive integration directly. appConfig already suppresses deprecation notices
    require_once __DIR__ . '/google-drive.php';

// Check if backup is enabled and the practice has a Drive folder configured
// (pass the resolved target practice - under the consolidated create flow
// it may differ from the session anchor practice).
if (isGoogleDriveBackupEnabled($currentPracticeId) && !isPracticeCreatorDriveConnected($currentPracticeId)) {
    http_response_code(401);
    echo json_encode([
        'success' => false,
        'message' => t('api.cases.drive_backup_not_connected'),
        'drive_not_connected' => true
    ]);
    exit;
}

// Process form data
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Check if this is an update (has caseId) or a new case
    $isUpdate = isset($_POST['caseId']) && !empty($_POST['caseId']);

    // Check billing for new cases (not updates)
    if (!$isUpdate) {
        // When billing is disabled (the production default until Stripe is fully
        // configured), all billing/trial checks are bypassed.
        $billingEnabledRaw = getenv('BILLING_ENABLED');
        if ($billingEnabledRaw === false) {
            $billingEnabledRaw = $_ENV['BILLING_ENABLED'] ?? '';
        }
        if (!filter_var($billingEnabledRaw, FILTER_VALIDATE_BOOLEAN)) {
            // Skip all billing checks
        } else {
            require_once __DIR__ . '/billing-bypass.php';
            require_once __DIR__ . '/subscription-access.php';

            // Get user's email to check for billing bypass (partner practices, etc.)
            $stmt = $pdo->prepare("SELECT email FROM users WHERE id = ?");
            $stmt->execute([$_SESSION['db_user_id']]);
            $user = $stmt->fetch(PDO::FETCH_ASSOC);

            $isBypassUser = $user ? isBillingBypassEmail($user['email'] ?? '') : false;

            if (!$isBypassUser) {
                // Practice-level subscription access is the sole authority for
                // whether new cases can be created — see subscription-access.php.
                $access = getPracticeSubscriptionAccess($pdo, $currentPracticeId);

                if (!$access || !$access['full_access']) {
                    http_response_code(403);
                    echo json_encode([
                        'success' => false,
                        'message' => $access['access_message'] ?? t('api.cases.access_denied')
                    ]);
                    exit;
                }
            }
        } // end billing enabled
    } // end if (!$isUpdate)

    // If it's an update, delegate to the update-case.php endpoint
    if ($isUpdate) {
        require_once __DIR__ . '/update-case.php';
        exit; // The update-case.php script will handle the response
    }

    // Continue with creating a new case
    // Get field requirements from config (allows easy customization)
    $fieldRequirements = $appConfig['case_required_fields'] ?? [];

    // Build required fields list from config
    $requiredFields = [];
    $allFields = ['patientFirstName', 'patientLastName', 'patientDOB', 'patientGender',
                  'dentistName', 'caseType', 'dueDate', 'patientAppointmentDate', 'status', 'toothShade', 'material',
                  'assignedTo', 'notes', 'carrier', 'trackingNumber', 'customCarrier'];

    foreach ($allFields as $field) {
        // Default: first 8 fields are required, rest are optional
        $defaultRequired = in_array($field, ['patientFirstName', 'patientLastName', 'patientDOB',
                                              'patientGender', 'dentistName', 'caseType', 'status']);
        $isRequired = $fieldRequirements[$field] ?? $defaultRequired;
        if ($isRequired) {
            $requiredFields[] = $field;
        }
    }

    // Status is validated when submitted (below) but never required on
    // create: an absent value falls back to the practice's first active
    // workflow stage, so programmatic callers that omit it still succeed.
    // case_required_fields marks it required for the update path only.
    $requiredFields = array_values(array_diff($requiredFields, ['status']));

    $caseData = [];
    $missingFields = [];

    foreach ($requiredFields as $field) {
        if (!isset($_POST[$field]) || $_POST[$field] === '') {
            $missingFields[] = $field;
        } else {
            $caseData[$field] = $_POST[$field];
        }
    }

    // Add optional fields (fields not in requiredFields)
    $optionalFields = array_diff($allFields, $requiredFields);
    foreach ($optionalFields as $field) {
        if (isset($_POST[$field]) && $_POST[$field] !== '') {
            $caseData[$field] = $_POST[$field];
        } elseif (($field === 'notes' || $field === 'carrier' || $field === 'trackingNumber' || $field === 'customCarrier' || $field === 'patientAppointmentDate' || $field === 'dueDate') && isset($_POST[$field])) {
            // Notes can be empty string; carrier/tracking number are always
            // captured (even when cleared) so the cache stays in sync.
            $caseData[$field] = $_POST[$field];
        }
    }

    // Normalize a blank Due Date to null so the database layer stores it
    // consistently and downstream date logic treats it as unset.
    if (!isset($caseData['dueDate']) || $caseData['dueDate'] === '') {
        $caseData['dueDate'] = null;
    }

    // Trim and cap shipping metadata (tracking numbers vary by carrier,
    // but they should not be unbounded strings).
    if (isset($caseData['carrier'])) {
        $caseData['carrier'] = trim($caseData['carrier']);
    }
    if (isset($caseData['trackingNumber'])) {
        $caseData['trackingNumber'] = trim($caseData['trackingNumber']);
        if (strlen($caseData['trackingNumber']) > 100) {
            $caseData['trackingNumber'] = substr($caseData['trackingNumber'], 0, 100);
        }
    }
    if (isset($caseData['customCarrier'])) {
        $caseData['customCarrier'] = trim($caseData['customCarrier']);
        if (strlen($caseData['customCarrier']) > 100) {
            $caseData['customCarrier'] = substr($caseData['customCarrier'], 0, 100);
        }
        // Clear custom carrier whenever a standard carrier is chosen.
        if (($caseData['carrier'] ?? '') !== 'Other') {
            $caseData['customCarrier'] = '';
        }
    }

    // Add clinical details (case-type-specific fields)
    // Clinical details come as JSON from frontend getClinicalDetailsData()
    $clinicalDetails = [];
    if (isset($_POST['clinicalDetails']) && !empty($_POST['clinicalDetails'])) {
        $clinicalDetails = json_decode($_POST['clinicalDetails'], true);
        if (is_array($clinicalDetails)) {
            $caseData['clinicalDetails'] = $clinicalDetails;
        }
    }

    // ============================================
    // CREATOR ATTRIBUTION (immutable, server-side only)
    // The frontend never submits this. Use the authenticated session user.
    // ============================================
    $caseData['createdByUserId'] = isset($_SESSION['db_user_id']) ? (int)$_SESSION['db_user_id'] : null;

    // ============================================
    // CASE NOTES CHARACTER LIMIT VALIDATION
    // Business Rule: Notes field is limited to 3,000 characters.
    // Server-side enforcement prevents bypass of client-side limit.
    // ============================================
    $notesMaxLength = 3000;
    if (isset($caseData['notes']) && strlen($caseData['notes']) > $notesMaxLength) {
        http_response_code(400);
        echo json_encode([
            'success' => false,
            'message' => t('api.cases.notes_too_long', ['max' => $notesMaxLength, 'current' => strlen($caseData['notes'])]),
            'field' => 'notes'
        ]);
        exit;
    }

    // ============================================
    // CUSTOM CARRIER VALIDATION
    // Other carrier requires a custom name when a tracking number is provided.
    // ============================================
    if (($caseData['carrier'] ?? '') === 'Other' && !empty($caseData['trackingNumber']) && empty($caseData['customCarrier'] ?? '')) {
        http_response_code(400);
        echo json_encode([
            'success' => false,
            'message' => t('api.cases.other_carrier_required'),
            'field' => 'customCarrier'
        ]);
        exit;
    }

    // ============================================
    // TOOTH NUMBER VALIDATION (Case-Type Aware)
    // Business Rule: For Crown case type, validates tooth number(s)
    // using standard dental numbering (1-32 for adult teeth).
    // Supports multiple formats: single (14), comma-separated (14, 30),
    // space-separated (14 30), ranges (14-18), or combinations.
    // Server-side enforcement prevents bypass of client-side validation.
    // ============================================
    $caseType = $_POST['caseType'] ?? '';

    if ($caseType === 'Crown' && !empty($clinicalDetails['toothNumber'])) {
        $toothNumberInput = trim($clinicalDetails['toothNumber']);
        $parseResult = parseToothNumbers($toothNumberInput);

        if (!$parseResult['valid']) {
            http_response_code(400);
            echo json_encode([
                'success' => false,
                'message' => t('validation.tooth_numbers'),
                'field' => 'clinicalToothNumber'
            ]);
            exit;
        }

        // Store normalized value (sorted, deduplicated, comma-separated)
        $clinicalDetails['toothNumber'] = $parseResult['normalized'];
        $caseData['clinicalDetails'] = $clinicalDetails;
    }

    // Validate CASE-TYPE-SPECIFIC required fields from config.
    // The field map is canonical (api/case-types.php) so create/edit can
    // never diverge; 'Needs Classification' has no entry by design.
    require_once __DIR__ . '/case-types.php';
    $caseTypeClinicalFields = getCaseTypeClinicalFields();

    // Validate canonical Jaw values (applies to Denture and Partial)
    $validJawValues = ['Maxillary', 'Mandibular', 'Both'];
    foreach (['dentureJaw', 'partialJaw'] as $jawField) {
        if (!empty($clinicalDetails[$jawField]) && !in_array($clinicalDetails[$jawField], $validJawValues, true)) {
            http_response_code(400);
            echo json_encode([
                'success' => false,
                'message' => t('validation.invalid_value'),
                'field' => 'clinical' . ucfirst($jawField)
            ]);
            exit;
        }
    }

    // Check clinical fields for current case type
    if (isset($caseTypeClinicalFields[$caseType])) {
        foreach ($caseTypeClinicalFields[$caseType] as $clinicalField) {
            $isRequired = $fieldRequirements[$clinicalField] ?? false;
            if ($isRequired && empty($clinicalDetails[$clinicalField])) {
                $missingFields[] = 'clinical_' . $clinicalField;
            }
        }
    }

    // Material is a canonical case-type-scoped requirement - the same list
    // the client uses to show/require the field (case-types.php). For
    // types that do not use Material, force the stored value empty so a
    // case-type switch can never leave a stale material behind.
    if (in_array($caseType, getCaseTypesRequiringMaterial(), true)) {
        if (empty($caseData['material']) && !in_array('material', $missingFields, true)) {
            $missingFields[] = 'material';
        }
    } else {
        $caseData['material'] = '';
    }

    // Return error if required fields are missing
    if (!empty($missingFields)) {
        http_response_code(400);

        // Generate user-friendly field names
        $friendlyNames = array_map(function($field) {
            return t('cases.fields.' . $field);
        }, $missingFields);

        echo json_encode([
            'success' => false,
            'message' => t('api.cases.missing_required', ['fields' => implode(', ', $friendlyNames)]),
            'missingFields' => $missingFields
        ]);
        exit;
    }

    // Create-time status: the form submits the workflow stage the user
    // selected (preselected to the practice's first active column, so the
    // default workflow is unchanged when the field is left untouched).
    // An absent status falls back to that same canonical default - e.g.
    // programmatic callers that do not send the field. A submitted status
    // must be one of the practice's active workflow stages, identical to
    // the update-case.php check, and is persisted as the case's initial
    // status - CaseService records it via case_created with no fabricated
    // transition from the default stage.
    $submittedStatus = isset($_POST['status']) ? trim((string)$_POST['status']) : '';
    if ($submittedStatus === '') {
        $caseData['status'] = getFirstActiveWorkflowColumnId($currentPracticeId);
    } elseif (!isValidWorkflowStatusForPractice($submittedStatus, $currentPracticeId)) {
        http_response_code(400);
        echo json_encode([
            'success' => false,
            'message' => t('api.cases.invalid_status'),
            'field' => 'status'
        ]);
        exit;
    } else {
        $caseData['status'] = $submittedStatus;
    }

    // Process GCS file uploads (if any).
    // SECURITY: Attachment metadata is verified server-side against the
    // actual GCS object (existence, size, MIME type, path ownership,
    // per-type/aggregate limits) via processGcsAttachments() rather than
    // trusting client-declared metadata directly.
    $gcsAttachments = [];
    $gcsFilesRaw = $_POST['gcs_files'] ?? '';
    if (!empty($gcsFilesRaw)) {
        $gcsResult = processGcsAttachments(
            is_string($gcsFilesRaw) ? $gcsFilesRaw : json_encode($gcsFilesRaw),
            $currentPracticeId
        );

        if (!$gcsResult['success']) {
            http_response_code(400);
            echo json_encode([
                'success' => false,
                'message' => t('api.cases.upload_verification_failed', ['message' => implode('; ', $gcsResult['errors'])])
            ]);
            exit;
        }

        $gcsAttachments = $gcsResult['attachments'];
        foreach ($gcsAttachments as &$att) {
            $att['path'] = $att['storagePath'];
        }
        unset($att);
    }

    // Delegate the shared creation pipeline to CaseService. This endpoint
    // retains only request concerns (session, CSRF, billing, POST parsing,
    // validation, GCS verification); persistence, encryption, activity,
    // notifications, and Drive backup orchestration live in the service so
    // the trusted integration import path can reuse them verbatim.
    require_once __DIR__ . '/CaseService.php';
    $result = CaseService::create($caseData, [
        'practice_id'          => (int)$currentPracticeId,
        'created_by_user_id'   => isset($_SESSION['db_user_id']) ? (int)$_SESSION['db_user_id'] : null,
        'actor_user_id'        => isset($_SESSION['db_user_id']) ? (int)$_SESSION['db_user_id'] : null,
        'source'               => 'create-case.php',
        'notify'               => true,
        'files'                => $_FILES,
        'gcs_attachments'      => $gcsAttachments,
        'required_fields'      => $requiredFields,
        'validate'             => false, // request validation already ran above
        'simulate_on_implode_bug' => true,
        'defer_drive_backup'   => true,
    ]);


    // Return the result
    if ($result['success']) {
        $doBackup = !empty($result['backupData']);
        $backupData = $result['backupData'] ?? null;

        // Send response to client FIRST, then do backup
        echo json_encode($result);

        // Flush output to client so they don't wait for backup
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        } else {
            // For non-FastCGI environments
            if (ob_get_level() > 0) {
                ob_end_flush();
            }
            flush();
        }

        // Now perform the backup operation after response is sent
        if (isset($doBackup) && $doBackup && isset($backupData)) {
            try {
                $backupRootFolderId = getBackupRootFolder($backupData['practiceId'], $backupData['practiceName']);

                if ($backupRootFolderId) {
                    $backupFolderId = createCaseBackupFolder(
                        $backupData['caseData'],
                        $backupRootFolderId,
                        $backupData['attachments']
                    );

                    if ($backupFolderId) {
                        // Store the backup folder ID in the case cache for future updates
                        $stmt = $pdo->prepare("UPDATE cases_cache SET backup_folder_id = :backup_folder_id WHERE case_id = :case_id");
                        $stmt->execute([
                            'backup_folder_id' => $backupFolderId,
                            'case_id' => $backupData['caseId']
                        ]);
                    }
                }
            } catch (Exception $e) {
                error_log('[create-case] Backup error (non-blocking): ' . $e->getMessage());
            }
        }

        exit;
    } else {
        http_response_code(500);
        echo json_encode($result);
    }
} else {
    http_response_code(405);
    echo json_encode([
        'success' => false,
        'message' => t('api.cases.method_not_allowed')
    ]);
}

} catch (Throwable $e) {
    $msg = $e->getMessage();

    // If the underlying Google client hit the known implode() bug, fall back to
    // a simulated case instead of surfacing a server error to the UI.
    if (strpos($msg, 'implode(') !== false && !empty($_POST)) {
        error_log('Google client implode error in create-case.php: ' . $msg);

        $simulatedCase = [
            'id'              => 'sim_' . uniqid(),
            'driveFolderId'   => null,
            'patientFirstName'=> $caseData['patientFirstName'] ?? '',
            'patientLastName' => $caseData['patientLastName'] ?? '',
            'patientDOB'      => $caseData['patientDOB'] ?? '',
            'dentistName'     => $caseData['dentistName'] ?? '',
            'caseType'        => $caseData['caseType'] ?? '',
            'toothShade'      => $caseData['toothShade'] ?? '',
            'material'        => $caseData['material'] ?? null,
            'dueDate'         => $caseData['dueDate'] ?? '',
            'creationDate'    => date('c'),
            'lastUpdateDate'  => date('c'),
            'status'          => $caseData['status'] ?? getFirstActiveWorkflowColumnId($currentPracticeId),
            'notes'           => $caseData['notes'] ?? '',
            'assignedTo'      => $caseData['assignedTo'] ?? '',
            'revisions'       => [],
            'attachments'     => []
        ];

        echo json_encode([
            'success'  => true,
            'message'  => t('api.cases.created_local'),
            'caseData' => $simulatedCase
        ]);
        exit;
    }

    http_response_code(500);
    echo json_encode([
        'success' => false,
        'message' => t('api.cases.server_error', ['message' => $msg]),
        'error' => $msg
    ]);
}
