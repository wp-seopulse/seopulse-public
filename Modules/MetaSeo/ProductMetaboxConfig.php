<?php

/**
 * Configuration of the WooCommerce product SEO box, and its extension points.
 *
 * Three filters let an add-on or a theme adapt the box without touching the plugin:
 *  - `seopulse_product_metabox_enabled` (bool $enabled, WP_Post $post): show the box or not.
 *  - `seopulse_product_metabox_tabs` (string[] $tabs, WP_Post $post): which of the built-in tabs
 *    (`seo`, `social`, `advanced`, `score`) are shown, and in what order.
 *  - `seopulse_product_metabox_data` (array $data, WP_Post $post): the data handed to the box's script
 *    as `window.seopulseProductMetabox`, for an add-on's own script.
 *
 * @package SEOPulse
 * @since   1.9.6
 */

declare(strict_types=1);

namespace SEOPulse\Modules\MetaSeo;

use WP_Post;

if (!defined('ABSPATH')) {
    exit();
}

final class ProductMetaboxConfig
{
    /** Built-in tabs, in their default order. */
    public const TABS = ['seo', 'social', 'advanced', 'score'];

    /**
     * Whether the box is shown for this product.
     *
     * @param WP_Post $post Product being edited.
     */
    public static function is_enabled(WP_Post $post): bool
    {
        /**
         * Filters whether the SEOPulse box is shown on the product edit screen.
         *
         * Returning false removes the box and stops its script and styles from loading.
         *
         * @since 1.9.6
         * @param bool    $enabled Whether the box is shown. Default true.
         * @param WP_Post $post    Product being edited.
         */
        return (bool) apply_filters('seopulse_product_metabox_enabled', true, $post);
    }

    /**
     * Tabs to show, in order.
     *
     * Anything that is not a built-in tab, and any repeat, is dropped. An empty or invalid
     * result goes back to the default tabs: to hide the whole box, use the "enabled" filter.
     *
     * @param WP_Post $post Product being edited.
     * @return string[]
     */
    public static function tabs(WP_Post $post): array
    {
        /**
         * Filters the built-in tabs of the product SEO box.
         *
         * @since 1.9.6
         * @param string[] $tabs Tab keys: `seo`, `social`, `advanced`, `score`. Default: all, in that order.
         * @param WP_Post  $post Product being edited.
         */
        $tabs = self::sanitize_tabs(apply_filters('seopulse_product_metabox_tabs', self::TABS, $post));

        // A role blocked from the content analysis has no Score tab (and nothing runs the analysis).
        if (!\SEOPulse\Core\Security\EditorAccess::can(\SEOPulse\Core\Security\EditorAccess::ANALYSIS)) {
            $tabs = array_values(array_diff($tabs, ['score']));
        }

        return [] === $tabs ? ['seo'] : $tabs;
    }

    /**
     * Data handed to the box's script as `window.seopulseProductMetabox`.
     *
     * @param WP_Post $post Product being edited.
     * @return array<string, mixed>
     */
    public static function data(WP_Post $post): array
    {
        $data = ['tabs' => self::tabs($post)];

        /**
         * Filters the data of the product SEO box script.
         *
         * Add keys for an add-on's own script. The `tabs` key is checked again afterwards.
         *
         * @since 1.9.6
         * @param array<string, mixed> $data Data, with the `tabs` key.
         * @param WP_Post              $post Product being edited.
         */
        $filtered = apply_filters('seopulse_product_metabox_data', $data, $post);

        if (!is_array($filtered)) {
            $filtered = $data;
        }

        $filtered['tabs'] = self::sanitize_tabs($filtered['tabs'] ?? null);

        return $filtered;
    }

    /**
     * Keeps the built-in tab keys, in the order given, without repeats.
     *
     * @param mixed $tabs Value returned by a filter.
     * @return string[]
     */
    public static function sanitize_tabs($tabs): array
    {
        if (!is_array($tabs)) {
            return self::TABS;
        }

        $clean = [];
        foreach ($tabs as $tab) {
            if (is_string($tab) && in_array($tab, self::TABS, true) && !in_array($tab, $clean, true)) {
                $clean[] = $tab;
            }
        }

        return $clean === [] ? self::TABS : $clean;
    }

    /**
     * Inline script that defines `window.seopulseProductMetabox`.
     *
     * The JSON is encoded so that it cannot close the script tag.
     *
     * @param WP_Post $post Product being edited.
     */
    public static function inline_script(WP_Post $post): string
    {
        $json = wp_json_encode(self::data($post), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);

        return 'window.seopulseProductMetabox = ' .
            (is_string($json) ? $json : '{"tabs":["seo","social","advanced","score"]}') .
            ';';
    }
}
