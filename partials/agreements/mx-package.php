<?php
/**
 * Mexico agreement package partial.
 *
 * Rendered inside the agreement panel of baa-acceptance.php when an MX
 * agreement is configured (AGREEMENT_MX_PARTIAL=mx-package). The Mexican
 * package is always Spanish — the aviso de privacidad must be Spanish by
 * law; other UI languages fall back to Spanish documents.
 */
require_once dirname(__DIR__, 2) . '/api/legal-docs.php';

$paths = [
    'mx/contrato-servicio.es.md',
    'mx/convenio-encargado.es.md',
    'mx/aviso-privacidad.es.md',
];

$package = legalDocPackage($paths);
$GLOBALS['agreement_doc_manifest'] = $package['documents'];
echo $package['html'];
