<?php
/**
 * 2027 pricing update checks (no database, no Stripe calls).
 * Verifies: plan tier ordering, display prices, Stripe price-ID mapping
 * (new + legacy + FABG + add-on), and localized pricing strings.
 * Run: php tests/pricing-2027-test.php
 */
require_once __DIR__ . '/../api/plan-entitlements.php';
require_once __DIR__ . '/../api/stripe-price-map.php';
require_once __DIR__ . '/../api/fabg-billing.php';

$pass = 0; $fail = 0;
function check(string $name, bool $ok): void {
    global $pass, $fail;
    if ($ok) { $pass++; echo "PASS  $name\n"; }
    else { $fail++; echo "FAIL  $name\n"; }
}

// ── 1. Tier structure (unchanged) ───────────────────────────────────────────
check('included practices 1/2/5', getIncludedPracticeCount('operate') === 1 && getIncludedPracticeCount('control') === 2 && getIncludedPracticeCount('scale') === 5);
check('operate < control < scale', !planMeetsTier('operate', 'control') && planMeetsTier('control', 'control') && planMeetsTier('scale', 'control') && !planMeetsTier('control', 'scale'));
check('unknown plan fails closed', !planMeetsTier('unknown', 'operate') && !planMeetsTier(null, 'operate'));

// ── 2. Display prices (appConfig source-of-truth shape) ─────────────────────
$appConfigSrc = file_get_contents(__DIR__ . '/../api/appConfig.php');
check('operate $79/$790 in appConfig',  str_contains($appConfigSrc, "'operate' => ['month' => 7900, 'year' => 79000]"));
check('control $199/$1,990',            str_contains($appConfigSrc, "'control' => ['month' => 19900, 'year' => 199000]"));
check('scale $799/$7,990',              str_contains($appConfigSrc, "'scale'   => ['month' => 79900, 'year' => 799000]"));
check('scale add-on stays $99/$990',    str_contains($appConfigSrc, "'scale_additional' => ['month' => 9900, 'year' => 99000]"));
check('operate max_users = 10',         str_contains($appConfigSrc, "'max_users' => 10,"));

// ── 3. Stripe price map: new primary, legacy resolve, add-on excluded ───────
$cfg = ['stripe' => [
    'prices' => [
        'operate' => ['month' => 'price_new_op_m', 'year' => 'price_new_op_y'],
        'control' => ['month' => 'price_new_co_m', 'year' => 'price_new_co_y'],
        'scale'   => ['month' => 'price_new_sc_m', 'year' => 'price_new_sc_y',
                      'additional_month' => 'price_addon_m', 'additional_year' => 'price_addon_y'],
    ],
    'legacy_prices' => [
        'operate' => ['month' => 'price_old_op_m', 'year' => 'price_old_op_y'],
        'control' => ['month' => 'price_old_co_m', 'year' => 'price_old_co_y'],
        'scale'   => ['month' => 'price_old_sc_m', 'year' => 'price_old_sc_y'],
    ],
    'fabg' => [
        'annual_prices'        => ['operate' => 'price_fabg_op_y', 'control' => null, 'scale' => 'price_fabg_sc_y'],
        'legacy_annual_prices' => ['operate' => 'price_fabg_old_op_y', 'control' => 'price_fabg_old_co_y', 'scale' => null],
        'additional_annual_price' => 'price_fabg_addon_y',
    ],
]];
check('new operate monthly -> operate/month', resolvePlanFromPriceId('price_new_op_m', $cfg) === ['operate', 'month']);
check('new scale annual -> scale/year',       resolvePlanFromPriceId('price_new_sc_y', $cfg) === ['scale', 'year']);
check('legacy operate monthly still resolves', resolvePlanFromPriceId('price_old_op_m', $cfg) === ['operate', 'month']);
check('legacy control annual still resolves',  resolvePlanFromPriceId('price_old_co_y', $cfg) === ['control', 'year']);
check('legacy FABG annual still resolves',     resolvePlanFromPriceId('price_fabg_old_co_y', $cfg) === ['control', 'year']);
check('FABG annual resolves to plan/year',     resolvePlanFromPriceId('price_fabg_sc_y', $cfg) === ['scale', 'year']);
check('add-on never resolves to a plan',       resolvePlanFromPriceId('price_addon_m', $cfg) === ['unknown', null]);
check('FABG add-on never resolves',            resolvePlanFromPriceId('price_fabg_addon_y', $cfg) === ['unknown', null]);
check('checkout uses NEW ids',                 getStripePriceId('operate', 'month', $cfg) === 'price_new_op_m' && getStripePriceId('scale', 'year', $cfg) === 'price_new_sc_y');

// ── 4. FABG math at new prices (75% forever; annual = 12x monthly base) ─────
$fp = getFabgDisplayPrices($cfg === [] ? [] : ['stripe' => ['display_prices' => [
    'operate' => ['month' => 7900, 'year' => 79000],
    'control' => ['month' => 19900, 'year' => 199000],
    'scale'   => ['month' => 79900, 'year' => 799000],
]]]);
check('FABG operate monthly = $59.25', ($fp['operate']['month'] ?? 0) === 5925);
check('FABG scale annual = 12x $599.25 = $7,191', ($fp['scale']['year'] ?? 0) === 719100);

// ── 5. Localized prices (all locales show the new USD amounts) ──────────────
foreach (glob(__DIR__ . '/../locales/*.json') as $f) {
    $loc = basename($f, '.json');
    $d = json_decode(file_get_contents($f), true);
    $p = $d['marketing']['pricing'] ?? [];
    check("$loc parses + prices updated", is_array($d)
        && str_contains($p['operate_price_month'] ?? '', '79')
        && str_contains($p['control_price_month'] ?? '', '199')
        && str_contains($p['scale_price_month'] ?? '', '799')
        && str_contains($p['operate_annual'] ?? '', '790')
        && str_contains($p['control_annual'] ?? '', '990')
        && str_contains($p['scale_annual'] ?? '', '990')
        && str_contains($d['marketing']['plan_features']['operate_users'] ?? '', '10')
    );
    // The $99 add-on intentionally remains $99.
    check("$loc add-on stays \$99", str_contains($p['scale_addon_month'] ?? '', '99'));
}

echo "\n$pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
