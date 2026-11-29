<?php
/**
 * Country-aware signup / practice-onboarding helpers.
 *
 * Powers the /ca/ and /mx/ landing pages and the country-aware agreement
 * step in baa-acceptance.php:
 *
 *   - Country estimate: explicit ?country= campaign URL parameter wins;
 *     otherwise the Google load balancer's geo header (when configured via
 *     GEO_COUNTRY_HEADER, default X-Client-Geo-Location, carrying the
 *     {client_region} value) is used ONLY as a default the person must
 *     confirm or change. A browser-supplied Accept-Language is never
 *     consulted - the header is trusted only because the LB overwrites
 *     it, and even then it is only a preselection.
 *
 *   - Per-country field metadata: region (state/province) labels and option
 *     lists, postal-code labels and validation patterns, preferred-locale
 *     defaults, and IANA timezone lists.
 *
 *   - Agreement resolution: the US HIPAA BAA is built in. Every other
 *     country resolves its governing agreement from env configuration
 *     (AGREEMENT_{CC}_ID / _VERSION / _PARTIAL). When unconfigured the
 *     country is "early access" only - never enrolled under the US BAA.
 */

require_once __DIR__ . '/countries.php';

/* ------------------------------------------------------------------ */
/* Country estimate                                                    */
/* ------------------------------------------------------------------ */

/**
 * Explicit country confirmation from the request URL (?country=CA).
 * Returns an ISO alpha-2 code or null. This is the ONLY input treated as
 * a deliberate selection - the caller still requires the person to
 * confirm it in the form.
 */
function signupCountryFromRequest(): ?string {
    $raw = $_GET['country'] ?? '';
    if (!is_string($raw) || $raw === '') {
        return null;
    }
    return countryNormalize($raw);
}

/**
 * Country estimate supplied by the Google load balancer, if available.
 *
 * The LB is configured with a custom request header carrying the
 * {client_region} variable (a CLDR region code that matches ISO 3166-1
 * alpha-2 for CA/MX/US). The header name is env-configurable via
 * GEO_COUNTRY_HEADER so it stays aligned with the LB backend-service
 * setting. Returns null when absent or unrecognized - this is strictly
 * a form preselection, never an authorization or eligibility signal.
 */
function signupCountryEstimate(): ?string {
    static $cached = false;
    static $value = null;
    if ($cached) {
        return $value;
    }
    $cached = true;

    $header = getEnvVar('GEO_COUNTRY_HEADER', 'X-Client-Geo-Location');
    // Normalize to the $_SERVER HTTP_* key ("X-Client-Geo-Location" ->
    // "HTTP_X_CLIENT_GEO_LOCATION").
    $serverKey = 'HTTP_' . strtoupper(str_replace('-', '_', $header));
    $raw = $_SERVER[$serverKey] ?? '';
    if (!is_string($raw) || trim($raw) === '') {
        return null;
    }

    // {client_region} is a plain region code, but accept defensive
    // "US,CA" / "US-CA" style composites by taking the first token.
    $raw = trim(explode(',', $raw)[0]);
    if (strpos($raw, '-') !== false) {
        $raw = trim(explode('-', $raw)[0]);
    }
    $value = countryNormalize($raw);
    return $value;
}

/**
 * Resolve the country preselection for the onboarding form.
 * Order: explicit URL parameter > LB geo estimate > null (no default;
 * the form's own defaulting decides).
 */
function signupCountryPreselect(): ?string {
    return signupCountryFromRequest() ?? signupCountryEstimate();
}

/* ------------------------------------------------------------------ */
/* Per-country field metadata                                          */
/* ------------------------------------------------------------------ */

/**
 * Region (state/province) metadata for a country.
 *
 * Returns ['label' => t() key suffix, 'options' => [code => name], 'required' => bool].
 * Countries without a bundled option list get an empty options array and
 * the form renders a free-text input.
 */
