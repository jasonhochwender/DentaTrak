<?php
/**
 * ISO 3166-1 alpha-2 country helpers.
 *
 * Country is stored canonically as the 2-letter code (country_code columns
 * on practices and marketing_orgs). Display names and flags are derived
 * from the code - never stored separately. The app has no intl extension,
 * so the full ISO name map is bundled here.
 */

/** Full ISO 3166-1 alpha-2 code => English short name map. */
function countryList(): array {
    static $map = [
        'AD' => 'Andorra', 'AE' => 'United Arab Emirates', 'AF' => 'Afghanistan',
        'AG' => 'Antigua and Barbuda', 'AI' => 'Anguilla', 'AL' => 'Albania',
        'AM' => 'Armenia', 'AO' => 'Angola', 'AQ' => 'Antarctica',
        'AR' => 'Argentina', 'AS' => 'American Samoa', 'AT' => 'Austria',
        'AU' => 'Australia', 'AW' => 'Aruba', 'AX' => 'Aland Islands',
        'AZ' => 'Azerbaijan', 'BA' => 'Bosnia and Herzegovina', 'BB' => 'Barbados',
        'BD' => 'Bangladesh', 'BE' => 'Belgium', 'BF' => 'Burkina Faso',
        'BG' => 'Bulgaria', 'BH' => 'Bahrain', 'BI' => 'Burundi',
        'BJ' => 'Benin', 'BL' => 'Saint Barthelemy', 'BM' => 'Bermuda',
        'BN' => 'Brunei', 'BO' => 'Bolivia', 'BQ' => 'Caribbean Netherlands',
        'BR' => 'Brazil', 'BS' => 'Bahamas', 'BT' => 'Bhutan',
        'BV' => 'Bouvet Island', 'BW' => 'Botswana', 'BY' => 'Belarus',
        'BZ' => 'Belize', 'CA' => 'Canada', 'CC' => 'Cocos (Keeling) Islands',
        'CD' => 'DR Congo', 'CF' => 'Central African Republic', 'CG' => 'Congo',
        'CH' => 'Switzerland', 'CI' => "Cote d'Ivoire", 'CK' => 'Cook Islands',
        'CL' => 'Chile', 'CM' => 'Cameroon', 'CN' => 'China', 'CO' => 'Colombia',
        'CR' => 'Costa Rica', 'CU' => 'Cuba', 'CV' => 'Cabo Verde',
        'CW' => 'Curacao', 'CX' => 'Christmas Island', 'CY' => 'Cyprus',
        'CZ' => 'Czechia', 'DE' => 'Germany', 'DJ' => 'Djibouti',
        'DK' => 'Denmark', 'DM' => 'Dominica', 'DO' => 'Dominican Republic',
        'DZ' => 'Algeria', 'EC' => 'Ecuador', 'EE' => 'Estonia', 'EG' => 'Egypt',
        'EH' => 'Western Sahara', 'ER' => 'Eritrea', 'ES' => 'Spain',
        'ET' => 'Ethiopia', 'FI' => 'Finland', 'FJ' => 'Fiji',
        'FK' => 'Falkland Islands', 'FM' => 'Micronesia', 'FO' => 'Faroe Islands',
        'FR' => 'France', 'GA' => 'Gabon', 'GB' => 'United Kingdom',
        'GD' => 'Grenada', 'GE' => 'Georgia', 'GF' => 'French Guiana',
        'GG' => 'Guernsey', 'GH' => 'Ghana', 'GI' => 'Gibraltar',
        'GL' => 'Greenland', 'GM' => 'Gambia', 'GN' => 'Guinea',
        'GP' => 'Guadeloupe', 'GQ' => 'Equatorial Guinea', 'GR' => 'Greece',
        'GS' => 'South Georgia', 'GT' => 'Guatemala', 'GU' => 'Guam',
        'GW' => 'Guinea-Bissau', 'GY' => 'Guyana', 'HK' => 'Hong Kong',
        'HM' => 'Heard and McDonald Islands', 'HN' => 'Honduras',
        'HR' => 'Croatia', 'HT' => 'Haiti', 'HU' => 'Hungary',
        'ID' => 'Indonesia', 'IE' => 'Ireland', 'IL' => 'Israel',
        'IM' => 'Isle of Man', 'IN' => 'India', 'IO' => 'British Indian Ocean Territory',
        'IQ' => 'Iraq', 'IR' => 'Iran', 'IS' => 'Iceland', 'IT' => 'Italy',
        'JE' => 'Jersey', 'JM' => 'Jamaica', 'JO' => 'Jordan', 'JP' => 'Japan',
        'KE' => 'Kenya', 'KG' => 'Kyrgyzstan', 'KH' => 'Cambodia',
        'KI' => 'Kiribati', 'KM' => 'Comoros', 'KN' => 'Saint Kitts and Nevis',
        'KP' => 'North Korea', 'KR' => 'South Korea', 'KW' => 'Kuwait',
        'KY' => 'Cayman Islands', 'KZ' => 'Kazakhstan', 'LA' => 'Laos',
        'LB' => 'Lebanon', 'LC' => 'Saint Lucia', 'LI' => 'Liechtenstein',
        'LK' => 'Sri Lanka', 'LR' => 'Liberia', 'LS' => 'Lesotho',
        'LT' => 'Lithuania', 'LU' => 'Luxembourg', 'LV' => 'Latvia',
        'LY' => 'Libya', 'MA' => 'Morocco', 'MC' => 'Monaco', 'MD' => 'Moldova',
        'ME' => 'Montenegro', 'MF' => 'Saint Martin', 'MG' => 'Madagascar',
        'MH' => 'Marshall Islands', 'MK' => 'North Macedonia', 'ML' => 'Mali',
        'MM' => 'Myanmar', 'MN' => 'Mongolia', 'MO' => 'Macao',
        'MP' => 'Northern Mariana Islands', 'MQ' => 'Martinique',
        'MR' => 'Mauritania', 'MS' => 'Montserrat', 'MT' => 'Malta',
        'MU' => 'Mauritius', 'MV' => 'Maldives', 'MW' => 'Malawi',
        'MX' => 'Mexico', 'MY' => 'Malaysia', 'MZ' => 'Mozambique',
        'NA' => 'Namibia', 'NC' => 'New Caledonia', 'NE' => 'Niger',
        'NF' => 'Norfolk Island', 'NG' => 'Nigeria', 'NI' => 'Nicaragua',
        'NL' => 'Netherlands', 'NO' => 'Norway', 'NP' => 'Nepal', 'NR' => 'Nauru',
        'NU' => 'Niue', 'NZ' => 'New Zealand', 'OM' => 'Oman', 'PA' => 'Panama',
        'PE' => 'Peru', 'PF' => 'French Polynesia', 'PG' => 'Papua New Guinea',
        'PH' => 'Philippines', 'PK' => 'Pakistan', 'PL' => 'Poland',
        'PM' => 'Saint Pierre and Miquelon', 'PN' => 'Pitcairn',
        'PR' => 'Puerto Rico', 'PS' => 'Palestine', 'PT' => 'Portugal',
        'PW' => 'Palau', 'PY' => 'Paraguay', 'QA' => 'Qatar', 'RE' => 'Reunion',
        'RO' => 'Romania', 'RS' => 'Serbia', 'RU' => 'Russia', 'RW' => 'Rwanda',
        'SA' => 'Saudi Arabia', 'SB' => 'Solomon Islands', 'SC' => 'Seychelles',
        'SD' => 'Sudan', 'SE' => 'Sweden', 'SG' => 'Singapore',
        'SH' => 'Saint Helena', 'SI' => 'Slovenia', 'SJ' => 'Svalbard and Jan Mayen',
        'SK' => 'Slovakia', 'SL' => 'Sierra Leone', 'SM' => 'San Marino',
        'SN' => 'Senegal', 'SO' => 'Somalia', 'SR' => 'Suriname',
        'SS' => 'South Sudan', 'ST' => 'Sao Tome and Principe',
        'SV' => 'El Salvador', 'SX' => 'Sint Maarten', 'SY' => 'Syria',
        'SZ' => 'Eswatini', 'TC' => 'Turks and Caicos Islands', 'TD' => 'Chad',
        'TF' => 'French Southern Territories', 'TG' => 'Togo', 'TH' => 'Thailand',
        'TJ' => 'Tajikistan', 'TK' => 'Tokelau', 'TL' => 'Timor-Leste',
        'TM' => 'Turkmenistan', 'TN' => 'Tunisia', 'TO' => 'Tonga',
        'TR' => 'Turkiye', 'TT' => 'Trinidad and Tobago', 'TV' => 'Tuvalu',
        'TW' => 'Taiwan', 'TZ' => 'Tanzania', 'UA' => 'Ukraine',
        'UG' => 'Uganda', 'UM' => 'U.S. Minor Outlying Islands',
        'US' => 'United States', 'UY' => 'Uruguay', 'UZ' => 'Uzbekistan',
        'VA' => 'Vatican City', 'VC' => 'Saint Vincent and the Grenadines',
        'VE' => 'Venezuela', 'VG' => 'British Virgin Islands',
        'VI' => 'U.S. Virgin Islands', 'VN' => 'Vietnam', 'VU' => 'Vanuatu',
        'WF' => 'Wallis and Futuna', 'WS' => 'Samoa', 'YE' => 'Yemen',
        'YT' => 'Mayotte', 'ZA' => 'South Africa', 'ZM' => 'Zambia',
        'ZW' => 'Zimbabwe',
    ];
    return $map;
}

