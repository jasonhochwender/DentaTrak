<?php
/**
 * Canonical marketing unsubscribe URL construction and validation.
 *
 * Marketing email may never transmit a relative or unapproved unsubscribe
 * destination. Production uses exactly https://dentatrak.com; the small
 * explicit test/local host allowlist exists only for non-production send
 * tests. Token values are never included in validation failure messages.
 */
final class MarketingUnsubscribe
{
    public const PRODUCTION_ORIGIN = 'https://dentatrak.com';
    private const APPROVED_HOSTS = [
        'dentatrak.com' => true,
        'dentatrak.test' => true,
        'localhost' => true,
        '127.0.0.1' => true,
    ];

    /** Normalize and validate the configured public base URL. */
    public static function validateBaseUrl(string $baseUrl): string
    {
        $baseUrl = rtrim(trim($baseUrl), '/');
        if ($baseUrl === '') throw new InvalidArgumentException('missing_base_url');
        $p = parse_url($baseUrl);
        if (!is_array($p) || empty($p['host'])) throw new InvalidArgumentException('invalid_base_url');
        if (isset($p['user']) || isset($p['pass']) || isset($p['query']) || isset($p['fragment']) || isset($p['port'])) {
            throw new InvalidArgumentException('invalid_base_url_component');
        }
        $host = strtolower((string)$p['host']);
        if (!isset(self::APPROVED_HOSTS[$host])) throw new InvalidArgumentException('unapproved_domain');
        $scheme = (string)($p['scheme'] ?? '');
        $localHttp = in_array($host, ['localhost', '127.0.0.1'], true) && $scheme === 'http';
        if ($scheme !== 'https' && !$localHttp) throw new InvalidArgumentException('unapproved_scheme');
        // The production canonical origin is exact; www or any other host
        // is not an approved substitute in production mail.
        if ($host === 'dentatrak.com' && $baseUrl !== self::PRODUCTION_ORIGIN) {
            throw new InvalidArgumentException('noncanonical_production_origin');
        }
        $path = (string)($p['path'] ?? '');
        if ($path !== '' && (strpos($path, '..') !== false || !str_starts_with($path, '/'))) {
            throw new InvalidArgumentException('invalid_base_url_path');
        }
        return $baseUrl;
    }

    /** Resolve the configured app base URL without silently falling back to a relative URL. */
    public static function baseUrlFromConfig(array $appConfig): string
    {
        return self::validateBaseUrl((string)($appConfig['baseUrl'] ?? ''));
    }

    /** Build and validate a recipient unsubscribe URL. Tokens are opaque 64-char hex strings. */
    public static function urlForToken(string $baseUrl, string $token): string
    {
        if (!preg_match('/^[0-9a-f]{64}$/', $token)) throw new InvalidArgumentException('invalid_token');
        return self::validateBaseUrl($baseUrl) . '/unsubscribe.php?t=' . $token;
    }

    /** Preview-only URL; explicitly nonfunctional and never valid for suppression. */
    public static function previewUrl(string $baseUrl): string
    {
        return self::validateBaseUrl($baseUrl) . '/unsubscribe.php?t=preview';
    }

    /**
     * Validate the exact materials about to be transmitted. This intentionally
     * compares the HTML footer, text footer, and headers generated from the
     * same canonical URL so a future assembly regression fails closed.
     */
    public static function validateTransmissionMaterials(string $url, string $token, string $htmlFooter, string $textFooter, array $headers): void
    {
        if (!preg_match('/^[0-9a-f]{64}$/', $token)) throw new InvalidArgumentException('invalid_token');
        $p = parse_url($url);
        if (!is_array($p) || ($p['scheme'] ?? '') !== 'https' || empty($p['host'])) {
            throw new InvalidArgumentException('relative_or_invalid_url');
        }
        // Transmission is stricter than preview construction: a real email
        // must always use the exact canonical production endpoint. Local or
        // test hosts may be previewed, but they are never valid destinations
        // in delivered marketing mail.
        if (isset($p['user']) || isset($p['pass']) || isset($p['port']) || isset($p['fragment']) || strtolower((string)$p['host']) !== 'dentatrak.com') {
            throw new InvalidArgumentException('unapproved_domain');
        }
        $path = (string)($p['path'] ?? '');
        if ($path !== '/unsubscribe.php') throw new InvalidArgumentException('invalid_unsubscribe_path');
        parse_str((string)($p['query'] ?? ''), $q);
        if (array_keys($q) !== ['t'] || ($q['t'] ?? '') !== $token) throw new InvalidArgumentException('token_mismatch');
        $escaped = htmlspecialchars($url, ENT_QUOTES, 'UTF-8');
        if (strpos($htmlFooter, 'href="' . $escaped . '"') === false) {
            throw new InvalidArgumentException('html_footer_mismatch');
        }
        if (strpos($textFooter, 'unsubscribe here: ' . $url) === false) {
            throw new InvalidArgumentException('text_footer_mismatch');
        }
        if (($headers['List-Unsubscribe'] ?? '') !== '<' . $url . '>') {
            throw new InvalidArgumentException('list_unsubscribe_mismatch');
        }
        if (($headers['List-Unsubscribe-Post'] ?? '') !== 'List-Unsubscribe=One-Click') {
            throw new InvalidArgumentException('missing_one_click_header');
        }
    }
}
