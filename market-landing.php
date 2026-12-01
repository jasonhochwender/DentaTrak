<?php
/**
 * Country-campaign landing pages: /ca/ and /mx/ (rewritten in .htaccess).
 *
 * Renders the SAME landing page as index.php — this file only establishes
 * the market context (country code + default locale) so index.php can
 * localize canonical/hreflang, signup links, and regional disclosures.
 *
 * Shares the same signup backend as the US site: the market only
 * preselects the practice country for the onboarding/agreement step,
 * where the person must still confirm it.
 */

$market = strtolower(trim((string)($_GET['market'] ?? '')));
$marketMeta = [
    'ca' => ['country' => 'CA', 'locale' => 'en-CA'],
    'mx' => ['country' => 'MX', 'locale' => 'es-MX'],
];
if (!isset($marketMeta[$market])) {
    http_response_code(404);
    require __DIR__ . '/404.php';
    exit;
}

define('MARKET_LANDING', $market);
define('MARKET_COUNTRY', $marketMeta[$market]['country']);
define('MARKET_LOCALE', $marketMeta[$market]['locale']);

require_once __DIR__ . '/api/bootstrap.php';
require_once __DIR__ . '/api/appConfig.php';
require_once __DIR__ . '/api/session.php';

// Remember the campaign country for the onboarding form. Only a default;
// the person confirms or changes it before the practice is created.
$_SESSION['signup_country'] = MARKET_COUNTRY;

// Default the page locale for the market when the session is still on the
// global fallback (appConfig stamps resolved_locale at load). An explicitly
// chosen non-default locale is preserved; the language selector remains.
if (getResolvedLocale() === ($appConfig['i18n']['fallback_locale'] ?? 'en-US')) {
    setResolvedLocale(MARKET_LOCALE);
}

require __DIR__ . '/index.php';
