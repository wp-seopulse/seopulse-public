<?php

/**
 * Visitor IP address, shared by every feature that needs it (404 monitor, consent log
 * rate limit, redirect hit log).
 *
 * Only REMOTE_ADDR is trusted by default, because any client can send a forwarded header.
 * Behind a reverse proxy, CDN or load balancer (Cloudflare, Nginx, a hosting proxy), REMOTE_ADDR
 * is the address of that proxy: every visitor would look the same. The administrator declares those
 * proxies in Tools > Preferences (exact IP addresses or CIDR ranges); the filter
 * `seopulse_trusted_proxies` can add more. The forwarded header is read only when REMOTE_ADDR is a
 * declared proxy, and walked from the right, so a value the visitor wrote on the left is never used.
 *
 * @package SEOPulse\Core\Http
 * @since 2.1.2
 */

declare(strict_types=1);

namespace SEOPulse\Core\Http;

if (!defined('ABSPATH')) {
    exit();
}

final class ClientIp
{
    /** Declared proxies: list of exact IPs or CIDR ranges. */
    public const OPTION = 'seopulse_trusted_proxies';

    /**
     * The visitor address ('' when REMOTE_ADDR is missing or invalid).
     */
    public static function resolve(): string
    {
        $remote = self::validIp(self::server('REMOTE_ADDR'));

        if ('' === $remote) {
            return '';
        }

        $trusted = self::trusted();
        $forwarded = self::server('HTTP_X_FORWARDED_FOR');

        if ([] === $trusted || !self::isTrusted($remote, $trusted) || '' === $forwarded) {
            return $remote;
        }

        foreach (array_reverse(array_map('trim', explode(',', $forwarded))) as $candidate) {
            $ip = self::validIp($candidate);

            if ('' !== $ip && !self::isTrusted($ip, $trusted)) {
                return $ip;
            }
        }

        return $remote;
    }

    /**
     * Declared proxies (option + filter), exact IPs or CIDR ranges.
     *
     * @return list<string>
     */
    public static function trusted(): array
    {
        $stored = get_option(self::OPTION, []);

        /**
         * Declares the reverse proxies / load balancers in front of the site.
         *
         * @since 1.9.5
         * @param string[] $proxies Exact IP addresses or CIDR ranges, as saved in Tools > Preferences.
         */
        $proxies = (array) apply_filters('seopulse_trusted_proxies', is_array($stored) ? $stored : []);

        return array_values(
            array_filter(array_map('strval', $proxies), static fn(string $entry): bool => self::validEntry($entry)),
        );
    }

    /**
     * True when a visitor address header is present although no proxy is declared: every visitor
     * then probably shares the address of the proxy.
     */
    public static function proxyHeaderWithoutDeclaration(): bool
    {
        if ([] !== self::trusted()) {
            return false;
        }

        return '' !== self::server('HTTP_X_FORWARDED_FOR') || '' !== self::server('HTTP_CF_CONNECTING_IP');
    }

    /**
     * Turns what the administrator typed (one entry per line or separated by commas) into a clean
     * list. Invalid entries are dropped.
     *
     * @return list<string>
     */
    public static function parse(string $text): array
    {
        $entries = preg_split('/[\s,;]+/', $text, -1, PREG_SPLIT_NO_EMPTY);
        $clean = [];

        foreach (false === $entries ? [] : $entries as $entry) {
            $entry = trim($entry);

            if (self::validEntry($entry) && !in_array($entry, $clean, true)) {
                $clean[] = $entry;
            }
        }

        return array_slice($clean, 0, 100);
    }

    /**
     * Saves the declared proxies from the text typed in Tools > Preferences.
     *
     * @return list<string> What was saved.
     */
    public static function save(string $text): array
    {
        $list = self::parse($text);

        // Not autoloaded: read only when a visitor address is needed.
        update_option(self::OPTION, $list, false);

        return $list;
    }

    /**
     * Whether an address is one of the declared proxies (exact match or inside a CIDR range).
     *
     * @param list<string> $trusted
     */
    public static function isTrusted(string $ip, array $trusted): bool
    {
        foreach ($trusted as $entry) {
            if (!str_contains($entry, '/')) {
                if ($entry === $ip) {
                    return true;
                }

                continue;
            }

            if (self::inRange($ip, $entry)) {
                return true;
            }
        }

        return false;
    }

    private static function inRange(string $ip, string $cidr): bool
    {
        [$base, $bits] = explode('/', $cidr, 2);

        $ipBin = inet_pton($ip);
        $baseBin = inet_pton($base);

        if (false === $ipBin || false === $baseBin || strlen($ipBin) !== strlen($baseBin)) {
            return false;
        }

        $bits = (int) $bits;
        $full = intdiv($bits, 8);
        $rest = $bits % 8;

        if ($full > 0 && substr($ipBin, 0, $full) !== substr($baseBin, 0, $full)) {
            return false;
        }

        if (0 === $rest) {
            return true;
        }

        $mask = (0xff << 8 - $rest) & 0xff;

        return (ord($ipBin[$full]) & $mask) === (ord($baseBin[$full]) & $mask);
    }

    private static function validEntry(string $entry): bool
    {
        if (!str_contains($entry, '/')) {
            return '' !== self::validIp($entry);
        }

        [$base, $bits] = explode('/', $entry, 2);

        if ('' === self::validIp($base) || !ctype_digit($bits)) {
            return false;
        }

        $max = false === filter_var($base, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) ? 128 : 32;

        return (int) $bits <= $max;
    }

    private static function validIp(string $value): string
    {
        return false !== filter_var($value, FILTER_VALIDATE_IP) ? $value : '';
    }

    private static function server(string $key): string
    {
        return isset($_SERVER[$key]) ? sanitize_text_field(wp_unslash((string) $_SERVER[$key])) : '';
    }
}
