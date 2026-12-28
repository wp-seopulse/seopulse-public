<?php

/**
 * Purges the page caches when the Analytics settings change
 *
 * @package SEOPulse\Core
 * @since 2.2.1
 */

declare(strict_types=1);

namespace SEOPulse\Core;

if (!defined('ABSPATH')) {
    exit();
}

use SEOPulse\Core\Constants\Options;
use SEOPulse\Core\Contracts\ExecuteHooks;

/**
 * PageCachePurger class
 *
 * A cached page keeps the trackers and the banner configuration of the moment it was built.
 * Only the caches listed here can be reached: a CDN or a server cache has to be cleared by
 * the site owner, or hooked on `seopulse_purge_page_cache`.
 */
final class PageCachePurger implements ExecuteHooks
{
    /** Caches with a public purge function. */
    private const FUNCTIONS = [
        'WP Rocket' => 'rocket_clean_domain',
        'W3 Total Cache' => 'w3tc_flush_all',
        'WP Super Cache' => 'wp_cache_clear_cache',
        'WP Fastest Cache' => 'wpfc_clear_all_cache',
        'SiteGround Optimizer' => 'sg_cachepress_purge_cache',
    ];

    /** Caches purged through an action: constant that shows the plugin is active, action. */
    private const ACTIONS = [
        'LiteSpeed Cache' => ['LSCWP_V', 'litespeed_purge_all'],
        'Cache Enabler' => ['CACHE_ENABLER_VERSION', 'cache_enabler_clear_complete_cache'],
        'Breeze' => ['BREEZE_VERSION', 'breeze_clear_all_cache'],
        'Hummingbird' => ['WPHB_VERSION', 'wphb_clear_page_cache'],
    ];

    /** @var list<string>|null Caches purged by this request, null before the purge. */
    private static ?array $purged = null;

    public function hooks(): void
    {
        add_action('update_option_' . Options::ANALYTICS, [self::class, 'purge'], 10, 0);
        add_action('add_option_' . Options::ANALYTICS, [self::class, 'purge'], 10, 0);
    }

    /**
     * Purge every cache that can be reached, once per request.
     */
    public static function purge(): void
    {
        if (self::$purged !== null) {
            return;
        }

        self::$purged = [];

        foreach (self::FUNCTIONS as $name => $function) {
            if (function_exists($function)) {
                self::attempt($name, static function () use ($function): void {
                    $function();
                });
            }
        }

        foreach (self::ACTIONS as $name => [$constant, $action]) {
            if (defined($constant)) {
                self::attempt($name, static function () use ($action): void {
                    do_action($action);
                });
            }
        }

        /**
         * Fires when the pages of the site must be rebuilt, for caches SEOPulse does not know.
         *
         * @since 2.2.1
         */
        do_action('seopulse_purge_page_cache');
    }

    /**
     * @return list<string> Names of the caches purged by this request.
     */
    public static function purged(): array
    {
        return self::$purged ?? [];
    }

    /** A failing third-party cache must not break the save. */
    private static function attempt(string $name, callable $purge): void
    {
        try {
            $purge();
            self::$purged[] = $name;
        } catch (\Throwable $error) {
            return;
        }
    }
}
