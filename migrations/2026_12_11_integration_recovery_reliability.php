<?php
/**
 * Integration recovery reliability foundation.
 *
 * Additive, re-runnable migration for coordinated synchronization recovery:
 *  - integration_backfill_rows: durable scan ledger. Every row observed by
 *    a historical-import preview is accounted for before any import is
 *    confirmed; contains ids, lifecycle/date metadata and outcomes only.
 *  - integration_recovery_actions: durable PHI-free history of automatic
 *    and authorized recovery actions.
 *  - integration_field_conflicts: durable field-ownership conflicts when a
 *    local manual edit diverges from a provider-owned field.
 *  - integration_external_events failure/auto-recovery metadata used for
 *    bounded automatic recovery of transient upstream failures.
 */
require_once __DIR__ . '/../api/appConfig.php';

global $pdo;

function integrationRecoveryAddColumn(PDO $pdo, string $table, string $column, string $definition, array &$performed, array &$warnings): void {
    try {
        $stmt = $pdo->prepare("
            SELECT 1 FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND COLUMN_NAME = :c
        ");
        $stmt->execute([':t' => $table, ':c' => $column]);
        if ($stmt->fetchColumn()) {
            return;
        }
        $pdo->exec("ALTER TABLE {$table} ADD COLUMN {$column} {$definition}");
        $performed[] = "Added {$table}.{$column}";
    } catch (Throwable $e) {
        $warnings[] = "Column {$table}.{$column}: " . $e->getMessage();
    }
}

function runIntegrationRecoveryReliabilityMigration(PDO $pdo): array {
    $performed = [];
    $warnings = [];
    $errors = [];

    $tableCollation = 'utf8mb4_general_ci';
    try {
        $collation = $pdo->query("
            SELECT TABLE_COLLATION FROM information_schema.TABLES
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cases_cache'
        ")->fetchColumn();
        if (is_string($collation) && preg_match('/^utf8mb4_[a-z0-9_]+$/', $collation)) {
            $tableCollation = $collation;
        }
    } catch (Throwable $e) { /* fallback is safe */ }

    try {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS integration_backfill_rows (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                connection_id BIGINT UNSIGNED NOT NULL,
                sync_run_id BIGINT UNSIGNED NOT NULL,
                row_key VARCHAR(64) NOT NULL,
                external_id VARCHAR(128) NULL,
                scan_offset INT UNSIGNED NOT NULL DEFAULT 0,
                eligibility VARCHAR(32) NOT NULL,
                lifecycle_state VARCHAR(32) NOT NULL DEFAULT 'unknown',
                upstream_created_at VARCHAR(32) NULL,
                upstream_tstamp VARCHAR(32) NULL,
                upstream_due_date VARCHAR(32) NULL,
                was_present TINYINT(1) NOT NULL DEFAULT 0,
                import_status VARCHAR(32) NOT NULL DEFAULT 'not_eligible',
                event_id BIGINT UNSIGNED NULL,
                first_seen_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uq_backfill_run_row (sync_run_id, row_key),
                KEY idx_backfill_conn_run (connection_id, sync_run_id),
                KEY idx_backfill_external (connection_id, external_id),
                KEY idx_backfill_status (sync_run_id, eligibility, import_status)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE={$tableCollation}
        ");
        $performed[] = 'Ensured integration_backfill_rows';
    } catch (Throwable $e) {
        $errors[] = 'integration_backfill_rows: ' . $e->getMessage();
    }

    try {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS integration_recovery_actions (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                connection_id BIGINT UNSIGNED NOT NULL,
                practice_id INT UNSIGNED NOT NULL,
                action_type VARCHAR(48) NOT NULL,
                target_type VARCHAR(32) NOT NULL,
                target_id VARCHAR(128) NOT NULL,
                status VARCHAR(24) NOT NULL,
                actor_type VARCHAR(16) NOT NULL DEFAULT 'system',
                actor_user_id INT UNSIGNED NULL,
                detail_json TEXT NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                KEY idx_recovery_conn_time (connection_id, created_at),
                KEY idx_recovery_practice (practice_id, created_at),
                KEY idx_recovery_target (target_type, target_id),
                KEY idx_recovery_type (action_type, status)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE={$tableCollation}
        ");
        $performed[] = 'Ensured integration_recovery_actions';
    } catch (Throwable $e) {
        $errors[] = 'integration_recovery_actions: ' . $e->getMessage();
    }

    try {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS integration_field_conflicts (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                connection_id BIGINT UNSIGNED NOT NULL,
                practice_id INT UNSIGNED NOT NULL,
                case_id VARCHAR(64) NOT NULL,
                external_id VARCHAR(128) NOT NULL,
                field_name VARCHAR(48) NOT NULL,
                status VARCHAR(24) NOT NULL DEFAULT 'open',
                first_seen_event_id BIGINT UNSIGNED NULL,
                last_seen_event_id BIGINT UNSIGNED NULL,
                local_last_manual_edit_at DATETIME NULL,
                upstream_tstamp VARCHAR(32) NULL,
                occurrence_count INT UNSIGNED NOT NULL DEFAULT 1,
                first_seen_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                last_seen_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                resolved_at DATETIME NULL,
                resolved_by_user_id INT UNSIGNED NULL,
                resolution VARCHAR(32) NULL,
                UNIQUE KEY uq_field_conflict (connection_id, case_id, field_name),
                KEY idx_field_conflict_conn (connection_id, status),
                KEY idx_field_conflict_practice (practice_id, status)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE={$tableCollation}
        ");
        $performed[] = 'Ensured integration_field_conflicts';
    } catch (Throwable $e) {
        $errors[] = 'integration_field_conflicts: ' . $e->getMessage();
    }

    integrationRecoveryAddColumn($pdo, 'integration_external_events', 'failure_category', "VARCHAR(32) NULL", $performed, $warnings);
    integrationRecoveryAddColumn($pdo, 'integration_external_events', 'auto_recovery_count', "INT UNSIGNED NOT NULL DEFAULT 0", $performed, $warnings);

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
    header('Content-Type: application/json');
    echo json_encode(runIntegrationRecoveryReliabilityMigration($pdo));
    exit;
}