/** Normalize free input to a canonical alpha-2 code, or null when it is
 *  not a recognized ISO code. Accepts the 2-letter code or the English
 *  country name (so 'United States' -> 'US' on import). */
function countryNormalize($v): ?string {
    $s = trim((string)$v);
    if ($s === '') return null;
    $list = countryList();
    $code = strtoupper($s);
    if (isset($list[$code])) return $code;
    $nameL = mb_strtolower($s);
    foreach ($list as $c => $n) {
        if (mb_strtolower($n) === $nameL) return $c;
    }
    // Loose name matches for common variants ('USA', 'United States of America').
    $aliases = ['usa' => 'US', 'u.s.a.' => 'US', 'united states of america' => 'US',
        'america' => 'US', 'u.s.' => 'US', 'us' => 'US', 'uk' => 'GB',
        'great britain' => 'GB', 'england' => 'GB', 'south korea' => 'KR',
        'north korea' => 'KP', 'the netherlands' => 'NL', 'holland' => 'NL'];
    return $aliases[$nameL] ?? null;
}

/** Display name for a stored code ('US' => 'United States'), null when
 *  the value is missing or not a recognized ISO code. */
function countryName(?string $code): ?string {
    if ($code === null) return null;
    $list = countryList();
    $c = strtoupper(trim($code));
    return $list[$c] ?? null;
}

