<?php

/**
 * Open Graph product data of a WooCommerce product page: price, currency and availability.
 *
 * Printed as `product:price:amount`, `product:price:currency` and `product:availability` by the HTML
 * <head> and the headless payload (both read it from HeadModel). The price is the one the visitor sees;
 * a variable product gives its lowest price.
 *
 * @package SEOPulse\Modules\MetaSeo\Head
 * @since 1.9.6
 */

declare(strict_types=1);

namespace SEOPulse\Modules\MetaSeo\Head;

if (!defined('ABSPATH')) {
    exit();
}

/**
 * ProductOpenGraph class
 */
final class ProductOpenGraph
{
    /** Availability words of the Open Graph product vocabulary, by WooCommerce stock status. */
    private const AVAILABILITY = [
        'instock' => 'in stock',
        'outofstock' => 'out of stock',
        'onbackorder' => 'available for order',
    ];

    /**
     * Data of a product page, or null for anything else.
     *
     * @param \WP_Post|null $post    The queried post.
     * @param string        $ogType  The Open Graph type of the page: only "product" gets the tags.
     * @return array{price_amount: string|null, price_currency: string|null, availability: string|null}|null
     */
    public static function forPost(?\WP_Post $post, string $ogType): ?array
    {
        if (
            !($post instanceof \WP_Post) ||
            'product' !== $post->post_type ||
            'product' !== $ogType ||
            !function_exists('wc_get_product')
        ) {
            return null;
        }

        $product = wc_get_product($post->ID);

        if (!is_object($product)) {
            return null;
        }

        $price = self::price($product, $post->ID);

        $status = method_exists($product, 'get_stock_status') ? (string) $product->get_stock_status() : '';

        $data = [
            'price_amount' => $price > 0 ? number_format($price, 2, '.', '') : null,
            'price_currency' =>
                $price > 0 && function_exists('get_woocommerce_currency') ? (string) get_woocommerce_currency() : null,
            'availability' => self::AVAILABILITY[$status] ?? null,
        ];

        /**
         * Filters the Open Graph product data (null or empty values are not printed).
         *
         * @since 1.9.6
         * @param array<string, string|null> $data    Keys price_amount, price_currency, availability.
         * @param \WP_Post                   $post    The product.
         */
        $filtered = apply_filters('seopulse_product_og_data', $data, $post);

        if (is_array($filtered)) {
            foreach (array_keys($data) as $key) {
                if (array_key_exists($key, $filtered)) {
                    $value = $filtered[$key];
                    $data[$key] = is_scalar($value) && '' !== trim((string) $value) ? trim((string) $value) : null;
                }
            }
        }

        return array_filter($data, static fn($value): bool => null !== $value) === [] ? null : $data;
    }

    /**
     * The displayed price; the schema price set in the product box wins, as in the Product schema.
     */
    private static function price(object $product, int $post_id): float
    {
        $override = get_post_meta($post_id, '_seopulse_product_schema_price_override', true);

        if (!empty($override)) {
            return (float) $override;
        }

        $is_variable = method_exists($product, 'is_type') && $product->is_type('variable');

        if ($is_variable && method_exists($product, 'get_variation_prices')) {
            $prices = $product->get_variation_prices(true);
            $prices = array_filter(
                array_map('floatval', (array) ($prices['price'] ?? [])),
                static fn(float $p): bool => $p > 0,
            );

            return [] === $prices ? 0.0 : min($prices);
        }

        if (function_exists('wc_get_price_to_display')) {
            return (float) wc_get_price_to_display($product);
        }

        return method_exists($product, 'get_price') ? (float) $product->get_price() : 0.0;
    }
}
