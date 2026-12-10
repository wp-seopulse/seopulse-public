<?php

/**
 * What the product checks need to know about a WooCommerce product, as plain values.
 *
 * Reading WooCommerce is kept here, so the checks themselves stay pure and can be tested without it.
 * The values are those SAVED on the product: what is typed in the product data box and not yet saved
 * (price, SKU…) is not seen until the product is updated.
 *
 * @package SEOPulse\Modules\Content
 * @since 1.9.6
 */

declare(strict_types=1);

namespace SEOPulse\Modules\Content;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * ProductFacts class
 */
final class ProductFacts
{
    /**
     * Facts of a product post, or null when WooCommerce cannot give the product.
     *
     * Keys: type, price (string, '' when none), sku, gtin (string, '' when none), gtin_supported (bool),
     * short_description_words, category_count (the default category not counted), main_image (bool),
     * main_image_alt (bool), gallery_count, gallery_missing_alt, reviews_allowed, attributes_count,
     * upsell_count, stock_status.
     *
     * @return array<string, mixed>|null
     */
    public static function forPost(\WP_Post $post): ?array
    {
        if (!function_exists('wc_get_product')) {
            return null;
        }

        $product = wc_get_product($post->ID);
        if (!is_object($product) || !method_exists($product, 'get_type')) {
            return null;
        }

        $mainId    = (int) $product->get_image_id();
        $galleryId = array_values(array_filter(array_map('intval', (array) $product->get_gallery_image_ids())));

        $missingAlt = 0;
        foreach ($galleryId as $id) {
            if (!self::hasAlt($id)) {
                ++$missingAlt;
            }
        }

        $defaultCategory = (int) get_option('default_product_cat', 0);
        $categories      = array_filter(
            array_map('intval', (array) $product->get_category_ids()),
            static fn (int $id): bool => $id !== $defaultCategory
        );

        $gtinSupported = method_exists($product, 'get_global_unique_id');

        $facts = [
            'type'                    => (string) $product->get_type(),
            'price'                   => (string) $product->get_price(),
            'sku'                     => trim((string) $product->get_sku()),
            'gtin'                    => $gtinSupported ? trim((string) $product->get_global_unique_id()) : '',
            'gtin_supported'          => $gtinSupported,
            'short_description_words' => \SEOPulse\Core\Text\Words::count(wp_strip_all_tags((string) $product->get_short_description())),
            'category_count'          => count($categories),
            'main_image'              => $mainId > 0,
            'main_image_alt'          => $mainId > 0 && self::hasAlt($mainId),
            'gallery_count'           => count($galleryId),
            'gallery_missing_alt'     => $missingAlt,
            'reviews_allowed'         => (bool) $product->get_reviews_allowed(),
            'attributes_count'        => count((array) $product->get_attributes()),
            'upsell_count'            => count((array) $product->get_upsell_ids()),
            'stock_status'            => (string) $product->get_stock_status(),
        ];

        /**
         * Filters what the product checks know about a product, for data kept outside WooCommerce's own
         * fields (a GTIN or a brand from another plugin, for example).
         *
         * @since 1.9.6
         * @param array<string, mixed> $facts Keys as listed in ProductFacts::forPost().
         * @param \WP_Post             $post  The product.
         */
        $filtered = apply_filters('seopulse_product_check_facts', $facts, $post);

        return is_array($filtered) ? array_merge($facts, $filtered) : $facts;
    }

    private static function hasAlt(int $attachmentId): bool
    {
        return trim((string) get_post_meta($attachmentId, '_wp_attachment_image_alt', true)) !== '';
    }
}
