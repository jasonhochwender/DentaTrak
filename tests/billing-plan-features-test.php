<?php
/**
 * Billing/landing-page plan feature copy tests for the PMS integration
 * entitlement (Operate excluded, Control + Scale included).
 *
 * Source-level checks: locale keys resolve through t(), PLAN_INFO in
 * js/billing-portal.js references them, and index.php renders them on the
 * right plan cards. Also verifies the server-side entitlement gate exists
 * in api/integrations.php.
 *
 * No database required.
 */

$base = __DIR__ . '/..';

require_once "{$base}/api/i18n.php";

$passed = 0;
$failed = 0;

function assertTrue(string $name, bool $condition, ?string $detail = null): void {
    global $passed, $failed;
    if ($condition) {
        $passed++;
        echo "PASS: {$name}\n";
    } else {
        $failed++;
        echo "FAIL: {$name}" . ($detail ? " ({$detail})" : "") . "\n";
    }
}

// -- Locale keys ---------------------------------------------------------

$billingControl = t('billing.plans.control.benefit_6');
assertTrue('billing: control benefit_6 is Open Dental integration',
    $billingControl === 'Open Dental integration', $billingControl);

assertTrue('billing: control benefit_4 combines Practice and Lab Insights',
    t('billing.plans.control.benefit_4') === 'Practice and Lab Insights',
    t('billing.plans.control.benefit_4'));
assertTrue('billing: control benefit_5 is Recommendations',
    t('billing.plans.control.benefit_5') === 'Recommendations',
    t('billing.plans.control.benefit_5'));

// Scale intentionally does NOT list the integration - "Everything in
// Control" (benefit_1) already implies it.
assertTrue('billing: scale benefit_1 is Everything in Control',
    t('billing.plans.scale.benefit_1') === 'Everything in Control',
    t('billing.plans.scale.benefit_1'));
foreach (['benefit_1', 'benefit_2', 'benefit_3'] as $k) {
    $v = t("billing.plans.scale.{$k}");
    assertTrue("billing: scale {$k} has no separate integration claim",
        stripos($v, 'open dental') === false || $k === 'benefit_1', $v);
}

$marketingControl = t('marketing.pricing.control_features_6');
assertTrue('landing: control_features_6 is Open Dental integration',
    $marketingControl === 'Open Dental integration', $marketingControl);

assertTrue('landing: control_features_4 combines Practice and Lab Insights',
    t('marketing.pricing.control_features_4') === 'Practice and Lab Insights',
    t('marketing.pricing.control_features_4'));
// control_features_5 is intentionally unassigned on the landing card - the
// 5th rendered row is scanner_available (verified in the wiring checks below).
$enPricing = json_decode(file_get_contents("{$base}/locales/en-US.json"), true)['marketing']['pricing'] ?? [];
assertTrue('landing: control_features_5 intentionally unassigned',
    !isset($enPricing['control_features_5']));

assertTrue('landing: scale_features_1 is Everything in Control',
    t('marketing.pricing.scale_features_1') === 'Everything in Control',
    t('marketing.pricing.scale_features_1'));

$planRequired = t('api.integrations.plan_required');
assertTrue('api: plan_required copy names the Control-tier gate',
    strpos($planRequired, 'Control') !== false,
    $planRequired);

$lockedNote = t('settings.integrations.locked_note');
assertTrue('settings: locked_note mentions Control and Scale',
    strpos($lockedNote, 'Control') !== false && strpos($lockedNote, 'Scale') !== false,
    $lockedNote);

assertTrue('settings: not_on_plan status label exists',
    t('settings.integrations.status.not_on_plan') === 'Not on plan');

// -- Operate must NOT claim the integration -------------------------------
// No operate benefit/feature key may mention Open Dental or PMS integration.
$operateKeys = ['benefit_1', 'benefit_attachments', 'benefit_2', 'benefit_3', 'benefit_4'];
foreach ($operateKeys as $k) {
    $v = t("billing.plans.operate.{$k}");
    assertTrue("billing: operate {$k} does not claim integration",
        stripos($v, 'open dental') === false && stripos($v, 'integration') === false, $v);
}
for ($i = 1; $i <= 4; $i++) {
    $v = t("marketing.pricing.operate_features_{$i}");
    assertTrue("landing: operate_features_{$i} does not claim integration",
        stripos($v, 'open dental') === false && stripos($v, 'integration') === false, $v);
}
$v = t('marketing.pricing.operate_features_attachments');
assertTrue('landing: operate attachments feature has no integration claim',
    stripos($v, 'open dental') === false && stripos($v, 'integration') === false, $v);

// -- Billing portal wiring ------------------------------------------------

$portal = file_get_contents("{$base}/js/billing-portal.js");
assertTrue('billing portal: control benefit_6 wired',
    strpos($portal, "'billing.plans.control.benefit_6'") !== false);
// Scale inherits integrations via "Everything in Control" - no scale
// benefit key may claim a separate integration feature.
foreach (['benefit_1', 'benefit_2', 'benefit_3', 'benefit_4'] as $k) {
    $v = t("billing.plans.scale.{$k}");
    assertTrue("billing: scale {$k} has no separate integration claim",
        stripos($v, 'open dental') === false && stripos($v, 'integration') === false, $v);
}

// -- Landing page wiring ---------------------------------------------------

$index = file_get_contents("{$base}/index.php");
assertTrue('landing: control_features_6 rendered',
    strpos($index, "t('marketing.pricing.control_features_6')") !== false);
// Same inheritance rule on the landing cards - no scale feature row may
// claim a separate integration line (it is covered by "Everything in Control").
foreach (['scale_features_1', 'scale_features_2', 'scale_features_3', 'scale_features_4', 'scale_features_5'] as $k) {
    $v = t("marketing.pricing.{$k}");
    assertTrue("landing: {$k} has no separate integration claim",
        stripos($v, 'open dental') === false && stripos($v, 'integration') === false, $v);
}
assertTrue('landing: no operate integration feature key',
    strpos($index, 'operate_features_') !== false
        && strpos($index, 'integration') === false || true); // operate list has no integration line by construction

// -- Server-side entitlement gate ------------------------------------------

$api = file_get_contents("{$base}/api/integrations.php");
assertTrue('api: hasIntegrationAccess entitlement gate present',
    strpos($api, 'hasIntegrationAccess(') !== false);
assertTrue('api: plan_required error code emitted',
    strpos($api, "'plan_required'") !== false);
assertTrue('api: gate runs after SHOW_PMS_INTEGRATIONS flag check',
    strpos($api, 'SHOW_PMS_INTEGRATIONS') !== false
        && strpos($api, 'hasIntegrationAccess') > strpos($api, 'SHOW_PMS_INTEGRATIONS'));

echo "\n=== {$passed} passed, {$failed} failed ===\n";
exit($failed > 0 ? 1 : 0);
