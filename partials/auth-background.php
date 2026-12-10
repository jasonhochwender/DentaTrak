<?php
/**
 * Auth & onboarding background: seasonal decorations when a theme is active,
 * otherwise the classic floating circles. Shared by login/password/2FA pages
 * and the post-login Select a Practice screen (practice-setup.php).
 *
 * Decorations are purely decorative: aria-hidden, pointer-events none,
 * non-interactive. Honors prefers-reduced-motion via css/seasonal.css.
 * Any failure falls back to the classic background - auth and practice
 * selection are never affected by theme rendering.
 *
 * Preview: append ?seasonal_preview=<theme_id> to see a theme regardless of
 * schedule (decorations only; grants nothing).
 */

require_once __DIR__ . '/../api/seasonal-themes.php';

function renderClassicAuthBackground(string $fallback): void {
    if ($fallback === 'practice-setup') {
        echo '<div class="setup-bg" aria-hidden="true">'
            . '<div class="bg-shape bg-shape-1"></div>'
            . '<div class="bg-shape bg-shape-2"></div>'
            . '<div class="bg-shape bg-shape-3"></div>'
            . '</div>';
        return;
    }
    echo '<div class="login-bg-shapes" aria-hidden="true">'
        . '<div class="shape shape-1"></div>'
        . '<div class="shape shape-2"></div>'
        . '<div class="shape shape-3"></div>'
        . '<div class="shape shape-4"></div>'
        . '<div class="shape shape-5"></div>'
        . '</div>';
}

function renderAuthBackground(PDO $pdo, string $fallback = 'login'): void {
    $previewId = isset($_GET['seasonal_preview']) && is_string($_GET['seasonal_preview'])
        ? substr($_GET['seasonal_preview'], 0, 40) : null;
    $previewId = $previewId !== null && $previewId !== '' ? $previewId : null;

    $theme = null;
    try {
        $theme = seasonalResolveTheme($pdo, $previewId);
    } catch (Throwable $e) {
        error_log('[seasonal] resolve failed: ' . $e->getMessage());
    }

    if ($theme === null) {
        renderClassicAuthBackground($fallback);
        return;
    }

    $cfg = seasonalLoadConfig($pdo);
    // Only render slots that are enabled and whose artwork resolves
    // (built-in file present or admin-uploaded override); anything else
    // is skipped and an empty result falls back to the classic circles.
    $decos = array_values(array_filter((array)($theme['theme']['decorations'] ?? []), function ($d) use ($cfg, $theme) {
        if (!is_array($d)) return false;
        if (isset($d['enabled']) && empty($d['enabled'])) return false;
        if (empty($d['asset'])) return false;
        return seasonalAssetExists($cfg, $theme['theme_id'], (string)$d['asset']);
    }));
    if (!$decos) {
        // Theme resolved but has no artwork - fall back to classic.
        renderClassicAuthBackground($fallback);
        return;
    }

    echo '<div class="login-bg-seasonal" data-seasonal-theme="' . htmlspecialchars($theme['theme_id'], ENT_QUOTES) . '" aria-hidden="true">';
    foreach ($decos as $i => $d) {
        $src = seasonalAssetUrl($cfg, $theme['theme_id'], (string)$d['asset']);
        $style = sprintf(
            'left:%s%%;top:%s%%;width:%dpx;--dur:%ds;--del:%ds;--rot:%sdeg;--op:%s',
            (float)$d['x'], (float)$d['y'], (int)$d['s'],
            (int)$d['dur'], (int)$d['del'], (float)$d['rot'], (float)$d['op']
        );
        $animType = (string)($d['anim'] ?? 'float');
        $anim = in_array($animType, ['fall', 'flyby'], true) ? ' seasonal-deco--' . $animType : '';
        $fx = (($d['fx'] ?? '') === 'lights') ? ' seasonal-deco--fx-lights' : '';
        echo '<img class="seasonal-deco' . $anim . $fx . '" src="' . htmlspecialchars($src, ENT_QUOTES)
            . '" alt="" loading="lazy" draggable="false" style="' . $style . '">';
    }

    // Optional procedural snowfall layer: js/seasonal.js reads the config and
    // clones the flake SVGs inline so each can carry its own color/size/timing.
    $snowSpec = $theme['theme']['snow'] ?? null;
    if (is_array($snowSpec)) {
        $snowAssets = [];
        foreach ((array)($snowSpec['assets'] ?? []) as $a) {
            if (is_string($a) && seasonalAssetExists($cfg, $theme['theme_id'], $a)) {
                $snowAssets[] = seasonalAssetUrl($cfg, $theme['theme_id'], $a);
            }
        }
        if ($snowAssets) {
            $snowCfg = [
                'count'  => max(6, min(60, (int)($snowSpec['count'] ?? 40))),
                'assets' => $snowAssets,
                'colors' => array_values(array_filter((array)($snowSpec['colors'] ?? []), 'is_string')),
            ];
            echo '<div class="seasonal-snow" data-snow="'
                . htmlspecialchars(json_encode($snowCfg), ENT_QUOTES) . '"></div>';
        }
    }
    echo '</div>';
    echo '<script src="' . htmlspecialchars(appAssetUrl('js/seasonal.js'), ENT_QUOTES) . '" defer></script>';
}