function onboardingRegions(?string $country): array {
    static $us = null, $ca = null, $mx = null;
    if ($us === null) {
        $us = [
            'AL'=>'Alabama','AK'=>'Alaska','AZ'=>'Arizona','AR'=>'Arkansas',
            'CA'=>'California','CO'=>'Colorado','CT'=>'Connecticut','DE'=>'Delaware',
            'DC'=>'District of Columbia','FL'=>'Florida','GA'=>'Georgia','HI'=>'Hawaii',
            'ID'=>'Idaho','IL'=>'Illinois','IN'=>'Indiana','IA'=>'Iowa','KS'=>'Kansas',
            'KY'=>'Kentucky','LA'=>'Louisiana','ME'=>'Maine','MD'=>'Maryland',
            'MA'=>'Massachusetts','MI'=>'Michigan','MN'=>'Minnesota','MS'=>'Mississippi',
            'MO'=>'Missouri','MT'=>'Montana','NE'=>'Nebraska','NV'=>'Nevada',
            'NH'=>'New Hampshire','NJ'=>'New Jersey','NM'=>'New Mexico','NY'=>'New York',
            'NC'=>'North Carolina','ND'=>'North Dakota','OH'=>'Ohio','OK'=>'Oklahoma',
            'OR'=>'Oregon','PA'=>'Pennsylvania','RI'=>'Rhode Island','SC'=>'South Carolina',
            'SD'=>'South Dakota','TN'=>'Tennessee','TX'=>'Texas','UT'=>'Utah',
            'VT'=>'Vermont','VA'=>'Virginia','WA'=>'Washington','WV'=>'West Virginia',
            'WI'=>'Wisconsin','WY'=>'Wyoming',
        ];
        $ca = [
            'AB'=>'Alberta','BC'=>'British Columbia','MB'=>'Manitoba',
            'NB'=>'New Brunswick','NL'=>'Newfoundland and Labrador',
            'NS'=>'Nova Scotia','NT'=>'Northwest Territories','NU'=>'Nunavut',
            'ON'=>'Ontario','PE'=>'Prince Edward Island','QC'=>'Quebec',
            'SK'=>'Saskatchewan','YT'=>'Yukon',
        ];
        $mx = [
            'AGU'=>'Aguascalientes','BCN'=>'Baja California','BCS'=>'Baja California Sur',
            'CAM'=>'Campeche','CHP'=>'Chiapas','CHH'=>'Chihuahua','CMX'=>'Ciudad de Mexico',
            'COA'=>'Coahuila','COL'=>'Colima','DUR'=>'Durango','GUA'=>'Guanajuato',
            'GRO'=>'Guerrero','HID'=>'Hidalgo','JAL'=>'Jalisco','MEX'=>'Mexico',
            'MIC'=>'Michoacan','MOR'=>'Morelos','NAY'=>'Nayarit','NLE'=>'Nuevo Leon',
            'OAX'=>'Oaxaca','PUE'=>'Puebla','QUE'=>'Queretaro','ROO'=>'Quintana Roo',
            'SLP'=>'San Luis Potosi','SIN'=>'Sinaloa','SON'=>'Sonora','TAB'=>'Tabasco',
            'TAM'=>'Tamaulipas','TLA'=>'Tlaxcala','VER'=>'Veracruz','YUC'=>'Yucatan',
            'ZAC'=>'Zacatecas',
        ];
    }
    switch ($country) {
        case 'US': return ['options' => $us];
        case 'CA': return ['options' => $ca];
        case 'MX': return ['options' => $mx];
        default:   return ['options' => []];
    }
}

/**
 * Validate a region value against the country's option list. Free-text
 * countries (empty options) accept any non-empty value up to 100 chars.
 */
function onboardingRegionValid(?string $country, string $region): bool {
    $region = trim($region);
    if ($region === '' || strlen($region) > 100) {
        return false;
    }
    $options = onboardingRegions($country)['options'];
    if (empty($options)) {
        return true;
    }
    return isset($options[$region]);
}

/**
 * Postal-code validation per country.
 *   US -> ZIP (5 digits, optional +4), CA -> A1A 1A1 (letters never D/F/I/O/Q/U),
 *   MX -> 5 digits, other -> any 3..20 visible characters (validated for
 *   length only; formats vary too widely to constrain).
 */
function postalCodeValid(?string $country, string $postal): bool {
    $postal = strtoupper(trim($postal));
    switch ($country) {
        case 'US': return (bool)preg_match('/^\d{5}(-\d{4})?$/', $postal);
        case 'CA': return (bool)preg_match('/^[ABCEGHJ-NPRSTVXY]\d[ABCEGHJ-NPRSTV-Z][ ]?\d[ABCEGHJ-NPRSTV-Z]\d$/', $postal);
        case 'MX': return (bool)preg_match('/^\d{5}$/', $postal);
        default:   return strlen($postal) >= 3 && strlen($postal) <= 20
                        && (bool)preg_match('/^[\p{L}\p{N}][\p{L}\p{N} \-]*$/u', $postal);
    }
}

/**
 * IANA timezone options for a country, most-common first.
 * Countries not in the map get a broad curated list (Americas + common
 * world zones) rather than the full 400+ identifier list.
 */
