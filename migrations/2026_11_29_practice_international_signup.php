<?php
/**
 * Migration: international signup / country-aware practice onboarding
 *
 * Additive, idempotent:
 *
 *   practices.state_province  VARCHAR(100) NULL  - state / province / estado
 *   practices.postal_code     VARCHAR(20)  NULL  - ZIP / postal code
 *   practices.timezone        VARCHAR(64)  NULL  - IANA timezone identifier
 *   practices.agreement_type  VARCHAR(40)  NULL  - agreement id ('us_baa',
 *                            a configured per-country id, or 'early_access')
 *   practices.is_demo         TINYINT(1) NOT NULL DEFAULT 0 - sample-data
 *                            demo practice created for countries whose
 *                            agreement is not yet configured
 *   early_access_requests     new table - intake for countries without a
 *                            configured agreement (never enrolled under
 *                            the US BAA)
 *
 * No existing data is modified. Safe to re-run.
 */

if (PHP_SAPI !== 'cli') {
    exit('CLI only');
}

require_once __DIR__ . '/../api/appConfig.php';

global $pdo;

function columnExists(PDO $pdo, string $table, string $column): bool {
    $stmt = $pdo->prepare("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?");
    $stmt->execute([$table, $column]);
    return $stmt->fetch() !== false;
}

echo "International signup migration\n";
echo "==============================\n\n";

$columns = [
    'state_province'  => "VARCHAR(100) NULL COMMENT 'State / province / estado' AFTER `practice_address`",
    'postal_code'     => "VARCHAR(20) NULL COMMENT 'Postal / ZIP code' AFTER `state_province`",
    'timezone'        => "VARCHAR(64) NULL COMMENT 'IANA timezone identifier' AFTER `postal_code`",
    'agreement_type'  => "VARCHAR(40) NULL COMMENT 'Governing agreement id (us_baa, configured per-country id, early_access)' AFTER `baa_signer_title`",
    'is_demo'         => "TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'Sample-data demo practice (agreement pending)' AFTER `agreement_type`",
];

foreach ($columns as $name => $definition) {
    if (columnExists($pdo, 'practices', $name)) {
        echo "practices.{$name}: already present, skipped\n";
        continue;
    }
    $pdo->exec("ALTER TABLE `practices` ADD COLUMN `{$name}` {$definition}");
    echo "practices.{$name}: added\n";
}

$pdo->exec("
    CREATE TABLE IF NOT EXISTS `early_access_requests` (
        `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
        `user_id` INT NULL COMMENT 'Requesting user when signed in',
        `email` VARCHAR(255) NOT NULL,
        `name` VARCHAR(255) NULL,
        `practice_name` VARCHAR(255) NULL,
        `country_code` CHAR(2) NOT NULL,
        `state_province` VARCHAR(100) NULL,
        `postal_code` VARCHAR(20) NULL,
        `locale` VARCHAR(10) NULL,
        `timezone` VARCHAR(64) NULL,
        `message` TEXT NULL,
        `demo_practice_id` INT NULL COMMENT 'Practice id when a sample-data demo was created',
        `status` VARCHAR(20) NOT NULL DEFAULT 'new',
        `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`id`),
        KEY `idx_country` (`country_code`),
        KEY `idx_email` (`email`),
        KEY `idx_created` (`created_at`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
");
echo "early_access_requests: ensured\n";

echo "\nDone.\n";
