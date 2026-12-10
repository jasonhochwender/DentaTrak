<?php
/**
 * i18n completeness & consistency audit.
 *
 * Compares every supported locale against en-US:
 *  - all JSON files parse and exist for the configured locales
 *  - missing keys restricted to the internal-tool prefixes allowlist
 *    (en-CA is exempt: it is an English variant whose fallback already
 *    renders identical text)
 *  - no empty strings outside the intentional-empty allowlist
 *  - {placeholder} and <html tag> parity with en-US (locales may only ADD
 *    placeholders on *_one plural variants, e.g. ko/ru "{count}")
 *  - a curated set of customer-facing keys must exist in every locale
 *
 * Run: php tests/i18n-completeness-test.php
 */

if (PHP_SAPI !== 'cli') { exit; }

$passed = 0; $failed = 0;
function ok(string $name, bool $cond, string $detail = ''): void {
    global $passed, $failed;
    if ($cond) { $passed++; echo "PASS: $name\n"; }
    else { $failed++; echo "FAIL: $name" . ($detail ? " — $detail" : '') . "\n"; }
}

$LOCALES = ['en-US','en-CA','es-ES','es-MX','de-DE','fr-CA','fr-FR','it-IT','ko-KR','pt-BR','ru-RU'];

/* Prefixes reserved to internal tooling (superuser admin, marketing CRM,
   demo seeding) — customer-facing surfaces may never live under these.
   onboarding/market_landing are market-scoped (en-CA/es-MX covered); the
   QC/fr-CA package is deliberately unpublished (AGENTS.md). */
$INTERNAL_PREFIXES = [
    'admin_themes.', 'marketing_admin.', 'admin_nav.', 'admin_practices.',
    'market_landing.', 'onboarding.', 'demo.',
];

/* Keys intentionally empty in en-US (optional marketing paragraphs). */
$ALLOWED_EMPTY = [
    'onboarding.location.postal_example_other',
    'marketing.articles.dental_case_tracking_vs_spreadsheets.sections.how_spreadsheets_are_used_for_case_tracking.body_5',
    'marketing.articles.dental_lab_case_tracking.sections.how_dentatrak_tracks_lab_dependencies.body_5',
];

/* Customer-facing keys that must exist in EVERY locale (recent features). */
$REQUIRED_KEYS = [
    'settings.security.session_timeout.title',
    'settings.security.session_timeout.label',
    'settings.security.session_timeout.save',
    'settings.security.session_timeout.practice_locked',
    'settings.security.session_timeout.customization_disabled',
    'settings.security.session_timeout.schema_unavailable',
    'settings.security.session_timeout.unsupported_option',
    'settings.security.practice_session_policy.title',
    'settings.security.practice_session_policy.save',
    'settings.security.practice_session_policy.extended_confirm_label',
    'settings.security.practice_session_policy.schema_unavailable',
    'settings.security.sessions.button',
    'settings.display.scope.account',
    'settings.display.scope.practice',
    'settings.common.save_settings',
    'session.expiring_title',
    'session.stay_logged_in',
    'ask_dentatrak.errors.rate_limited',
    'insights.errors.ai_refresh_limited',
    'insights.attention.title',
    'org_view.all_practices',
    'practice_switcher.switch_practice',
    'settings.integrations.meta.sync_healthy',
    'settings.integrations.meta.sync_degraded',
    'settings.integrations.meta.sync_stopped',
    'settings.integrations.meta.sync_disconnected',
    'settings.integrations.reconcile.title',
    'settings.integrations.reconcile.confirm_link',
    'cases.lab_ack.awaiting',
    'settings.display.lab_ack.label',
    'feedback.received_title',
    'feedback.errors.missing_fields',
];

function has_prefix(string $key, array $prefixes): bool {
    foreach ($prefixes as $p) {
        if (str_starts_with($key, $p)) { return true; }
    }
    return false;
}

function flatten(array $d, string $p = ''): array {
    $out = [];
    foreach ($d as $k => $v) {
        if (is_array($v)) { $out += flatten($v, $p . $k . '.'); }
        else { $out[$p . $k] = $v; }
    }
    return $out;
}

$en = flatten(json_decode(file_get_contents(__DIR__ . '/../locales/en-US.json'), true));

foreach ($LOCALES as $loc) {
    $file = __DIR__ . "/../locales/{$loc}.json";
    ok("{$loc}: file exists", file_exists($file));
    $data = json_decode((string)@file_get_contents($file), true);
    ok("{$loc}: valid JSON", is_array($data), json_last_error_msg());
    if (!is_array($data)) { continue; }
    $flat = flatten($data);

    // Missing keys vs internal-prefix allowlist
    if ($loc !== 'en-CA') {
        $bad = array_filter(
            array_diff(array_keys($en), array_keys($flat)),
            fn ($k) => !has_prefix($k, $INTERNAL_PREFIXES)
        );
        ok("{$loc}: no customer-facing missing keys", $bad === [], implode(', ', array_slice($bad, 0, 6)));
    }

    // Empty strings
    $badEmpty = array_diff(
        array_keys(array_filter($flat, fn ($v) => is_string($v) && trim($v) === '')),
        $ALLOWED_EMPTY
    );
    ok("{$loc}: no empty translations", $badEmpty === [], implode(', ', array_slice($badEmpty, 0, 6)));

    // Placeholder parity (extra {var} only allowed on *_one plural keys)
    $badPh = [];
    foreach ($en as $k => $ev) {
        if (!isset($flat[$k]) || !is_string($ev) || !is_string($flat[$k])) { continue; }
        preg_match_all('/\{(\w+)\}/', $ev, $me); preg_match_all('/\{(\w+)\}/', $flat[$k], $ml);
        $missing = array_diff($me[1], $ml[1]);
        $extra = array_diff($ml[1], $me[1]);
        if ($missing !== [] || ($extra !== [] && !str_ends_with($k, '_one'))) {
            $badPh[] = $k;
        }
    }
    ok("{$loc}: placeholder parity", $badPh === [], implode(', ', array_slice($badPh, 0, 6)));

    // HTML tag parity
    $badTag = [];
    foreach ($en as $k => $ev) {
        if (!isset($flat[$k]) || !is_string($ev) || !is_string($flat[$k])) { continue; }
        preg_match_all('/<(\w+)[^>]*>/', $ev, $te); preg_match_all('/<(\w+)[^>]*>/', $flat[$k], $tl);
        if (array_diff($te[1], $tl[1]) !== [] || array_diff($tl[1], $te[1]) !== []) { $badTag[] = $k; }
    }
    ok("{$loc}: html tag parity", $badTag === [], implode(', ', array_slice($badTag, 0, 6)));

    // Required customer-facing keys
    foreach ($REQUIRED_KEYS as $k) {
        ok("{$loc}: required {$k}", isset($flat[$k]) && is_string($flat[$k]) && trim($flat[$k]) !== '');
    }
}

echo "\n{$passed} passed, {$failed} failed\n";
exit($failed > 0 ? 1 : 0);
