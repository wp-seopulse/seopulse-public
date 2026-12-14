<?php

/**
 * Per-visitor rate limiter, shared by the public endpoints (404 monitor, consent log,
 * headless batch).
 *
 * With a persistent object cache (Redis, Memcached...) the counter lives in memory and is
 * incremented atomically: no database write, and two simultaneous requests cannot both read the
 * same value. Without one, the only store shared between requests is the database, so the
 * counter is a short-lived transient, as before. The visitor's address is hashed with the site
 * salt and never stored in clear.
 *
 * @package SEOPulse\Core\Http
 * @since 2.1.2
 */

declare(strict_types=1);

namespace SEOPulse\Core\Http;

if (!defined('ABSPATH')) {
    exit;
}

final class RateLimiter
{
    private const GROUP = 'seopulse_ratelimit';

    /**
     * Counts one hit and tells whether it is allowed.
     *
     * @param string $bucket   Short name of the limited action (letters, digits, underscore).
     * @param string $identity Visitor identity, usually the resolved IP address.
     * @param int    $limit    Hits allowed per window; 0 or less means no limit.
     * @param int    $window   Window length in seconds.
     *
     * @return bool True when the hit is allowed, false when the limit is reached.
     */
    public static function allow(string $bucket, string $identity, int $limit, int $window = 60): bool
    {
        if ($limit <= 0) {
            return true;
        }

        $window = max(1, $window);
        $key    = 'seopulse_rl_' . $bucket . '_' . substr(hash('sha256', $identity . wp_salt()), 0, 24);

        if (wp_using_ext_object_cache()) {
            // The window starts at the first hit; incr keeps the expiry.
            wp_cache_add($key, 0, self::GROUP, $window);

            $count = wp_cache_incr($key, 1, self::GROUP);

            if (false === $count) {
                // The entry was evicted between add and incr: start a new window.
                wp_cache_set($key, 1, self::GROUP, $window);
                $count = 1;
            }

            return (int) $count <= $limit;
        }

        $count = (int) get_transient($key);

        if ($count >= $limit) {
            return false;
        }

        set_transient($key, $count + 1, $window);

        return true;
    }
}
