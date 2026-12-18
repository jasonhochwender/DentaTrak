<?php
// Update Case API endpoint
require_once __DIR__ . '/session.php'; // centralized session handling
header('Content-Type: application/json');
require_once __DIR__ . '/practice-security.php';
require_once __DIR__ . '/organization-access.php';
require_once __DIR__ . '/workflow-stages.php';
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
require_once __DIR__ . '/lab-acknowledgment.php';
require_once __DIR__ . '/integrations/IntegrationOutbound.php';
require_once __DIR__ . '/field-semantics.php';

/**
 * For fields the edit form round-trips lossily (day-precision date inputs,
 * textarea whitespace), a submitted value semantically identical to the
 * stored value is not a user change. Substituting the stored value before
 * comparison and merge means format-level resubmission neither rewrites
 * the field nor misattributes authorship in changed_fields - the round-trip
 * truncation that manufactured false integration conflicts. A genuinely
 * different submitted value passes through untouched.
 */
function preserveSemanticEqualValues(array $caseData, array $existingDecrypted): array {
    foreach (['dueDate', 'patientAppointmentDate', 'notes'] as $field) {
        if (!array_key_exists($field, $caseData)) {
            continue;
        }
        $submitted = $caseData[$field];
        $existing = $existingDecrypted[$field] ?? null;
        $submittedStr = is_string($submitted) ? $submitted : null;
        $existingStr = is_string($existing) ? $existing : null;
        if (fieldValuesSemanticallyEqual($field, $submittedStr, $existingStr)) {
            $caseData[$field] = $existing;
        }
    }
    return $caseData;
}

// Set security headers
setApiSecurityHeaders();

// SECURITY: Require valid practice context before any case operations
$currentPracticeId = requireValidPracticeContext();
$terminalStatus = getLastActiveWorkflowColumnId($currentPracticeId);

// Validate CSRF token for POST requests
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrfToken();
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
        'message' => t('api.cases.server_error', ['message' => $errstr]),
        'error' => $errstr
    ]);
    exit;
});

