<?php
/**
 * Canada agreement package partial.
 *
 * Rendered inside the agreement panel of baa-acceptance.php when a CA
 * agreement is configured (AGREEMENT_CA_PARTIAL=ca-package). Chooses the
 * document language from $agreementDocLanguage ('en' or 'fr') — the French
 * package is used for Quebec (and any CA practice selecting fr-CA) once the
 * French texts complete review; until then the deployment keeps Quebec on
 * the early-access path by not configuring AGREEMENT_CA_QC_*.
 *
 * Expects (optional): $agreementDocLanguage string 'en'|'fr'
 */
require_once dirname(__DIR__, 2) . '/api/legal-docs.php';

$lang = ($agreementDocLanguage ?? 'en') === 'fr' ? 'fr' : 'en';
$paths = $lang === 'fr'
    ? [
        'ca/saas-customer-agreement.fr.md',
        'ca/data-processing-addendum.fr.md',
        'ca/quebec-addendum.fr.md',
        'ca/privacy-notice.fr.md',
    ]
    : [
        'ca/saas-customer-agreement.en.md',
        'ca/data-processing-addendum.en.md',
        'ca/privacy-notice.en.md',
    ];

$package = legalDocPackage($paths);
$GLOBALS['agreement_doc_manifest'] = $package['documents'];
echo $package['html'];
