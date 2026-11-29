<?php
/**
 * Returns the governing agreement document for a confirmed country/region,
 * rendered in the preferred document language. Used by baa-acceptance.php
 * when the person changes country, province/state, or preferred language so
 * the correct package is fetched instead of the server-preselected one.
 *
 * GET params: country (ISO-2), region (optional), lang (optional).
 * Response: { ok, agreement: {id,version,builtin}|null, html, documents }.
 * agreement=null means early access for that country/region — never a
 * fallback to the US BAA.
 */

require_once __DIR__ . '/session.php';
require_once __DIR__ . '/appConfig.php';
require_once __DIR__ . '/countries.php';
require_once __DIR__ . '/country-onboarding.php';
require_once __DIR__ . '/legal-docs.php';

header('Content-Type: application/json');

if (empty($_SESSION['db_user_id'])) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'message' => 'Not authenticated']);
    exit;
}

// Admin evidence retrieval: ?acceptance_id=N returns the exact document
// snapshot recorded at acceptance time. Super users only - this is the
// retrieval surface for the agreement_acceptances evidence table.
$acceptanceId = (int)($_GET['acceptance_id'] ?? 0);
if ($acceptanceId > 0) {
    require_once __DIR__ . '/dev-tools-access.php';
    if (!isSuperUser($appConfig, $_SESSION['user_email'] ?? '')) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'message' => 'Forbidden']);
        exit;
    }
    $stmt = $pdo->prepare("SELECT * FROM agreement_acceptances WHERE id = :id");
    $stmt->execute(['id' => $acceptanceId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        http_response_code(404);
        echo json_encode(['ok' => false, 'message' => 'Acceptance record not found']);
        exit;
    }
    unset($row['ip_address'], $row['user_agent']);
    $row['consent_flags'] = $row['consent_flags'] !== null ? json_decode($row['consent_flags'], true) : null;
    echo json_encode(['ok' => true, 'acceptance' => $row]);
    exit;
}

$country = countryNormalize($_GET['country'] ?? '');
$region = trim((string)($_GET['region'] ?? ''));
$lang = trim((string)($_GET['lang'] ?? ''));

if ($country === null) {
    echo json_encode(['ok' => true, 'agreement' => null, 'html' => '', 'documents' => []]);
    exit;
}

$agreement = agreementForCountry($country, $region);
if ($agreement === null) {
    echo json_encode(['ok' => true, 'agreement' => null, 'html' => '', 'documents' => []]);
    exit;
}
if (!empty($agreement['builtin'])) {
    echo json_encode([
        'ok' => true,
        'agreement' => ['id' => $agreement['id'], 'version' => $agreement['version'], 'builtin' => true],
        'html' => '', 'documents' => [],
    ]);
    exit;
}

// Document language: French only for the Quebec package (which is gated on
// AGREEMENT_CA_QC_* anyway); other CA regions use the English package, and
// MX always renders Spanish. Preferred UI language does not swap to draft
// translations that have not completed review.
$agreementDocLanguage = (strtoupper($region) === 'QC') ? 'fr' : 'en';

$GLOBALS['agreement_doc_manifest'] = [];
ob_start();
include $agreement['partial_path'];
$html = ob_get_clean();

echo json_encode([
    'ok' => true,
    'agreement' => [
        'id' => $agreement['id'],
        'version' => $agreement['version'],
        'builtin' => false,
    ],
    'html' => $html,
    'documents' => $GLOBALS['agreement_doc_manifest'] ?? [],
]);
