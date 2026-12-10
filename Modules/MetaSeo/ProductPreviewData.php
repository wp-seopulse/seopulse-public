<?php

/**
 * What a search engine can show next to a product: its price, its availability and its rating.
 *
 * Read for the enriched preview of the product SEO box. The values are those saved on the product and
 * are worded by the same code as the `%%woo.…%%` variables, so the preview and the templates agree.
 *
 * @package SEOPulse\Modules\MetaSeo
 * @since 1.9.6
 */

declare(strict_types=1);

namespace SEOPulse\Modules\MetaSeo;

if (!defined('ABSPATH')) {
    exit;
}

use SEOPulse\Modules\MetaSeo\Engine\ContextBag;
use SEOPulse\Modules\MetaSeo\Engine\Providers\WooProvider;

/**
 * ProductPreviewData class
 */
final class ProductPreviewData
{
    /**
     * Data of a product, or null for anything else (and when WooCommerce is not active).
     *
     * Keys: price (text, '' when none), availability (text, '' when unknown), availability_status
     * (WooCommerce code: instock, outofstock, onbackorder), rating (average out of 5, or null while
     * there is no review) and review_count.
     *
     * @return array{price: string, availability: string, availability_status: string, rating: float|null, review_count: int}|null
     */
    public static function forPost(\WP_Post $post): ?array
    {
        if ('product' !== $post->post_type || !class_exists(\WooCommerce::class)) {
            return null;
        }

        $provider = new WooProvider();
        $context  = new ContextBag('singular', $post);

        // Null from the provider means WooCommerce does not know this product.
        $price = $provider->resolve('price_range', $context);
        if (null === $price) {
            return null;
        }

        $count  = max(0, (int) $provider->resolve('review_count', $context));
        $rating = (float) $provider->resolve('rating', $context);

        $data = [
            'price'               => (string) $price,
            'availability'        => (string) $provider->resolve('availability', $context),
            'availability_status' => (string) $provider->resolve('stock_status', $context),
            // Search engines show stars only when there are reviews.
            'rating'              => $count > 0 && $rating > 0 ? round($rating, 1) : null,
            'review_count'        => $count,
        ];

        /**
         * Filters the data of the enriched product preview.
         *
         * @since 1.9.6
         * @param array<string, mixed> $data Keys as listed in ProductPreviewData::forPost().
         * @param \WP_Post             $post The product.
         */
        $filtered = apply_filters('seopulse_product_preview_data', $data, $post);

        return is_array($filtered) ? array_merge($data, array_intersect_key($filtered, $data)) : $data;
    }
}
