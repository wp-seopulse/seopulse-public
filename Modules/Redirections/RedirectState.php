<?php

declare(strict_types=1);

namespace SEOPulse\Modules\Redirections;

use SEOPulse\Core\Cache\ObjectCache;

defined('ABSPATH') || exit();

/**
 * Tiny, autoloaded snapshot of the redirect rules, read on every front-end request.
 *
 * Before: each page view ran SHOW TABLES, one or two exact-match queries and a SELECT of every
 * pattern rule, even on sites with no redirect at all (PERF-01).
 * Now: the snapshot lives in an autoloaded option (already in memory with WordPress' alloptions),
 * so a site without rules costs zero SQL queries, and the exact / ignore-case lookups only run
 * when a rule of that kind exists.
 *
 * The snapshot is rebuilt when:
 *  - it is missing or stale (12 h, or 5 min while the table does not exist yet);
 *  - any code path that writes rules calls invalidate().
 * Code that writes to the table without calling invalidate() (third-party add-ons) is picked up
 * at the next expiry; they should call do_action('seopulse_redirects_changed').
 *
 * @since 1.9.5
 */
final class RedirectState
{
    public const OPTION = 'seopulse_redirects_state';

    private const TTL_READY = 43200;
    private const TTL_MISSING = 300;

    /** @var array{t: bool, e: bool, n: bool, p: int, ts: int}|null */
    private static ?array $memo = null;

    public static function tableReady(): bool
    {
        return self::state()['t'];
    }

    /** Whether at least one active exact-match rule exists. */
    public static function hasExact(): bool
    {
        return self::state()['e'];
    }

    /** Whether at least one active exact rule is case-insensitive. */
    public static function hasIgnoreCase(): bool
    {
        return self::state()['n'];
    }

    /** Number of active pattern rules (contains / starts_with / ends_with / regex). */
    public static function patternCount(): int
    {
        return self::state()['p'];
    }

    /** Drops the snapshot and the cached pattern rules; the next read rebuilds them. */
    public static function invalidate(): void
    {
        self::$memo = null;
        delete_option(self::OPTION);
        ObjectCache::flush_group('redirects');

        /**
         * Fires after redirect rules changed (also callable by add-ons that write to the table).
         *
         * @since 1.9.5
         */
        do_action('seopulse_redirects_changed');
    }

    /** Test helper: forget the per-request memo only. */
    public static function resetMemo(): void
    {
        self::$memo = null;
    }

    /**
     * @return array{t: bool, e: bool, n: bool, p: int, ts: int}
     */
    private static function state(): array
    {
        if (self::$memo !== null) {
            return self::$memo;
        }

        $stored = get_option(self::OPTION, false);

        if (self::isFresh($stored)) {
            /** @var array{t: bool, e: bool, n: bool, p: int, ts: int} $stored */
            return self::$memo = $stored;
        }

        return self::$memo = self::rebuild();
    }

    private static function isFresh(mixed $stored): bool
    {
        if (!is_array($stored) || !isset($stored['ts'], $stored['t'], $stored['e'], $stored['n'], $stored['p'])) {
            return false;
        }

        $ttl = !empty($stored['t']) ? self::TTL_READY : self::TTL_MISSING;

        return time() - (int) $stored['ts'] < $ttl;
    }

    /**
     * @return array{t: bool, e: bool, n: bool, p: int, ts: int}
     */
    private static function rebuild(): array
    {
        global $wpdb;

        $table = $wpdb->prefix . 'seopulse_redirects';
        $state = ['t' => false, 'e' => false, 'n' => false, 'p' => 0, 'ts' => time()];

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $state['t'] = (bool) $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table));

        if ($state['t']) {
            // phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            $state['e'] = (bool) $wpdb->get_var(
                $wpdb->prepare("SELECT 1 FROM `{$table}` WHERE match_type = 'exact' AND status = %s LIMIT 1", 'active'),
            );
            $state['n'] =
                $state['e'] &&
                (bool) $wpdb->get_var(
                    $wpdb->prepare(
                        "SELECT 1 FROM `{$table}` WHERE match_type = 'exact' AND ignore_case = 1 AND status = %s LIMIT 1",
                        'active',
                    ),
                );
            $state['p'] = (int) $wpdb->get_var(
                $wpdb->prepare(
                    "SELECT COUNT(*) FROM `{$table}` WHERE match_type IN ('contains','starts_with','ends_with','regex') AND status = %s",
                    'active',
                ),
            );
            // phpcs:enable
        }

        update_option(self::OPTION, $state, true);

        return $state;
    }
}
