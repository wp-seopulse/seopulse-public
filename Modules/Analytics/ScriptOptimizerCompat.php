<?php

/**
 * Keeps the consent scripts out of the reach of JavaScript optimizers
 *
 * @package SEOPulse\Modules\Analytics
 * @since 2.2.1
 */

declare(strict_types=1);

namespace SEOPulse\Modules\Analytics;

if (!defined('ABSPATH')) {
    exit();
}

use SEOPulse\Core\Contracts\ExecuteHooksFrontend;

/**
 * The banner script and the Consent Mode defaults must run early and in this order. Optimizers that
 * delay, combine or defer JavaScript would show the banner late or let a Google tag run first.
 */
final class ScriptOptimizerCompat implements ExecuteHooksFrontend
{
    /**
     * Attributes read by Cloudflare Rocket Loader, LiteSpeed Cache and Autoptimize.
     */
    public const ATTRIBUTES = [
        'data-cfasync' => 'false',
        'data-no-optimize' => '1',
        'data-no-defer' => '1',
        'data-noptimize' => '1',
    ];

    /** Found in the address of the script file, its inline data and the Consent Mode defaults. */
    private const PATTERNS = ['seopulse-consent', 'seopulseConsent', "gtag('consent'"];

    /** Exclusion filters that take a list of fragments of addresses or of inline code. */
    private const FRAGMENT_FILTERS = [
        // WP Rocket.
        'rocket_exclude_js',
        'rocket_exclude_defer_js',
        'rocket_delay_js_exclusions',
        'rocket_excluded_inline_js_content',
        // LiteSpeed Cache.
        'litespeed_optimize_js_excludes',
        'litespeed_optm_js_defer_exc',
        // Perfmatters.
        'perfmatters_delay_js_exclusions',
        // SiteGround Speed Optimizer, inline code.
        'sgo_javascript_combine_excluded_inline_content',
    ];

    /** SiteGround Speed Optimizer takes script handles. */
    private const HANDLE_FILTERS = ['sgo_javascript_combine_exclude', 'sgo_js_minify_exclude', 'sgo_js_async_exclude'];

    public function hooks(): void
    {
        add_filter('wp_script_attributes', [self::class, 'attributes']);
        add_filter('wp_inline_script_attributes', [self::class, 'attributes']);

        foreach (self::FRAGMENT_FILTERS as $filter) {
            add_filter($filter, [self::class, 'fragments']);
        }

        foreach (self::HANDLE_FILTERS as $filter) {
            add_filter($filter, [self::class, 'handles']);
        }

        add_filter('autoptimize_filter_js_exclude', [self::class, 'autoptimize']);
    }

    /**
     * @param mixed $attributes
     * @return mixed
     */
    public static function attributes($attributes)
    {
        // The id is "<handle>-js", "<handle>-js-extra", "<handle>-js-before" or "<handle>-js-after".
        if (is_array($attributes) && preg_match('/^seopulse-consent-js(-|$)/', (string) ($attributes['id'] ?? '')) === 1) {
            return $attributes + self::ATTRIBUTES;
        }

        return $attributes;
    }

    /**
     * @param mixed $list
     * @return mixed
     */
    public static function fragments($list)
    {
        return is_array($list) ? array_merge($list, self::PATTERNS) : $list;
    }

    /**
     * @param mixed $list
     * @return mixed
     */
    public static function handles($list)
    {
        return is_array($list) ? array_merge($list, ['seopulse-consent']) : $list;
    }

    /**
     * Autoptimize keeps its exclusions in a comma separated string.
     *
     * @param mixed $list
     * @return mixed
     */
    public static function autoptimize($list)
    {
        return is_string($list) ? trim($list . ', ' . implode(', ', self::PATTERNS), ', ') : $list;
    }
}
