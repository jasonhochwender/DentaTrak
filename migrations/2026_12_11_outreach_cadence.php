<?php
/**
 * Outreach follow-up cadence: administrator reactivation marker.
 *
 * marketing_contacts.outreach_reactivated_at/_by record when an authorized
 * administrator restarted the follow-up cadence on an exhausted prospect
 * (3+ successful emails without a response). Sends after the timestamp form
 * a new cadence cycle; no outreach history is modified.
 *
 * Additive and idempotent: safe to run multiple times.
 */
if (PHP_SAPI !== 'cli') exit("cli only\n");
require_once __DIR__ . '/../api/appConfig.php';
global $pdo;

$add = function (string $table, string $col, string $ddl) use ($pdo): void {
    $c = $pdo->query("SHOW COLUMNS FROM $table LIKE " . $pdo->quote($col));
    if ($c && $c->rowCount() > 0) { echo "$table.$col already present\n"; return; }
    $pdo->exec("ALTER TABLE $table ADD COLUMN $col $ddl");
    echo "$table.$col added\n";
};
$add('marketing_contacts', 'outreach_reactivated_at', "DATETIME NULL");
$add('marketing_contacts', 'outreach_reactivated_by', "VARCHAR(190) NULL");
echo "done\n";