/* USPS state codes (50 states + DC + territories + military) used by the
 * conservative US-address detector. */
const US_STATE_CODES = [
    'AL','AK','AZ','AR','CA','CO','CT','DE','DC','FL','GA','HI','ID','IL','IN',
    'IA','KS','KY','LA','ME','MD','MA','MI','MN','MS','MO','MT','NE','NV','NH',
    'NJ','NM','NY','NC','ND','OH','OK','OR','PA','PR','RI','SC','SD','TN','TX',
    'UT','VT','VI','VA','WA','WV','WI','WY','AA','AE','AP','AS','GU','MP','UM',
];
const US_STATE_NAMES = [
    'ALABAMA','ALASKA','ARIZONA','ARKANSAS','CALIFORNIA','COLORADO','CONNECTICUT',
    'DELAWARE','FLORIDA','GEORGIA','HAWAII','IDAHO','ILLINOIS','INDIANA','IOWA',
    'KANSAS','KENTUCKY','LOUISIANA','MAINE','MARYLAND','MASSACHUSETTS','MICHIGAN',
    'MINNESOTA','MISSISSIPPI','MISSOURI','MONTANA','NEBRASKA','NEVADA',
    'NEW HAMPSHIRE','NEW JERSEY','NEW MEXICO','NEW YORK','NORTH CAROLINA',
    'NORTH DAKOTA','OHIO','OKLAHOMA','OREGON','PENNSYLVANIA','RHODE ISLAND',
    'SOUTH CAROLINA','SOUTH DAKOTA','TENNESSEE','TEXAS','UTAH','VERMONT',
    'VIRGINIA','WASHINGTON','WEST VIRGINIA','WISCONSIN','WYOMING',
    'DISTRICT OF COLUMBIA','PUERTO RICO',
];

/** Conservative United-States detector for the free-text practice_address
 *  blob. Returns 'US' only when the address clearly confirms the US:
 *  an explicit 'United States'/'USA' mention, a USPS state code adjacent
 *  to a 5-digit ZIP, or a full state name adjacent to a ZIP. Anything
 *  ambiguous (bare street, foreign postal code, state code with no ZIP)
 *  returns null so the record is left unset for manual review. */
function countryFromUsAddress(?string $address): ?string {
    $a = strtoupper(trim((string)$address));
    if ($a === '') return null;
    if (preg_match('/\bUNITED STATES(?: OF AMERICA)?\b|\bU\.?S\.?A\.?\b/', $a)) return 'US';
    $zip = '\d{5}(?:-\d{4})?';
    // "GA 31405", "MS39111" (no space), "Tx. 79119" - USPS code next to a
    // 5-digit ZIP. Lookbehind guards the code being a word suffix
    // ('AUSTIN2025' must not read as IN+2025); no trailing boundary so the
    // code may sit flush against the ZIP digits.
    if (preg_match('/(?<![A-Z])(?:' . implode('|', US_STATE_CODES) . ')[\s,\.]*' . $zip . '\b/', $a)) return 'US';
    // "Birmingham Alabama 35244", "Sugar Land, Texas - 77479" - full state
    // name within ~25 chars of a ZIP, either direction.
    $names = implode('|', US_STATE_NAMES);
    if (preg_match('/\b(?:' . $names . ')\b[\s,\.\-]{0,25}' . $zip . '\b/', $a)) return 'US';
    if (preg_match('/\b' . $zip . '[\s,\.\-]{0,25}(?:' . $names . ')\b/', $a)) return 'US';
    return null;
}
