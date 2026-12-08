<?php
/**
 * Integration reliability - remote subscription health, admin alerts,
 * and import reconciliation candidates.
 *
 * Adds three additive tables (idempotent):
 *
 *  1. integration_subscription_health
 *     Last-observed REMOTE Open Dental subscription state, polled read-only
 *     by IntegrationHealth inside the per-minute worker pass. One row per
 *     (connection, subscription_num) - LabCase and LabCaseDeleted are
 *     tracked independently so a healthy sibling can never mask a stopped
 *     primary watch. PHI-free: watch metadata + timestamps only.
 *
 *  2. integration_admin_alerts
 *     Lifecycle record for proactive admin alerts (opened/acknowledged/
 *     resolved) with dedup key, occurrence counting and cooldown so the
 *     same condition can never spam the team. PHI-free by contract.
 *
 *  3. integration_reconciliation_candidates
 *     Potential matches between an incoming unmapped external record and
 *     an existing unmapped DentaTrak case (typically staff-created during
 *     an outage). The import is held - never auto-linked, never
 *     duplicated - until an authorized admin resolves it. Match signals
 *     only; no patient names or free text.
 *
 * Re-runnable: CREATE TABLE IF NOT EXISTS throughout.
 */
require_once __DIR__ . '/../api/appConfig.php';
global $pdo;

// The candidates table joins cases_cache.case_id - the new tables must use
// the SAME collation as cases_cache or the join throws an illegal-mix
// error. cases_cache differs by environment (MySQL 5.7 dev ->
// utf8mb4_general_ci, MySQL 8.x prod -> utf8mb4_0900_ai_ci), so derive it
// rather than hardcode.
$tableCollation = 'utf8mb4_general_ci';
try {
    $collation = $pdo->query("
        SELECT TABLE_COLLATION FROM information_schema.TABLES
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cases_cache'
    ")->fetchColumn();
    if (is_string($collation) && preg_match('/^utf8mb4_[a-z0-9_]+$/', $collation)) {
        $tableCollation = $collation;
    }
} catch (Throwable $e) { /* fall back to utf8mb4_general_ci */ }

$pdo->exec("
    CREATE TABLE IF NOT EXISTS integration_subscription_health (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        connection_id BIGINT UNSIGNED NOT NULL,
        subscription_num INT NOT NULL,
        watch_table VARCHAR(64) NOT NULL,
        remote_active TINYINT(1) NOT NULL DEFAULT 0,
        date_time_stop VARCHAR(32) NULL,
        subsequent_failures INT NOT NULL DEFAULT 0,
        failure_reason VARCHAR(500) NULL,
        last_delivery_at DATETIME NULL,
        last_check_at DATETIME NULL,
        last_check_ok_at DATETIME NULL,
        consecutive_failures INT NOT NULL DEFAULT 0,
        status VARCHAR(24) NOT NULL DEFAULT 'unknown',
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uq_conn_sub (connection_id, subscription_num),
        KEY idx_conn (connection_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE={$tableCollation}
");

$pdo->exec("
    CREATE TABLE IF NOT EXISTS integration_admin_alerts (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        connection_id BIGINT UNSIGNED NOT NULL,
        practice_id INT UNSIGNED NOT NULL,
        alert_type VARCHAR(48) NOT NULL,
        severity VARCHAR(16) NOT NULL DEFAULT 'warning',
        title VARCHAR(200) NOT NULL,
        message VARCHAR(1000) NOT NULL,
        recommended_action VARCHAR(500) NULL,
        status VARCHAR(16) NOT NULL DEFAULT 'open',
        occurrence_count INT NOT NULL DEFAULT 1,
        first_seen_at DATETIME NOT NULL,
        last_seen_at DATETIME NOT NULL,
        resolved_at DATETIME NULL,
        resolved_by_user_id INT UNSIGNED NULL,
        resolution VARCHAR(48) NULL,
        cooldown_until DATETIME NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        KEY idx_conn_status (connection_id, status),
        KEY idx_practice (practice_id),
        KEY idx_type_status (alert_type, status)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE={$tableCollation}
");

$pdo->exec("
    CREATE TABLE IF NOT EXISTS integration_reconciliation_candidates (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        connection_id BIGINT UNSIGNED NOT NULL,
        practice_id INT UNSIGNED NOT NULL,
        external_id VARCHAR(128) NOT NULL,
        candidate_case_id VARCHAR(64) NOT NULL,
        match_signals_json TEXT NULL,
        status VARCHAR(24) NOT NULL DEFAULT 'pending',
        created_event_id BIGINT UNSIGNED NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        resolved_at DATETIME NULL,
        resolved_by_user_id INT UNSIGNED NULL,
        resolution VARCHAR(24) NULL,
        UNIQUE KEY uq_conn_ext_case (connection_id, external_id, candidate_case_id),
        KEY idx_conn_status (connection_id, status),
        KEY idx_case (candidate_case_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE={$tableCollation}
");

echo "integration reliability tables ready\n";
