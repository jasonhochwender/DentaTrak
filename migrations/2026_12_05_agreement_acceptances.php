<?php
/**
 * Migration: agreement acceptance evidence.
 *
 * Adds agreement_acceptances — one row per accepted document in a country
 * agreement package (Canada SaaS Agreement / DPA / Privacy Notice / Quebec
 * Addendum, Mexico Contrato / Convenio de Encargado / Aviso de Privacidad,
 * and the built-in US BAA for a complete evidence trail). Each row stores
 * the exact document id/version/language, the signer, consent flags, the
 * request fingerprint (IP + user agent), and a snapshot of the rendered
 * text that was presented for acceptance.
 *
 * Idempotent: safe to re-run.
 */

require_once __DIR__ . '/../api/appConfig.php';

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

$stmt = $pdo->query("
    CREATE TABLE IF NOT EXISTS agreement_acceptances (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        practice_id INT UNSIGNED NOT NULL,
        user_id INT UNSIGNED NOT NULL,
        country_code CHAR(2) NOT NULL,
        region VARCHAR(100) NULL,
        agreement_id VARCHAR(64) NOT NULL,
        document_id VARCHAR(64) NOT NULL,
        document_version VARCHAR(64) NULL,
        document_language VARCHAR(10) NULL,
        document_snapshot MEDIUMTEXT NULL,
        signer_name VARCHAR(255) NULL,
        signer_title VARCHAR(255) NULL,
        consent_flags JSON NULL,
        ip_address VARCHAR(45) NULL,
        user_agent VARCHAR(512) NULL,
        accepted_at DATETIME NOT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_agreement_acceptances_practice (practice_id),
        KEY idx_agreement_acceptances_user (user_id),
        KEY idx_agreement_acceptances_agreement (agreement_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
");

echo "agreement_acceptances: ensured\nDone.\n";
