<?php
/**
 * Hunter.io response cache for the Marketing MCP connector.
 *
 * marketing_hunter_cache stores recent Hunter API responses keyed by
 * endpoint + canonical input so repeated lookups within the TTL are
 * served without re-charging the credit balance. Rows are marketing
 * prospect research data only - never patient data - and the table is
 * entirely isolated from the clinical schema. Cached entries carry the
 * credits the original fetch consumed plus the upstream verification
 * date (where applicable) so staleness is always transparent to the
 * caller; refresh=true bypasses the cache completely.
 *
 * Idempotent and additive - safe to re-run.
 */
if (PHP_SAPI !== 'cli') exit("cli only\n");
require_once __DIR__ . '/../api/appConfig.php';
global $pdo;

$pdo->exec("CREATE TABLE IF NOT EXISTS marketing_hunter_cache (
    cache_key CHAR(64) PRIMARY KEY,
    endpoint VARCHAR(40) NOT NULL,
    input_repr VARCHAR(255) NOT NULL DEFAULT '',
    response_json MEDIUMTEXT NOT NULL,
    credits_used DECIMAL(8,2) NOT NULL DEFAULT 0,
    fetched_at DATETIME NOT NULL,
    INDEX idx_hunter_cache_endpoint (endpoint, fetched_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

echo "hunter cache ready\n";
