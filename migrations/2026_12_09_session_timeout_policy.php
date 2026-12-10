<?php
/**
 * Configurable session inactivity timeout (user preference + practice policy).
 *
 * Additive and idempotent:
 *
 *  users.session_timeout_pref
 *      NULL = inherit the practice default. Otherwise one of the supported
 *      inactivity windows in seconds (1800/3600/7200/14400/28800/43200).
 *      Persisted per user so the preference follows them across devices and
 *      browser sessions.
 *
 *  practices.session_timeout_default
 *      Practice-wide inactivity default. NULL = the deployment's configured
 *      SESSION_TIMEOUT (pre-feature behavior).
 *
 *  practices.session_timeout_customize
 *      0 = members may not override the practice default (initial state so
 *      no existing policy silently weakens); 1 = members may choose within
 *      the practice maximum.
 *
 *  practices.session_timeout_max
 *      Ceiling for member-selected timeouts when customization is enabled.
 *      NULL = customization effectively caps at the practice default.
 *
 * Re-runnable: every ALTER is guarded by a SHOW COLUMNS existence check.
 */
require_once __DIR__ . '/../api/appConfig.php';
global $pdo;

function addColumnIfMissing(PDO $pdo, string $table, string $column, string $ddl): void {
    $stmt = $pdo->query("SHOW COLUMNS FROM `{$table}` LIKE " . $pdo->quote($column));
    if ($stmt && $stmt->fetch()) {
        return;
    }
    $pdo->exec("ALTER TABLE `{$table}` ADD COLUMN `{$column}` {$ddl}");
}

addColumnIfMissing($pdo, 'users', 'session_timeout_pref',
    "INT UNSIGNED NULL DEFAULT NULL COMMENT 'Inactivity timeout seconds; NULL = practice default'");

addColumnIfMissing($pdo, 'practices', 'session_timeout_default',
    "INT UNSIGNED NULL DEFAULT NULL COMMENT 'Practice inactivity default seconds; NULL = deployment SESSION_TIMEOUT'");

addColumnIfMissing($pdo, 'practices', 'session_timeout_customize',
    "TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'Allow members to override the practice timeout within the maximum'");

addColumnIfMissing($pdo, 'practices', 'session_timeout_max',
    "INT UNSIGNED NULL DEFAULT NULL COMMENT 'Ceiling for member-selected timeout seconds; NULL = practice default'");

echo "session timeout policy columns verified\n";