function onboardingTimezones(?string $country): array {
    switch ($country) {
        case 'US': return [
            'America/New_York','America/Chicago','America/Denver','America/Phoenix',
            'America/Los_Angeles','America/Anchorage','Pacific/Honolulu',
        ];
        case 'CA': return [
            'America/St_Johns','America/Halifax','America/Toronto','America/Winnipeg',
            'America/Regina','America/Edmonton','America/Vancouver',
        ];
        case 'MX': return [
            'America/Mexico_City','America/Cancun','America/Merida','America/Monterrey',
            'America/Mazatlan','America/Chihuahua','America/Hermosillo','America/Tijuana',
        ];
        default: return [
            'America/New_York','America/Chicago','America/Denver','America/Los_Angeles',
            'America/Toronto','America/Vancouver','America/Mexico_City','America/Bogota',
            'America/Lima','America/Santiago','America/Sao_Paulo','America/Argentina/Buenos_Aires',
            'Europe/London','Europe/Madrid','Europe/Paris','Asia/Tokyo','Australia/Sydney',
        ];
    }
}

function onboardingTimezoneValid(?string $country, string $tz): bool {
    return in_array($tz, onboardingTimezones($country), true)
        || in_array($tz, DateTimeZone::listIdentifiers(), true);
}

/**
 * Preferred-locale defaults per country. The full enabled locale list is
 * always offered; this only picks the preselected default.
 */
function onboardingDefaultLocale(?string $country): string {
    switch ($country) {
        case 'CA': return 'en-CA';
        case 'MX': return 'es-MX';
        default:   return 'en-US';
    }
}

/* ------------------------------------------------------------------ */
/* Agreement resolution                                                */
/* ------------------------------------------------------------------ */

/**
 * The one-and-only built-in agreement: the US HIPAA BAA shown inline on
 * baa-acceptance.php. US signup must remain byte-for-byte identical.
 */
function usBaaAgreement(): array {
    return ['id' => 'us_baa', 'version' => 'v1.0-2026-08-07', 'builtin' => true];
}

/**
 * Resolve the governing agreement for a country.
 *
 * US always returns the built-in BAA. Other countries resolve from env:
 *   AGREEMENT_{CC}_ID       e.g. "ca_pipeda_dpa"
 *   AGREEMENT_{CC}_VERSION  e.g. "v1.0-2026-11-29"
 *   AGREEMENT_{CC}_PARTIAL  file inside partials/agreements/ (basename
 *                           only; a .php extension is appended)
 *
 * Returns null when the country has no approved configured agreement -
 * the caller must then offer the early-access/demo path and MUST NOT
 * enroll the practice under the US BAA.
 */
function agreementForCountry(?string $country, ?string $region = null): ?array {
    if ($country === 'US') {
        return usBaaAgreement();
    }
    if (!$country || strlen($country) !== 2) {
        return null;
    }
    // Quebec is gated on its OWN configured agreement package (the French
    // documents + Quebec addendum, AGREEMENT_CA_QC_*). Until that is
    // configured, a CA practice selecting Quebec resolves to no agreement -
    // the early-access path - never the English package, because the
    // Charter of the French language requires the contract of adhesion to
    // be remitted in French first.
    $prefix = "AGREEMENT_{$country}";
    if ($country === 'CA' && strtoupper((string)$region) === 'QC') {
        $prefix = 'AGREEMENT_CA_QC';
    }
    $id = trim((string)getEnvVar("{$prefix}_ID", ''));
    $version = trim((string)getEnvVar("{$prefix}_VERSION", ''));
    $partial = trim((string)getEnvVar("{$prefix}_PARTIAL", ''));
    if ($id === '' || $version === '' || $partial === '') {
        return null;
    }
    // Basename only - the partial must live in partials/agreements/.
    $partial = basename($partial);
    if (!preg_match('/^[a-z0-9_\-]+$/i', $partial)) {
        return null;
    }
    $path = dirname(__DIR__) . '/partials/agreements/' . $partial . '.php';
    if (!is_file($path)) {
        return null;
    }
    return [
        'id' => $id,
        'version' => $version,
        'builtin' => false,
        'partial_path' => $path,
    ];
}

/**
 * Client-side availability map for the onboarding form: which countries
 * have a configured agreement. Only the campaign countries plus the
 * built-in US agreement are enumerated; every other code is treated as
 * unconfigured.
 */
function agreementAvailabilityMap(array $countries = ['US', 'CA', 'MX']): array {
    $map = [];
    foreach ($countries as $cc) {
        $agreement = agreementForCountry($cc);
        $map[$cc] = $agreement === null ? null
            : ['id' => $agreement['id'], 'version' => $agreement['version'], 'builtin' => $agreement['builtin']];
    }
    return $map;
}
