<?php
/**
 * Canada agreement package — French version (Quebec).
 *
 * Used when AGREEMENT_CA_QC_PARTIAL=ca-package-fr is configured for Quebec
 * practices (or AGREEMENT_CA_PARTIAL points here for an all-French CA
 * package). Includes the Quebec addendum, which implements the written
 * mandate + notification duties of P-39.1 s.18.3, s.17, s.3.5-3.8.
 *
 * The French texts are review drafts — do not configure this partial in
 * production until the translations are finalized by counsel.
 */
$agreementDocLanguage = 'fr';
require __DIR__ . '/ca-package.php';