try {
    // Load Google Drive integration
    require_once __DIR__ . '/google-drive.php';

    // Apply attachment category reassignments to the case's own attachment
    // records. This is a metadata-only change: the clinical category stored
    // in attachment.type is updated in place; the storage object, its path,
    // and every other field are untouched. Records are matched by stable
    // attachment id first, then storagePath as a fallback. The target type
    // is validated against the same canonical category list the upload
    // pipeline uses (records store the ucfirst()ed form of it).
    function applyAttachmentReassignments(array &$attachments, $reassignments) {
        $validTypes = ['photos', 'intraoralScans', 'facialScans', 'photogrammetry', 'completedDesigns'];
        $applied = 0;
        if (!is_array($reassignments)) {
            return $applied;
        }
        foreach ($reassignments as $reassignment) {
            if (!is_array($reassignment)) {
                continue;
            }
            $newType = $reassignment['type'] ?? null;
            if (!in_array($newType, $validTypes, true)) {
                continue;
            }
            $attachmentId = $reassignment['attachmentId'] ?? null;
            $storagePath = $reassignment['storagePath'] ?? null;
            if (!$attachmentId && !$storagePath) {
                continue;
            }
            foreach ($attachments as &$attachment) {
                $matches = ($attachmentId && isset($attachment['id']) && $attachment['id'] == $attachmentId)
                    || ($storagePath && ($attachment['storagePath'] ?? '') === $storagePath);
                if ($matches) {
                    $attachment['type'] = ucfirst($newType);
                    $applied++;
                    break;
                }
            }
            unset($attachment);
        }
        return $applied;
    }

    // Function to update case in database only (when Google Drive fails)
    function updateCaseInDatabaseOnly($caseData, $files = [], $filesToDelete = [], $attachmentReassignments = []) {
        global $pdo;
        try {
            // Get existing case data from cache to preserve attachments and other fields
            $existingCase = getCaseFromCache($caseData['id']);

            // Detect meaningful field changes BEFORE the merge below
            // overwrites $caseData, so callers (and case_updated activity
            // logging) can tell which fields were edited. Field set and
            // comparison style mirror the Drive path in updateCase() below
            // so the audit trail is identical regardless of which path ran.
            // $existingCase holds still-encrypted PII ciphertext from the DB,
            // so it is decrypted for comparison only - the merge still uses
            // the original encrypted values.
            $changedFields = [];
            if ($existingCase && is_array($existingCase)) {
                $existingForDiff = PIIEncryption::decryptCaseData($existingCase);
                $caseData = preserveSemanticEqualValues($caseData, $existingForDiff);

                // Strict comparisons (null and '' are distinct), matching
                // the Drive path's required-field checks.
                foreach (['patientFirstName', 'patientLastName', 'patientDOB', 'dentistName',
                          'caseType', 'dueDate', 'status'] as $field) {
                    if (array_key_exists($field, $caseData)
                        && ($existingForDiff[$field] ?? null) !== ($caseData[$field] ?? null)) {
                        $changedFields[] = $field;
                    }
                }

                // Lenient comparisons (null and '' both mean empty), matching
                // the Drive path's optional-field checks.
                foreach (['material', 'patientAppointmentDate', 'notes', 'patientGender',
                          'carrier', 'trackingNumber', 'customCarrier',
                          'assignedTo', 'toothShade'] as $field) {
                    if (array_key_exists($field, $caseData)
                        && ($existingForDiff[$field] ?? '') !== ($caseData[$field] ?? '')) {
                        $changedFields[] = $field;
                    }
                }

                if (array_key_exists('clinicalDetails', $caseData)
                    && json_encode($existingForDiff['clinicalDetails'] ?? []) !== json_encode($caseData['clinicalDetails'] ?? [])) {
                    $changedFields[] = 'clinicalDetails';
                }
            }

            // Merge existing case data with new data (new data takes precedence)
            if ($existingCase && is_array($existingCase)) {
                $caseData = array_merge($existingCase, $caseData);
            }

            // Server-authoritative status timestamp: when this save actually
            // transitions the case status, stamp status_changed_at now.
            // The merged value otherwise just carries the stored one
            // forward, so a non-status save can never modify it.
            if (in_array('status', $changedFields, true)) {
                $caseData['statusChangedAt'] = date('c');
            }
            
            $existingAttachments = [];
            if (isset($caseData['attachments'])) {
                $existingAttachments = $caseData['attachments'];
                // Flatten if nested by type
                if (is_array($existingAttachments) && !isset($existingAttachments[0])) {
                    $flattened = [];
                    foreach ($existingAttachments as $type => $typeAttachments) {
                        if (is_array($typeAttachments)) {
                            foreach ($typeAttachments as $att) {
                                $att['type'] = ucfirst($type);
                                $flattened[] = $att;
                            }
                        }
                    }
                    $existingAttachments = $flattened;
                }
            }
            
            // Handle file deletions
            // SECURITY: The authoritative storage path is looked up from the
            // case's own existing attachment record (never trusted from the
            // client), then the GCS object is physically deleted to reclaim
            // storage.
            if (!empty($filesToDelete) && is_array($filesToDelete)) {
                foreach ($filesToDelete as $fileInfo) {
                    $attachmentId = $fileInfo['attachmentId'] ?? null;
                    if ($attachmentId) {
                        foreach ($existingAttachments as $att) {
                            if (isset($att['id']) && $att['id'] == $attachmentId
                                && ($att['storageType'] ?? '') === 'gcs' && !empty($att['storagePath'])) {
                                if (!deleteGcsObject($att['storagePath'])) {
                                    error_log("[update-case] Failed to delete GCS object {$att['storagePath']} for attachment {$attachmentId}");
                                }
                                break;
                            }
                        }
                        $existingAttachments = array_filter($existingAttachments, function($att) use ($attachmentId) {
                            return !isset($att['id']) || $att['id'] != $attachmentId;
                        });
                    }
                }
                $existingAttachments = array_values($existingAttachments);
            }

            // Category reassignments: metadata-only type updates on the
            // case's own attachment records (deletions already applied, so a
            // file cannot be both deleted and reassigned).
            $reassignedCount = applyAttachmentReassignments($existingAttachments, $attachmentReassignments);

            // Process GCS file uploads (new direct-to-GCS flow).
            // SECURITY: Attachment metadata is verified server-side against the
            // actual GCS object (existence, size, MIME type, path ownership,
            // per-type/aggregate limits) via processGcsAttachments() rather than
            // trusting client-declared metadata directly.
            global $currentPracticeId;
            $gcsFilesRaw = $_POST['gcs_files'] ?? '';
            if (!empty($gcsFilesRaw)) {
                $gcsResult = processGcsAttachments(
                    is_string($gcsFilesRaw) ? $gcsFilesRaw : json_encode($gcsFilesRaw),
                    $currentPracticeId
                );

                if (!$gcsResult['success']) {
                    return [
                        'success' => false,
                        'message' => t('api.cases.upload_verification_failed', ['message' => implode('; ', $gcsResult['errors'])])
                    ];
                }

                // Build set of existing storage paths to prevent duplicates
                $existingPaths = [];
                foreach ($existingAttachments as $att) {
                    $path = $att['storagePath'] ?? $att['path'] ?? '';
                    if (!empty($path)) {
                        $existingPaths[$path] = true;
                    }
                }

                foreach ($gcsResult['attachments'] as $attachment) {
                    $storagePath = $attachment['storagePath'];
                    if (!empty($existingPaths[$storagePath])) {
                        continue;
                    }
                    $attachment['path'] = $storagePath;
                    $existingAttachments[] = $attachment;
                    $existingPaths[$storagePath] = true;
                }
            }

            // SECURITY: Legacy local $_FILES attachment path is disabled.
            // All attachments must go through the GCS signed-URL flow above.
            $attachmentTypes = ['photos', 'intraoralScans', 'facialScans', 'photogrammetry', 'completedDesigns'];

            foreach ($attachmentTypes as $type) {
                if (isset($files[$type]) && !empty($files[$type]['name'][0])) {
                    return [
                        'success' => false,
                        'message' => t('api.cases.direct_uploads_not_supported')
                    ];
                }
            }
            
            // Update case data with attachments
            $caseData['attachments'] = $existingAttachments;
            
            // Encrypt the case data before saving to cache
            $encryptedCaseData = PIIEncryption::encryptCaseData($caseData);
            saveCaseToCache($encryptedCaseData);
            
            return [
                'success' => true,
                'message' => t('api.cases.updated_db_only'),
                'caseData' => $caseData,
                'driveFolderId' => $caseData['driveFolderId'] ?? null,
                'changedFields' => $changedFields,
                'attachmentsReassigned' => $reassignedCount
            ];
        } catch (Exception $e) {
            return [
                'success' => false,
                'message' => t('api.cases.failed_to_update', ['message' => $e->getMessage()])
            ];
        }
    }

    // Function to update a case in Google Drive
    function updateCase($caseId, $caseData, $files, $filesToDelete = [], $attachmentReassignments = []) {
        global $pdo;
        try {
            // Check if Google Drive backup is enabled
            $backupEnabled = isGoogleDriveBackupEnabled();

            // If backup is not enabled, just update the database
            if (!$backupEnabled) {
                return updateCaseInDatabaseOnly($caseData, $files, $filesToDelete, $attachmentReassignments);
            }

            $client = getGoogleClient();

            // Check for valid access token - if not available, fall back to database-only update
            if (!$client->getAccessToken() || $client->isAccessTokenExpired()) {
                // Google Drive token expired - update database only with warning
                $result = updateCaseInDatabaseOnly($caseData, $files, $filesToDelete, $attachmentReassignments);
                if ($result['success']) {
                    $result['warning'] = t('api.cases.google_drive_session_expired');
                }
                return $result;
            }
            
            $service = new Google_Service_Drive($client);
            
            // Get the case folder ID from the passed caseData
            $caseFolderId = $caseData['driveFolderId'] ?? null;
            if (!$caseFolderId) {
                try {
                    // Search for a folder with the case ID as its name
                    $folderResponse = $service->files->listFiles([
                        'q' => "name='" . addslashes($caseData['id']) . "' and mimeType='application/vnd.google-apps.folder' and trashed=false",
                        'fields' => 'files(id,name,parents)'
                    ]);
                    
                    if (count($folderResponse->getFiles()) > 0) {
                        $caseFolderId = $folderResponse->getFiles()[0]->getId();
                        
                        // Update the case data with the found folder ID
                        $caseData['driveFolderId'] = $caseFolderId;
                        
                        // Update the cache with the found drive folder ID so this doesn't happen again
                        try {
                            $updateStmt = $pdo->prepare("UPDATE cases_cache SET drive_folder_id = :drive_folder_id WHERE case_id = :case_id");
                            $updateStmt->execute([
                                'drive_folder_id' => $caseFolderId,
                                'case_id' => $caseData['id']
                            ]);
                        } catch (Exception $e) {
                        }
                    } else {
                        // Create a new folder for this case
                        $folderName = $caseData['id'];
                        $folderMetadata = new Google_Service_Drive_DriveFile([
                            'name' => $folderName,
                            'mimeType' => 'application/vnd.google-apps.folder'
                        ]);
                        
                        $createdFolder = $service->files->create($folderMetadata, [
                            'fields' => 'id,name'
                        ]);
                        
                        $caseFolderId = $createdFolder->getId();
                        
                        // Update the case data with the new folder ID
                        $caseData['driveFolderId'] = $caseFolderId;
                        
                        // Update the cache with the new drive folder ID
                        try {
                            $updateStmt = $pdo->prepare("UPDATE cases_cache SET drive_folder_id = :drive_folder_id WHERE case_id = :case_id");
                            $updateStmt->execute([
                                'drive_folder_id' => $caseFolderId,
                                'case_id' => $caseData['id']
                            ]);
                        } catch (Exception $e) {
                        }
                    }
                } catch (Exception $e) {
                    // Continue without Google Drive - just update database
                    return updateCaseInDatabaseOnly($caseData, $files, $filesToDelete, $attachmentReassignments);
                }
            }
            
            // Find the case.json file in the folder
            $fileResponse = $service->files->listFiles([
                'q' => "'$caseFolderId' in parents and name='case.json' and trashed=false"
            ]);
            
            if (count($fileResponse->getFiles()) === 0) {
                // Create the case.json file if it doesn't exist
                $caseJsonContent = json_encode($caseData, JSON_PRETTY_PRINT);
                $fileMetadata = new Google_Service_Drive_DriveFile([
                    'name' => 'case.json',
                    'parents' => [$caseFolderId]
                ]);
                
                $createdFile = $service->files->create($fileMetadata, [
                    'data' => $caseJsonContent,
                    'mimeType' => 'application/json',
                    'uploadType' => 'multipart',
                    'fields' => 'id'
                ]);
                
                $caseFileId = $createdFile->getId();
            } else {
                $caseFileId = $fileResponse->getFiles()[0]->getId();
            }
            
            // Get current case data
            $content = $service->files->get($caseFileId, ['alt' => 'media']);
            $existingCaseData = json_decode($content->getBody()->getContents(), true);
            
            if (!$existingCaseData) {
                return [
                    'success' => false,
                    'message' => t('api.cases.failed_to_parse')
                ];
            }
            
            // Decrypt existing case data for comparison
            $existingCaseData = PIIEncryption::decryptCaseData($existingCaseData);
            $caseData = preserveSemanticEqualValues($caseData, $existingCaseData);

            // Update case data with new values
            $changedFields = [];
            
            if ($existingCaseData['patientFirstName'] !== $caseData['patientFirstName']) {
                $changedFields[] = 'patientFirstName';
            }
            if ($existingCaseData['patientLastName'] !== $caseData['patientLastName']) {
                $changedFields[] = 'patientLastName';
            }
            if ($existingCaseData['patientDOB'] !== $caseData['patientDOB']) {
                $changedFields[] = 'patientDOB';
            }
            if ($existingCaseData['dentistName'] !== $caseData['dentistName']) {
                $changedFields[] = 'dentistName';
            }
            if ($existingCaseData['caseType'] !== $caseData['caseType']) {
                $changedFields[] = 'caseType';
            }
            if (($existingCaseData['material'] ?? '') !== ($caseData['material'] ?? '')) {
                $changedFields[] = 'material';
            }
            if ($existingCaseData['dueDate'] !== $caseData['dueDate']) {
                $changedFields[] = 'dueDate';
            }
            if (($existingCaseData['patientAppointmentDate'] ?? '') !== ($caseData['patientAppointmentDate'] ?? '')) {
                $changedFields[] = 'patientAppointmentDate';
            }
            if ($existingCaseData['status'] !== $caseData['status']) {
                $changedFields[] = 'status';
            }
            if (($existingCaseData['notes'] ?? '') !== ($caseData['notes'] ?? '')) {
                $changedFields[] = 'notes';
            }
            if (($existingCaseData['patientGender'] ?? '') !== ($caseData['patientGender'] ?? '')) {
                $changedFields[] = 'patientGender';
            }
            if (json_encode($existingCaseData['clinicalDetails'] ?? []) !== json_encode($caseData['clinicalDetails'] ?? [])) {
                $changedFields[] = 'clinicalDetails';
            }
            if (($existingCaseData['carrier'] ?? '') !== ($caseData['carrier'] ?? '')) {
                $changedFields[] = 'carrier';
            }
            if (($existingCaseData['trackingNumber'] ?? '') !== ($caseData['trackingNumber'] ?? '')) {
                $changedFields[] = 'trackingNumber';
            }
            if (($existingCaseData['customCarrier'] ?? '') !== ($caseData['customCarrier'] ?? '')) {
                $changedFields[] = 'customCarrier';
            }
            // Assigned To and Tooth Shade were silently writable without an
            // audit trail - a lab reassignment via Edit Case is exactly the
            // kind of change changed_fields exists to record.
            if (array_key_exists('assignedTo', $caseData)
                && ($existingCaseData['assignedTo'] ?? '') !== ($caseData['assignedTo'] ?? '')) {
                $changedFields[] = 'assignedTo';
            }
            if (array_key_exists('toothShade', $caseData)
                && ($existingCaseData['toothShade'] ?? '') !== ($caseData['toothShade'] ?? '')) {
                $changedFields[] = 'toothShade';
            }

            // Server-authoritative status timestamp: when this save actually
            // transitions the case status, stamp status_changed_at now.
            // statusChangedAt is never copied from $caseData, so a non-status
            // save (or a stale client-supplied value) cannot modify it.
            if (in_array('status', $changedFields, true)) {
                $existingCaseData['statusChangedAt'] = date('c');
            }

            $existingCaseData['patientFirstName'] = $caseData['patientFirstName'];
            $existingCaseData['patientLastName'] = $caseData['patientLastName'];
            $existingCaseData['patientDOB'] = $caseData['patientDOB'];
            $existingCaseData['patientGender'] = $caseData['patientGender'] ?? null;
            $existingCaseData['dentistName'] = $caseData['dentistName'];
            $existingCaseData['caseType'] = $caseData['caseType'];
            $existingCaseData['toothShade'] = $caseData['toothShade'];
            $existingCaseData['material'] = $caseData['material'] ?? null;
            $existingCaseData['dueDate'] = $caseData['dueDate'];
            $existingCaseData['patientAppointmentDate'] = $caseData['patientAppointmentDate'] ?? ($existingCaseData['patientAppointmentDate'] ?? '');
            $existingCaseData['status'] = $caseData['status'];
            $existingCaseData['notes'] = $caseData['notes'] ?? '';
            // Assigned To (including clearing it to empty) - see the
            // matching comment above where $caseData['assignedTo'] is built.
            $existingCaseData['assignedTo'] = $caseData['assignedTo'] ?? ($existingCaseData['assignedTo'] ?? null);
            $existingCaseData['carrier'] = $caseData['carrier'] ?? ($existingCaseData['carrier'] ?? '');
            $existingCaseData['trackingNumber'] = $caseData['trackingNumber'] ?? ($existingCaseData['trackingNumber'] ?? '');
            $existingCaseData['customCarrier'] = $caseData['customCarrier'] ?? ($existingCaseData['customCarrier'] ?? '');
            $existingCaseData['clinicalDetails'] = $caseData['clinicalDetails'] ?? [];
            $existingCaseData['lastUpdateDate'] = date('c'); // Update the timestamp
            
            // Encrypt PII before saving
            $encryptedCaseData = PIIEncryption::encryptCaseData($existingCaseData);
            
            // Process files marked for deletion.
            // SECURITY: The authoritative storage path is looked up from the
            // case's own existing attachment record (never trusted from the
            // client), then the GCS object is physically deleted to reclaim
            // storage. Legacy Google Drive fileId-based deletion has been
            // removed since all current attachments are GCS-backed.
            if (!empty($filesToDelete)) {
                foreach ($filesToDelete as $fileToDelete) {
                    $attachmentId = $fileToDelete['attachmentId'] ?? null;
                    if (!$attachmentId) {
                        continue;
                    }

                    if (isset($existingCaseData['attachments']) && is_array($existingCaseData['attachments'])) {
                        foreach ($existingCaseData['attachments'] as $attachment) {
                            if (isset($attachment['id']) && $attachment['id'] == $attachmentId
                                && ($attachment['storageType'] ?? '') === 'gcs' && !empty($attachment['storagePath'])) {
                                if (!deleteGcsObject($attachment['storagePath'])) {
                                    error_log("[update-case] Failed to delete GCS object {$attachment['storagePath']} for attachment {$attachmentId}");
                                }
                                break;
                            }
                        }

                        // Remove attachment from case data
                        $existingCaseData['attachments'] = array_filter($existingCaseData['attachments'], function($attachment) use ($attachmentId) {
                            return !isset($attachment['id']) || $attachment['id'] != $attachmentId;
                        });
                        // Re-index array
                        $existingCaseData['attachments'] = array_values($existingCaseData['attachments']);
                    }
                }
                
                // Log the file deletions as activity
                logCaseActivity(
                    $caseId,
                    'attachments_deleted',
                    null,
                    null,
                    ['files_deleted' => count($filesToDelete)]
                );
            }

            // Category reassignments: metadata-only type updates on the
            // case's own attachment records (deletions already applied, so a
            // file cannot be both deleted and reassigned).
            $reassignedCount = 0;
            if (isset($existingCaseData['attachments']) && is_array($existingCaseData['attachments'])) {
                $reassignedCount = applyAttachmentReassignments($existingCaseData['attachments'], $attachmentReassignments);
            }

            // Process GCS file uploads (new direct-to-GCS flow).
            // SECURITY: Attachment metadata is verified server-side against the
            // actual GCS object (existence, size, MIME type, path ownership,
            // per-type/aggregate limits) via processGcsAttachments() rather than
            // trusting client-declared metadata directly.
            global $currentPracticeId;
            $gcsFilesRaw = $_POST['gcs_files'] ?? '';
            if (!empty($gcsFilesRaw)) {
                if (!isset($existingCaseData['attachments']) || !is_array($existingCaseData['attachments'])) {
                    $existingCaseData['attachments'] = [];
                }

                $gcsResult = processGcsAttachments(
                    is_string($gcsFilesRaw) ? $gcsFilesRaw : json_encode($gcsFilesRaw),
                    $currentPracticeId
                );

                if (!$gcsResult['success']) {
                    return [
                        'success' => false,
                        'message' => t('api.cases.upload_verification_failed', ['message' => implode('; ', $gcsResult['errors'])])
                    ];
                }

                // Build set of existing storage paths to prevent duplicates
                $existingPaths = [];
                foreach ($existingCaseData['attachments'] as $att) {
                    $path = $att['storagePath'] ?? $att['path'] ?? '';
                    if (!empty($path)) {
                        $existingPaths[$path] = true;
                    }
                }

                foreach ($gcsResult['attachments'] as $attachment) {
                    $storagePath = $attachment['storagePath'];
                    if (!empty($existingPaths[$storagePath])) {
                        continue;
                    }
                    $attachment['path'] = $storagePath;
                    $existingCaseData['attachments'][] = $attachment;
                    $existingPaths[$storagePath] = true;
                }
            }

            // SECURITY: Legacy local $_FILES attachment path is disabled.
            // All attachments must go through the GCS signed-URL flow above.
            $attachmentTypes = ['photos', 'intraoralScans', 'facialScans', 'photogrammetry', 'completedDesigns'];

            foreach ($attachmentTypes as $type) {
                if (isset($files[$type]) && !empty($files[$type]['name'][0])) {
                    return [
                        'success' => false,
                        'message' => t('api.cases.direct_uploads_not_supported')
                    ];
                }
            }
            
            // Update case.json file in Drive with encrypted data
            $updatedFile = new Google_Service_Drive_DriveFile();
            $service->files->update($caseFileId, $updatedFile, [
                'data' => json_encode($encryptedCaseData, JSON_PRETTY_PRINT),
                'mimeType' => 'application/json',
                'uploadType' => 'multipart'
            ]);
            
            return [
                'success' => true,
                'message' => t('api.cases.updated_success'),
                'caseData' => $existingCaseData, // Return decrypted data for UI
                'changedFields' => $changedFields,
                'attachmentsReassigned' => $reassignedCount ?? 0
            ];
        } catch (Exception $e) {

            return [
                'success' => false,
                'message' => t('api.cases.error_updating', ['message' => $e->getMessage()])
            ];
        }
    }

    // Check if backup is enabled and the practice has a Drive folder configured
    if (isGoogleDriveBackupEnabled() && !isPracticeCreatorDriveConnected()) {
        http_response_code(401);
        echo json_encode([
            'success' => false,
            'drive_not_connected' => true,
            'message' => t('api.cases.drive_backup_not_connected')
        ]);
        exit;
    }

    // Process form data
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        // Check if we have a case ID
        if (!isset($_POST['caseId']) || empty($_POST['caseId'])) {
            http_response_code(400);
            echo json_encode([
                'success' => false,
                'message' => t('api.cases.case_id_required')
            ]);
            exit;
        }

        // SECURITY: Under the consolidated "All practices" view the case's
        // own practice is resolved server-side (validated against the
        // authorized organization scope); every workflow check, lab-period
        // transition and notification below then applies to the case's
        // actual practice. In single-practice mode this is a no-op.
        $currentPracticeId = resolveCaseScopePracticeId($_POST['caseId']);
        $terminalStatus = getLastActiveWorkflowColumnId($currentPracticeId);

        // SECURITY: Verify this case belongs to the current practice and,
        // for Assigned Only users, is assigned to them, before any edits
        // are processed.
        requireCaseAccess($_POST['caseId'], $currentPracticeId);
        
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
        
        $caseData = [
            'id' => $_POST['caseId'], // Add the case ID
            'driveFolderId' => $_POST['driveFolderId'] ?? null // Make sure we have the folder ID
        ];
        
        // Get version for optimistic locking (concurrent edit detection)
        $expectedVersion = isset($_POST['version']) ? (int)$_POST['version'] : null;
        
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
            } elseif (($field === 'notes' || $field === 'assignedTo' || $field === 'carrier' || $field === 'trackingNumber' || $field === 'customCarrier' || $field === 'patientAppointmentDate' || $field === 'dueDate') && isset($_POST[$field])) {
                // Notes, Assigned To, carrier and tracking number can be intentionally submitted as an
                // empty string (clearing an assignment). This key MUST still
                // be captured here - updateCaseInDatabaseOnly() below does
                // array_merge($existingCase, $caseData), and if this key is
                // ever absent from $caseData, array_merge() silently keeps
                // the OLD assigned_to value instead of clearing it (this was
                // the root cause of a stale assignment label surviving in
                // the database after "Assigned To" was set to None).
                $caseData[$field] = $_POST[$field];
            }
        }
        
        // Normalize a blank Due Date to null so updateCaseInDatabaseOnly()
        // can distinguish "intentionally cleared" from an unset value and
        // the cache layer stores it as NULL.
        if (!isset($caseData['dueDate']) || $caseData['dueDate'] === '') {
            $caseData['dueDate'] = null;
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
        // Shared canonical map (api/case-types.php); 'Needs Classification'
        // has no clinical-field requirements by design.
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

        // Material is a canonical case-type-scoped requirement - the same
        // list the client uses (case-types.php). For types that do not use
        // Material, force the stored value empty so a case-type switch can
        // never leave a stale material behind.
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

        // Authoritative status validation: when a status is supplied, it
        // must be one of the six internal workflow values defined by
        // getWorkflowStageOrder() (cases-cache.php). Reject anything else
        // outright rather than silently coercing it, so an unrecognized
        // string (e.g. a future custom display label) can never be
        // persisted via Edit Case save.
        if (isset($caseData['status']) && !isValidWorkflowStatusForPractice($caseData['status'], $currentPracticeId)) {
            http_response_code(400);
            echo json_encode([
                'success' => false,
                'message' => t('api.cases.invalid_status'),
                'field' => 'status'
            ]);
            exit;
        }
        
        // EARLY VERSION CHECK - must happen BEFORE any data modifications
        // This prevents the race condition where data is modified before conflict is detected
        if ($expectedVersion !== null) {
            $currentVersion = getCaseVersion($_POST['caseId']);
            if ($currentVersion !== null && $currentVersion !== $expectedVersion) {
                // Version mismatch - another user has edited this case
                $currentData = getCaseFromCache($_POST['caseId']);
                http_response_code(409); // Conflict
                echo json_encode([
                    'success' => false,
                    'conflict' => true,
                    'message' => t('api.cases.concurrent_edit'),
                    'expectedVersion' => $expectedVersion,
                    'currentVersion' => $currentVersion,
                    'currentData' => $currentData
                ]);
                exit;
            }
        }
        
        // Update the case
        $filesToDelete = [];
        if (isset($_POST['filesToDelete'])) {
            $filesToDelete = json_decode($_POST['filesToDelete'], true);
            if ($filesToDelete === null) {
                $filesToDelete = [];
            }
        }

        // Category reassignments: [{attachmentId?, storagePath?, type}]
        // validated and applied inside updateCase() against the case's own
        // attachment records - never trusted to point at another case.
        $attachmentReassignments = [];
        if (isset($_POST['attachmentReassignments'])) {
            $decodedReassignments = json_decode($_POST['attachmentReassignments'], true);
            if (is_array($decodedReassignments)) {
                $attachmentReassignments = $decodedReassignments;
            }
        }
        
        // Lab Insights foundation: capture the assignment text as it exists
        // BEFORE this update, so a genuine assignment change can be detected
        // afterward. Must be read before updateCase() overwrites the cache.
        // Also capture the pre-update status here so a backward stage move
        // made via Edit Case (as opposed to board drag/drop) can be detected
        // using the exact same rule as update-case-status.php.
        $previousAssignedToForLabHistory = null;
        $previousStatusForRevision = null;
        $beforeCase = null;
        try {
            $beforeCase = getCaseFromCache($_POST['caseId']);
            if ($beforeCase && is_array($beforeCase)) {
                $previousAssignedToForLabHistory = $beforeCase['assignedTo'] ?? null;
                $previousStatusForRevision = $beforeCase['status'] ?? null;
            } else {
                $prevStmt = $pdo->prepare("SELECT assigned_to, status FROM cases_cache WHERE case_id = :case_id LIMIT 1");
                $prevStmt->execute(['case_id' => $_POST['caseId']]);
                $prevRow = $prevStmt->fetch(PDO::FETCH_ASSOC);
                if ($prevRow) {
                    if ($prevRow['assigned_to'] !== null) {
                        $previousAssignedToForLabHistory = $prevRow['assigned_to'];
                    }
                    $previousStatusForRevision = $prevRow['status'];
                }
            }
        } catch (Exception $e) {
            // Ignore errors fetching previous assignment/status; treated as unknown/empty.
        }

        $result = updateCase($_POST['caseId'], $caseData, $_FILES, $filesToDelete, $attachmentReassignments);

        // Backend-enforced revision count: a backward stage transition must
        // increment the revision count regardless of whether the status
        // change came from board drag/drop (update-case-status.php) or from
        // here (Edit Case save). isBackwardStatusMovement()/
        // incrementCaseRevisionCount() are the same shared functions
        // (cases-cache.php) used by the drag/drop endpoint, so both entry
        // points apply the identical "backward" rule and can never disagree
        // or double-count.
        if ($result['success'] && isset($result['caseData']) && is_array($result['caseData'])) {
            $newStatusForRevision = $result['caseData']['status'] ?? null;
            if (isBackwardStatusMovement($previousStatusForRevision, $newStatusForRevision, $currentPracticeId)) {
                $newRevisionCount = incrementCaseRevisionCount($_POST['caseId']);
                $result['caseData']['revisionCount'] = $newRevisionCount;
                $result['isRegression'] = true;
                logCaseActivity(
                    $_POST['caseId'],
                    'case_regression',
                    $previousStatusForRevision,
                    $newStatusForRevision,
                    [
                        'source' => 'update-case.php',
                        'regression_number' => $newRevisionCount,
                        'reason' => 'Stage moved backward from ' . $previousStatusForRevision . ' to ' . $newStatusForRevision
                    ]
                );
            }
        }

        // Lab Insights foundation: record any lab-assignment-period transition.
        // Runs whenever assignedTo was explicitly submitted (including an
        // explicit clear to empty), so a Lab-designated assignment being
        // cleared here correctly closes its open lab period, exactly like
        // update-case-assignment.php already does.
        if ($result['success'] && isset($caseData['assignedTo'])) {
            recordLabAssignmentChange($_POST['caseId'], $currentPracticeId, $previousAssignedToForLabHistory, $caseData['assignedTo']);
            recordLabAckAssignmentTransition($_POST['caseId'], $currentPracticeId, $previousAssignedToForLabHistory, $caseData['assignedTo'], $_SESSION['db_user_id'] ?? null);
        }

        // Lab Insights: a case reaching Delivered through Edit Case closes
        // its own open lab period (if any); a case regressing FROM
        // Delivered back to a non-terminal status through Edit Case opens
        // a brand-new period if it's still assigned to a currently live
        // lab - same rule/no-op semantics as update-case-status.php's
        // closeOpenLabPeriodForDeliveredCase() / reopenLabPeriodOnDeliveredRegression().
        // Runs after the assignment-change handling above so a same-request
        // reassignment + delivery/regression is always resolved against
        // the case's final assignedTo for this request.
        if ($result['success'] && isset($result['caseData']['status'])) {
            $newStatusForLabPeriod = $result['caseData']['status'];
            if ($newStatusForLabPeriod === $terminalStatus) {
                closeOpenLabPeriodForDeliveredCase($_POST['caseId'], $currentPracticeId);
                supersedeOpenLabAcknowledgment($_POST['caseId'], $currentPracticeId, 'case_delivered', $_SESSION['db_user_id'] ?? null);
            } else {
                reopenLabPeriodOnDeliveredRegression($_POST['caseId'], $currentPracticeId, $previousStatusForRevision, $newStatusForLabPeriod);
            }
        }

        // Process case assignment if successful and assignedTo is provided
        if ($result['success'] && isset($caseData['assignedTo']) && !empty($caseData['assignedTo'])) {
            // Get user ID from email
            $assigneeEmail = $caseData['assignedTo'];
            try {
                // Find the user ID by email
                $stmt = $pdo->prepare("SELECT id FROM users WHERE email = :email LIMIT 1");
                $stmt->execute(['email' => $assigneeEmail]);
                $assigneeUser = $stmt->fetch(PDO::FETCH_ASSOC);
                
                if ($assigneeUser) {
                    $assigneeId = $assigneeUser['id'];
                    $currentUserId = $_SESSION['db_user_id'];
                    
                    // Check if assignment already exists
                    $stmt = $pdo->prepare("SELECT id FROM case_assignments WHERE case_id = :case_id LIMIT 1");
                    $stmt->execute(['case_id' => $_POST['caseId']]);
                    $existingAssignment = $stmt->fetch(PDO::FETCH_ASSOC);
                    
                    if ($existingAssignment) {
                        // Update existing assignment
                        $stmt = $pdo->prepare("UPDATE case_assignments SET user_id = :user_id, assigned_by = :assigned_by, updated_at = NOW() WHERE id = :id");
                        $stmt->execute([
                            'user_id' => $assigneeId,
                            'assigned_by' => $currentUserId,
                            'id' => $existingAssignment['id']
                        ]);
                    } else {
                        // Create new assignment
                        $stmt = $pdo->prepare("INSERT INTO case_assignments (case_id, user_id, assigned_by) VALUES (:case_id, :user_id, :assigned_by)");
                        $stmt->execute([
                            'case_id' => $_POST['caseId'],
                            'user_id' => $assigneeId,
                            'assigned_by' => $currentUserId
                        ]);
                    }
                    
                    // Add assignment info to result
                    $result['assignment'] = [
                        'email' => $assigneeEmail,
                        'userId' => $assigneeId
                    ];
                }
            } catch (PDOException $e) {
                // Log error but don't fail the whole operation

                $result['assignmentError'] = t('api.cases.assignment_update_error', ['message' => $e->getMessage()]);
            }
        } elseif ($result['success'] && isset($caseData['assignedTo']) && empty($caseData['assignedTo'])) {
            // Assignment explicitly cleared to None: remove any stale
            // relational case_assignments row left over from a previous
            // real-user assignment. Mirrors the same cleanup already done
            // by update-case-assignment.php's quick-assign dropdown, so
            // both write paths agree once this saves.
            try {
                $stmt = $pdo->prepare("DELETE FROM case_assignments WHERE case_id = :case_id");
                $stmt->execute(['case_id' => $_POST['caseId']]);
            } catch (PDOException $e) {
                $result['assignmentError'] = t('api.cases.assignment_clear_error', ['message' => $e->getMessage()]);
            }
        }
        
        // Return the result
        if ($result['success']) {
            if (isset($result['caseData']) && is_array($result['caseData'])) {
                // Save ENCRYPTED data to cache with version check (optimistic locking)
                $encryptedForCache = PIIEncryption::encryptCaseData($result['caseData']);
                
                // If version was provided, use optimistic locking
                if ($expectedVersion !== null) {
                    $versionResult = updateCaseWithVersionCheck($encryptedForCache, $expectedVersion);
                    
                    if (!$versionResult['success'] && isset($versionResult['conflict']) && $versionResult['conflict']) {
                        // Version conflict - another user edited the case
                        http_response_code(409); // Conflict
                        echo json_encode([
                            'success' => false,
                            'conflict' => true,
                            'message' => $versionResult['message'],
                            'expectedVersion' => $versionResult['expectedVersion'] ?? $expectedVersion,
                            'currentVersion' => $versionResult['currentVersion'],
                            'currentData' => $versionResult['currentData']
                        ]);
                        exit;
                    } elseif (!$versionResult['success']) {
                        // Other error
                        http_response_code(500);
                        echo json_encode([
                            'success' => false,
                            'message' => $versionResult['error'] ?? t('api.cases.failed_to_save')
                        ]);
                        exit;
                    }
                    
                    // Update the result with new version
                    $result['caseData']['version'] = $versionResult['newVersion'];
                    $result['newVersion'] = $versionResult['newVersion'];
                } else {
                    // No version provided - use regular save (backwards compatibility)
                    saveCaseToCache($encryptedForCache);
                }

                // Log a generic case update activity (may include status changes)
                $updatedCaseId = $result['caseData']['id'] ?? ($_POST['caseId'] ?? null);
                $updatedStatus = $result['caseData']['status'] ?? ($_POST['status'] ?? null);
                $changedFields = $result['changedFields'] ?? [];
                if ($updatedCaseId) {
                    logCaseActivity(
                        $updatedCaseId,
                        'case_updated',
                        null,
                        $updatedStatus,
                        [
                            'changed_fields' => $changedFields,
                            'fields_count' => count($changedFields)
                        ]
                    );

                    // Log attachment summary on update ONLY if files were actually
                    // added via the GCS upload flow this request (the legacy
                    // $_FILES path is disabled - see updateCase()).
                    // (File deletions are logged separately above)
                    $attachments = $result['caseData']['attachments'] ?? [];
                    $gcsFilesSubmitted = $_POST['gcs_files'] ?? '';
                    $gcsFilesDecoded = is_string($gcsFilesSubmitted) ? json_decode($gcsFilesSubmitted, true) : $gcsFilesSubmitted;
                    $filesWereAdded = is_array($gcsFilesDecoded) && count($gcsFilesDecoded) > 0;
                    if ($filesWereAdded && is_array($attachments)) {
                        logCaseActivity(
                            $updatedCaseId,
                            'attachments_updated',
                            null,
                            null,
                            [
                                'count' => count($attachments),
                                'source' => 'update-case.php',
                            ]
                        );
                    }

                    // Log category reassignments applied this request (the
                    // metadata-only move between clinical categories).
                    $reassignedCount = (int)($result['attachmentsReassigned'] ?? 0);
                    if ($reassignedCount > 0) {
                        logCaseActivity(
                            $updatedCaseId,
                            'attachments_updated',
                            null,
                            null,
                            [
                                'reassigned_count' => $reassignedCount,
                                'source' => 'update-case.php',
                            ]
                        );
                    }

                    // Log notes summary on update ONLY if notes actually changed
                    if (in_array('notes', $changedFields)) {
                        $notes = $result['caseData']['notes'] ?? '';
                        logCaseActivity(
                            $updatedCaseId,
                            'notes_updated',
                            null,
                            null,
                            [
                                'length' => strlen($notes),
                                'source' => 'update-case.php',
                            ]
                        );
                    }
                    
                    // Check if Google Drive backup sync is needed - store data for deferred processing
                    $doBackupSync = false;
                    $backupSyncData = null;
                    if (isGoogleDriveBackupEnabled()) {
                        try {
                            $stmt = $pdo->prepare("SELECT backup_folder_id FROM cases_cache WHERE case_id = :case_id");
                            $stmt->execute(['case_id' => $updatedCaseId]);
                            $existingBackupFolderId = $stmt->fetchColumn();
                            
                            if ($existingBackupFolderId) {
                                $doBackupSync = true;
                                $backupSyncData = [
                                    'backupFolderId' => $existingBackupFolderId,
                                    'caseData' => $result['caseData'],
                                    'filesToDelete' => $filesToDelete,
                                    'attachments' => $result['caseData']['attachments'] ?? []
                                ];
                            }
                        } catch (Exception $e) {

                        }
                    }
                }
            }
            
            // Calculate At Risk status for the updated case
            if (isset($result['caseData']) && is_array($result['caseData'])) {
                $atRiskStatus = calculateAtRiskStatus($result['caseData'], null, getLastActiveWorkflowColumnId($currentPracticeId));
                $result['caseData']['atRisk'] = $atRiskStatus;
            }
            
            // Reset review status when a different user makes a meaningful change.
            if ($updatedCaseId && function_exists('resetCaseReviewIfDifferentUser')) {
                $wasReset = resetCaseReviewIfDifferentUser($updatedCaseId, $currentPracticeId, $_SESSION['db_user_id'] ?? null);
                if ($wasReset) {
                    ensureCaseActivityLogTable();
                    logCaseActivity(
                        $updatedCaseId,
                        'review_status_changed',
                        'reviewed',
                        'needs_review',
                        [
                            'review_status' => 'needs_review',
                            'review_status_changed_by_user_id' => $_SESSION['db_user_id'] ?? null,
                            'source' => 'update-case.php',
                            'reason' => 'meaningful_change_by_other_user',
                        ]
                    );
                }
            }

            // Record update for real-time notifications to other users
            if ($updatedCaseId && function_exists('recordCaseUpdate')) {
                recordCaseUpdate($updatedCaseId, 'update');
            }

            // Phase 2 outbound sync: a status transition on a PMS-mapped
            // case may be a configured lifecycle event. Flag + per-connection
            // opt-in gated - no-op until both are on and a field map exists.
            if ($updatedCaseId && in_array('status', $changedFields ?? [], true)) {
                try {
                    IntegrationOutbound::enqueueStatusTransition(
                        $pdo, $currentPracticeId, $updatedCaseId,
                        $beforeCase['status'] ?? null, (string)$updatedStatus,
                        $_SESSION['db_user_id'] ?? null
                    );
                } catch (Throwable $e) {
                    error_log('[update-case] outbound enqueue failed (non-fatal): ' . $e->getMessage());
                }
            }

            // Emit structured in-app notification for the update (Phase 2).
            // This runs before the final response so Cloud Run cannot throttle it.
            if ($updatedCaseId && $currentPracticeId && $beforeCase && is_array($beforeCase)) {
                try {
                    $afterCase = getCaseFromCache($_POST['caseId']);
                    if ($afterCase && is_array($afterCase)) {
                        $deletedCount = is_array($filesToDelete) ? count($filesToDelete) : 0;
                        $addedCount = 0;
                        $beforeAttachments = $beforeCase['attachments'] ?? [];
                        $afterAttachments = $afterCase['attachments'] ?? [];
                        if (is_array($beforeAttachments) && is_array($afterAttachments)) {
                            $addedCount = count($afterAttachments) - count($beforeAttachments) + $deletedCount;
                            if ($addedCount < 0) {
                                $addedCount = 0;
                            }
                        }

                        $notificationData = buildUpdateCaseNotificationCategories($beforeCase, $afterCase, $addedCount, $deletedCount);
                        if (!empty($notificationData['categories'])) {
                            $eventType = getPrimaryNotificationType($notificationData['categories']);
                            emitCaseNotificationEvent($currentPracticeId, $_POST['caseId'], $_SESSION['db_user_id'] ?? 0, $eventType, $notificationData['categories'], $notificationData['metadata']);
                        }
                    }
                } catch (Throwable $e) {
                    error_log('[update-case] notification emit error (non-fatal): ' . $e->getMessage());
                }
            }

            // Send response to client FIRST
            echo json_encode($result);
            
            // Flush output to client so they don't wait for backup sync
            if (function_exists('fastcgi_finish_request')) {
                fastcgi_finish_request();
            } else {
                if (ob_get_level() > 0) {
                    ob_end_flush();
                }
                flush();
            }
            
            // Now perform the backup sync operation after response is sent
            if (isset($doBackupSync) && $doBackupSync && isset($backupSyncData)) {
                try {
                    // Update the JSON and TXT files
                    updateCaseBackupFiles($backupSyncData['backupFolderId'], $backupSyncData['caseData']);
                    
                    // Handle deleted files - remove from backup
                    if (!empty($backupSyncData['filesToDelete'])) {
                        foreach ($backupSyncData['filesToDelete'] as $fileToDelete) {
                            $fileName = $fileToDelete['fileName'] ?? null;
                            if ($fileName) {
                                removeFileFromBackup($backupSyncData['backupFolderId'], $fileName);
                            }
                        }
                    }
                    
                    // Handle newly added files - copy to backup
                    foreach ($backupSyncData['attachments'] as $attachment) {
                        $uploadedAt = $attachment['uploadedAt'] ?? null;
                        if ($uploadedAt) {
                            $uploadTime = strtotime($uploadedAt);
                            if ($uploadTime && (time() - $uploadTime) < 60) {
                                $driveFileId = $attachment['driveFileId'] ?? null;
                                $fileName = $attachment['fileName'] ?? null;
                                if ($driveFileId && $fileName) {
                                    addFileToBackup($backupSyncData['backupFolderId'], $driveFileId, $fileName);
                                }
                            }
                        }
                    }
                } catch (Exception $e) {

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
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'message' => t('api.cases.server_error', ['message' => $e->getMessage()]),
        'error' => $e->getMessage()
    ]);
}
