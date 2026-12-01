<?php
/**
 * Geographic routing for the public landing page.
 *
 * Called from index.php before output. An explicit dt_region cookie set by
 * the region selector always wins over geographic detection. Detection uses
 * only the LB-injected X-Client-Geo-Location backend-service header — never
 * a client-supplied header. Only the root page is considered (/ca/ and /mx/
 * are never redirect sources, so redirect loops are impossible). Bots,
 * non-GET, and non-HTML requests are never redirected so authentication,
 * API calls, webhooks, direct links, and indexing are unaffected.
 *
 * Returns the redirect target path ('/ca/' etc., relative to the app base
 * directory) or null when no redirect should happen.
 */
function dtGeoRouteTarget(): ?string
{
    $scriptDir = str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? ''));
    $scriptDir = ($scriptDir === '/' || $scriptDir === '.') ? '' : rtrim($scriptDir, '/');
    $relPath = substr((string)strtok($_SERVER['REQUEST_URI'] ?? '/', '?'), strlen($scriptDir));
    if ($relPath !== '' && $relPath !== '/' && $relPath !== '/index.php') {
        return null;
    }
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
        return null;
    }
    if (stripos($_SERVER['HTTP_ACCEPT'] ?? 'text/html', 'text/html') === false) {
        return null;
    }
    $ua = $_SERVER['HTTP_USER_AGENT'] ?? '';
    if (preg_match('/bot|crawler|spider|slurp|mediapartners|facebookexternal|linkedinbot|twitterbot|whatsapp|uptime|pingdom|headless/i', $ua)) {
        return null;
    }
    $region = strtolower(trim((string)($_COOKIE['dt_region'] ?? '')));
    if (!in_array($region, ['us', 'ca', 'mx'], true)) {
        $geo = strtolower(trim((string)($_SERVER['HTTP_X_CLIENT_GEO_LOCATION'] ?? '')));
        $region = in_array($geo, ['ca', 'mx'], true) ? $geo : 'us';
    }
    return $region === 'us' ? null : $scriptDir . '/' . $region . '/';
}
