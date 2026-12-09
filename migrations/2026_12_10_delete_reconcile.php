<?php
/**
 * Deletion-reconciliation state migration
 *
 * Adds upstream_missing_count / upstream_missing_checked_at to
 * integration_entity_mappings so IntegrationDeleteReconcile can require
 * repeated, independently spaced 404 confirmations before stamping the
 * existing source_deleted_at marker. A record that reappears upstream
 * (transient 404) resets its counter instead of accumulating.
 *
 * Idempotent and safe to run multiple times.
 */

require_once __DIR__ . '/../api/appConfig.php';

global $pdo;

if (!isset($pdo) || !($pdo instanceof PDO)) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Database connection not available']);
    exit;
}

function runDeleteReconcileMigration(PDO $pdo): array
{
    $performed = [];
    $errors = [];
    $warnings = [];

    $columns = [
        'upstream_missing_count'      => "SMALLINT UNSIGNED NOT NULL DEFAULT 0",
        'upstream_missing_checked_at' => "DATETIME DEFAULT NULL",
    ];
    foreach ($columns as $name => $definition) {
        try {
            $stmt = $pdo->prepare("
                SELECT 1 FROM information_schema.COLUMNS
                WHERE TABLE_SCHEMA = DATABASE()
                  AND TABLE_NAME = 'integration_entity_mappings'
                  AND COLUMN_NAME = :c
            ");
            $stmt->execute([':c' => $name]);
            if (!$stmt->fetchColumn()) {
                $pdo->exec("ALTER TABLE integration_entity_mappings ADD COLUMN {$name} {$definition}");
                $performed[] = "Added column: integration_entity_mappings.{$name}";
            }
        } catch (PDOException $e) {
            $errors[] = "{$name} column: " . $e->getMessage();
        }
    }

    return [
        'success' => empty($errors),
        'performed' => $performed,
        'warnings' => $warnings,
        'errors' => $errors,
    ];
}

$isMigrationEntryPoint = PHP_SAPI === 'cli'
    || (isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === realpath(__FILE__));
if ($isMigrationEntryPoint) {
    if (PHP_SAPI !== 'cli') {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        $environment = $appConfig['current_environment'] ?? $appConfig['environment'] ?? 'production';
        $testMode = getEnvVar('DENTATRAK_TEST_MODE', 'false') === 'true'
            || ($appConfig['test_mode'] ?? false) === true
            || $environment === 'development';
        $isAdmin = isset($_SESSION['user_role']) && $_SESSION['user_role'] === 'admin';

        if (!$testMode && !$isAdmin) {
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'Forbidden: admin or test mode required']);
            exit;
        }
    }

    $result = runDeleteReconcileMigration($pdo);
    header('Content-Type: application/json');
    echo json_encode($result);
    exit;
}
