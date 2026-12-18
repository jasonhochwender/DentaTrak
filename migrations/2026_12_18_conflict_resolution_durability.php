<?php
/**
 * Field-conflict resolution durability.
 *
 * Additive, re-runnable migration. Adds divergence fingerprinting to
 * integration_field_conflicts so resolutions are durable: a resolved row is
 * never reopened while the underlying discrepancy is unchanged, and a
 * genuinely new divergence on the same case+field correctly reopens it.
 * Fingerprints are one-way SHA-256 hashes of the normalized compared values
 * (never raw content), consistent with the table's value-free design.
 */
require_once __DIR__ . '/../api/appConfig.php';

global $pdo;

function conflictDurabilityAddColumn(PDO $pdo, string $table, string $column, string $definition, array &$performed, array &$warnings): void {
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

function runConflictDurabilityMigration(PDO $pdo): array {
    $performed = [];
    $warnings = [];
    $errors = [];

    try {
        conflictDurabilityAddColumn($pdo, 'integration_field_conflicts', 'divergence_fingerprint',
            "VARCHAR(64) NULL AFTER upstream_tstamp", $performed, $warnings);
        conflictDurabilityAddColumn($pdo, 'integration_field_conflicts', 'resolved_fingerprint',
            "VARCHAR(64) NULL AFTER resolution", $performed, $warnings);
        conflictDurabilityAddColumn($pdo, 'integration_field_conflicts', 'resolution_detail',
            "VARCHAR(255) NULL AFTER resolved_fingerprint", $performed, $warnings);
        $performed[] = 'Ensured integration_field_conflicts durability columns';
    } catch (Throwable $e) {
        $errors[] = 'integration_field_conflicts: ' . $e->getMessage();
    }

    return [
        'performed' => $performed,
        'warnings'  => $warnings,
        'errors'    => $errors,
    ];
}

if (PHP_SAPI === 'cli' && isset($pdo) && $pdo instanceof PDO) {
    $result = runConflictDurabilityMigration($pdo);
    foreach ($result['performed'] as $line) echo "OK: {$line}\n";
    foreach ($result['warnings'] as $line) echo "WARN: {$line}\n";
    foreach ($result['errors'] as $line) echo "ERROR: {$line}\n";
    exit(empty($result['errors']) ? 0 : 1);
}
