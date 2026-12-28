<?php

/**
 * Consent cookie written by the server
 *
 * @package SEOPulse\Modules\Analytics
 * @since 2.2.1
 */

declare(strict_types=1);

namespace SEOPulse\Modules\Analytics;

if (!defined('ABSPATH')) {
    exit();
}

/**
 * Safari erases what scripts have stored, cookies included, after seven days of use without a visit.
 * A cookie received from the server is not concerned: the banner sends the choice here, and gets it
 * back as a Set-Cookie header. Nothing is stored on the site.
 */
final class ConsentCookie
{
    /**
     * Rebuilds the cookie value from the choice sent by the banner; nothing else than expected goes in.
     *
     * @param array<string, mixed> $payload
     * @return string|null JSON as the banner writes it, null when the payload is not a choice.
     */
    public static function value(array $payload): ?string
    {
        $categories = $payload['categories'] ?? null;
        $patterns = [
            'timestamp' => '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d{1,3})?Z$/D',
            'version' => '/^[0-9A-Za-z._-]{1,20}$/D',
            'consentId' => '/^[a-f0-9]{32}$/D',
        ];

        if (!is_array($categories)) {
            return null;
        }

        foreach ($patterns as $key => $pattern) {
            if (!is_string($payload[$key] ?? null) || preg_match($pattern, $payload[$key]) !== 1) {
                return null;
            }
        }

        $choice = ['essential' => true];

        foreach (['statistics', 'marketing', 'preferences'] as $name) {
            if (!is_bool($categories[$name] ?? null)) {
                return null;
            }

            $choice[$name] = $categories[$name];
        }

        return (string) wp_json_encode([
            'categories' => $choice,
            'timestamp' => $payload['timestamp'],
            'version' => $payload['version'],
            'consentId' => $payload['consentId'],
        ]);
    }

    /**
     * Same name, path and attributes as the cookie written by the banner, which it replaces.
     *
     * @param array<string, mixed> $settings Analytics settings.
     */
    public static function send(string $value, array $settings): bool
    {
        $name = (string) ($settings['cookie_name'] ?? 'seopulse_consent');

        if (preg_match('/^[A-Za-z0-9_-]+$/D', $name) !== 1 || headers_sent()) {
            return false;
        }

        $days = max(1, min(395, (int) ($settings['cookie_expiry'] ?? 180)));

        return setrawcookie($name, rawurlencode($value), [
            'expires' => time() + $days * DAY_IN_SECONDS,
            'path' => '/',
            'secure' => is_ssl(),
            'httponly' => false, // The banner reads it.
            'samesite' => 'Lax',
        ]);
    }

    /**
     * Only a page of this very origin may ask: WordPress accepts REST requests from any origin.
     *
     * @param string|null $fetchSite Sec-Fetch-Site header.
     * @param string|null $origin    Origin header, for the browsers that do not send the former.
     * @param string      $host      Host header of the request.
     */
    public static function sameOrigin(?string $fetchSite, ?string $origin, string $host): bool
    {
        if ($fetchSite !== null && $fetchSite !== '') {
            return $fetchSite === 'same-origin';
        }

        $parts = wp_parse_url((string) $origin);

        if (!is_array($parts) || empty($parts['host'])) {
            return false;
        }

        $from = $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');

        return $host !== '' && strcasecmp($from, $host) === 0;
    }
}
