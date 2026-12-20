<?php
/**
 * Country-aware onboarding helper tests (no database).
 * Run: php tests/country-onboarding-test.php
 */

require_once __DIR__ . '/../api/appConfig.php';

// The agreement-availability checks below exercise the UNCONFIGURED branch.
// Dev environments may configure AGREEMENT_CA_*/AGREEMENT_MX_* in .env for
// country-launch work - clear them before loading the helper so the test is
// deterministic everywhere.
foreach (['AGREEMENT_CA_ID','AGREEMENT_CA_VERSION','AGREEMENT_CA_PARTIAL',
          'AGREEMENT_CA_QC_ID','AGREEMENT_CA_QC_VERSION','AGREEMENT_CA_QC_PARTIAL',
          'AGREEMENT_MX_ID','AGREEMENT_MX_VERSION','AGREEMENT_MX_PARTIAL'] as $akey) {
    putenv($akey);
    unset($_ENV[$akey]);
}

require_once __DIR__ . '/../api/country-onboarding.php';

$failures = 0;
function ok(bool $cond, string $msg) {
    global $failures;
    if (!$cond) { $failures++; echo "FAIL: $msg\n"; }
}

/* --- postal codes ------------------------------------------------- */
ok(postalCodeValid('US', '39111'), 'US 5-digit ZIP');
ok(postalCodeValid('US', '39111-1234'), 'US ZIP+4');
ok(!postalCodeValid('US', 'V3J3A2'), 'US rejects Canadian postal');
ok(postalCodeValid('CA', 'V3J 3A2'), 'CA postal with space');
ok(postalCodeValid('CA', 'v3j3a2'), 'CA postal lowercase/no-space');
ok(!postalCodeValid('CA', '12345'), 'CA rejects 5 digits');
ok(!postalCodeValid('CA', 'D0A 0A0'), 'CA rejects D letter');
ok(postalCodeValid('MX', '06600'), 'MX 5-digit postal');
ok(!postalCodeValid('MX', '0660'), 'MX rejects 4 digits');
ok(postalCodeValid('DE', '10115'), 'generic 5-digit postal');
ok(postalCodeValid('GB', 'SW1A 1AA'), 'generic UK-style postal');
ok(!postalCodeValid('GB', 'ab'), 'generic rejects too short');

/* --- regions ------------------------------------------------------ */
ok(onboardingRegionValid('US', 'TX'), 'US state code');
ok(!onboardingRegionValid('US', 'ON'), 'US rejects CA province');
ok(onboardingRegionValid('CA', 'BC'), 'CA province');
ok(onboardingRegionValid('CA', 'QC'), 'CA Quebec');
ok(!onboardingRegionValid('CA', 'TX'), 'CA rejects US state');
ok(onboardingRegionValid('MX', 'JAL'), 'MX state');
ok(onboardingRegionValid('MX', 'CMX'), 'MX Ciudad de Mexico');
ok(!onboardingRegionValid('MX', 'BC'), 'MX rejects 2-letter non-state');
ok(onboardingRegionValid('DE', 'Bavaria'), 'free-text country accepts text');
ok(!onboardingRegionValid('DE', ''), 'free-text rejects empty');

/* --- timezones ---------------------------------------------------- */
ok(in_array('America/Toronto', onboardingTimezones('CA'), true), 'CA zones incl Toronto');
ok(in_array('America/Vancouver', onboardingTimezones('CA'), true), 'CA zones incl Vancouver');
ok(in_array('America/Mexico_City', onboardingTimezones('MX'), true), 'MX zones incl CDMX');
ok(in_array('America/Tijuana', onboardingTimezones('MX'), true), 'MX zones incl Tijuana');
ok(onboardingTimezoneValid('US', 'America/Chicago'), 'US tz valid');
ok(onboardingTimezoneValid('CA', 'America/Toronto'), 'CA tz valid');
ok(!onboardingTimezoneValid('US', 'Not/AZone'), 'invalid tz rejected');
ok(onboardingTimezoneValid('BR', 'America/Sao_Paulo'), 'generic list covers Brazil');

/* --- locale defaults ---------------------------------------------- */
ok(onboardingDefaultLocale('CA') === 'en-CA', 'CA default en-CA');
ok(onboardingDefaultLocale('MX') === 'es-MX', 'MX default es-MX');
ok(onboardingDefaultLocale('US') === 'en-US', 'US default en-US');
ok(onboardingDefaultLocale('BR') === 'en-US', 'other default en-US');
ok(isSupportedLocale('en-CA'), 'en-CA registered');
ok(isSupportedLocale('es-MX'), 'es-MX registered');
ok(isSupportedLocale('fr-CA'), 'fr-CA still registered');

/* --- agreements --------------------------------------------------- */
$us = agreementForCountry('US');
ok($us !== null && $us['builtin'] === true && $us['version'] === 'v1.0-2026-08-07', 'US resolves built-in BAA v1.0-2026-08-07');
ok(agreementForCountry('CA') === null, 'CA unconfigured by default');
ok(agreementForCountry('MX') === null, 'MX unconfigured by default');
ok(agreementForCountry('DE') === null, 'other country unconfigured');
ok(agreementForCountry(null) === null, 'null country null');
$map = agreementAvailabilityMap();
ok($map['US'] !== null && $map['CA'] === null && $map['MX'] === null, 'availability map correct');

/* --- geo estimate ------------------------------------------------- */
$_SERVER['HTTP_X_CLIENT_GEO_LOCATION'] = 'CA';
// The estimate function caches statically; exercise it in a subprocess-free
// way by testing the header parsing path via a fresh PHP process is not
// possible here - instead validate the country normalize path it uses.
ok(countryNormalize(' ca ') === 'CA', 'normalize trims/cases');

if ($failures === 0) {
    echo "All country-onboarding tests passed.\n";
} else {
    echo "$failures test(s) failed.\n";
    exit(1);
}
