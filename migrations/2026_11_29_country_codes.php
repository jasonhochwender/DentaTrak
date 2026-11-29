<?php
/**
 * Add country_code (ISO 3166-1 alpha-2) to marketing_orgs and practices.
 *
 * - marketing_orgs: backfill 'US' for every org still unset (Jason confirmed
 *   the current prospect list is entirely United States).
 * - practices: backfill 'US' only where practice_address positively confirms
 *   a US location (USPS state code or full state name next to a 5-digit ZIP,
 *   or an explicit 'United States'/'USA' mention). Ambiguous, empty, and
 *   non-US (e.g. Canadian) addresses are left NULL for manual review in
 *   Dev Tools.
 *
 * Idempotent: the columns are added only when missing and UPDATEs never
 * overwrite a non-empty country_code.
 */

if (PHP_SAPI !== 'cli') exit("cli only\n");
require_once __DIR__ . '/../api/appConfig.php';
require_once __DIR__ . '/../api/countries.php';

global $pdo;

function cc_column_exists(PDO $pdo, string $table): bool {
    $stmt = $pdo->prepare(
        'SELECT COUNT(*) FROM information_schema.COLUMNS
          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?'
    );
    $stmt->execute([$table, 'country_code']);
    return (int)$stmt->fetchColumn() > 0;
}

try {
    echo "=== Country codes migration ===\n\n";

    // 1) marketing_orgs ---------------------------------------------------
    if (!cc_column_exists($pdo, 'marketing_orgs')) {
        $pdo->exec("ALTER TABLE marketing_orgs ADD COLUMN country_code CHAR(2) NULL AFTER location");
        echo "marketing_orgs: added country_code\n";
    } else {
        echo "marketing_orgs: country_code already exists\n";
    }
    $stmt = $pdo->exec(
        "UPDATE marketing_orgs SET country_code = 'US'
          WHERE country_code IS NULL OR country_code = ''"
    );
    echo "marketing_orgs: backfilled US on {$stmt} rows\n";

    // 2) practices --------------------------------------------------------
    if (!cc_column_exists($pdo, 'practices')) {
        $pdo->exec("ALTER TABLE practices ADD COLUMN country_code CHAR(2) NULL AFTER practice_address");
        echo "practices: added country_code\n";
    } else {
        echo "practices: country_code already exists\n";
    }

    $rows = $pdo->query(
        "SELECT id, practice_address, country_code FROM practices
          WHERE country_code IS NULL OR country_code = ''"
    )->fetchAll(PDO::FETCH_ASSOC);

    $set = $pdo->prepare("UPDATE practices SET country_code = 'US' WHERE id = ? AND (country_code IS NULL OR country_code = '')");
    $confirmed = 0;
    $unset = [];
    foreach ($rows as $r) {
        if (countryFromUsAddress($r['practice_address']) === 'US') {
            $set->execute([(int)$r['id']]);
            $confirmed++;
        } else {
            $unset[] = (int)$r['id'];
        }
    }
    echo "practices: backfilled US on {$confirmed} rows\n";
    echo "practices: left unset " . count($unset) . (count($unset) ? ' (ids: ' . implode(', ', $unset) . ')' : '') . "\n";

    echo "\nDone.\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'ERROR: ' . $e->getMessage() . "\n");
    exit(1);
}
