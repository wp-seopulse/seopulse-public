<?php

/**
 * WooCommerce variable provider (woo.*).
 *
 * @package SEOPulse\Modules\MetaSeo\Engine\Providers
 * @since 1.0.0
 */

declare(strict_types=1);

namespace SEOPulse\Modules\MetaSeo\Engine\Providers;

if (!defined('ABSPATH')) {
    exit();
}

use SEOPulse\Modules\MetaSeo\Engine\ContextBag;
use SEOPulse\Modules\MetaSeo\Engine\VariableDefinition;
use SEOPulse\Modules\MetaSeo\Engine\VariableProviderInterface;

/**
 * WooProvider — resolves woo.* variables.
 *
 * Only registered when WooCommerce is active.
 */
final class WooProvider implements VariableProviderInterface
{
    private const VARIABLES = [
        'price',
        'sale_price',
        'regular_price',
        'currency',
        'sku',
        'stock_status',
        'stock_qty',
        'rating',
        'review_count',
        'brand',
        'weight',
        'dimensions',
        'category',
        'short_desc',
        'shop_name',
        'shop_url',
        // 1.9.6
        'price_formatted',
        'price_range',
        'discount_percent',
        'sale_end',
        'availability',
        'categories',
        'tags',
        'gtin',
        'type',
        'variation_count',
        // 2.2.0
        'currency_code',
        'availability_url',
    ];

    /** Prefix of the variables that give a product attribute: attribute_color, attribute_pa_size… */
    private const ATTRIBUTE_PREFIX = 'attribute_';

    public function supports(string $variable): bool
    {
        return in_array($variable, self::VARIABLES, true) || null !== self::attributeSlug($variable);
    }

    /**
     * Slug of the attribute asked by `attribute_<slug>`, or null when the name is not that form.
     */
    private static function attributeSlug(string $variable): ?string
    {
        if (!str_starts_with($variable, self::ATTRIBUTE_PREFIX)) {
            return null;
        }

        $slug = substr($variable, strlen(self::ATTRIBUTE_PREFIX));

        return 1 === preg_match('/^[a-z0-9_\-]+$/i', $slug) ? $slug : null;
    }

    public function resolve(string $variable, ContextBag $context): ?string
    {
        // Product-level variables
        $product = $this->getProduct($context);

        $slug = self::attributeSlug($variable);
        if (null !== $slug) {
            return $product && method_exists($product, 'get_attribute')
                ? (string) $product->get_attribute($slug)
                : null;
        }

        return match ($variable) {
            'price' => $product ? (string) $product->get_price() : null,
            'sale_price' => $product ? (string) $product->get_sale_price() : null,
            'regular_price' => $product ? (string) $product->get_regular_price() : null,
            // WooCommerce gives the symbol as an HTML entity ("&euro;"), which JSON-LD would print as is.
            'currency' => function_exists('get_woocommerce_currency_symbol')
                ? $this->decode((string) get_woocommerce_currency_symbol())
                : '$',
            'currency_code' => function_exists('get_woocommerce_currency') ? (string) get_woocommerce_currency() : null,
            'availability_url' => $product ? $this->getAvailabilityUrl($product) : null,
            'sku' => $product ? $product->get_sku() : null,
            'stock_status' => $product ? $product->get_stock_status() : null,
            'stock_qty' => $product ? (string) ($product->get_stock_quantity() ?? '') : null,
            // Nothing without a review: a rating of 0 is not a rating, and structured data rejects it.
            'rating' => $product
                ? ((int) $product->get_review_count() > 0
                    ? (string) $product->get_average_rating()
                    : '')
                : null,
            'review_count' => $product
                ? ((int) $product->get_review_count() > 0
                    ? (string) $product->get_review_count()
                    : '')
                : null,
            'brand' => $this->getBrand($product),
            'weight' => $product ? (string) $product->get_weight() : null,
            'dimensions' => $product ? $this->getDimensions($product) : null,
            'category' => $product ? $this->getProductCategory($product) : null,
            'short_desc' => $product ? wp_strip_all_tags($product->get_short_description()) : null,
            'shop_name' => get_bloginfo('name'),
            'shop_url' => function_exists('wc_get_page_permalink')
                ? (string) wc_get_page_permalink('shop')
                : home_url('/shop/'),
            'price_formatted' => $product ? $this->formatPrice($this->displayPrice($product)) : null,
            'price_range' => $product ? $this->getPriceRange($product) : null,
            'discount_percent' => $product ? $this->getDiscountPercent($product) : null,
            'sale_end' => $product ? $this->getSaleEnd($product) : null,
            'availability' => $product ? $this->getAvailability($product) : null,
            'categories' => $product ? $this->getTermNames($product, 'product_cat', true) : null,
            'tags' => $product ? $this->getTermNames($product, 'product_tag', false) : null,
            'gtin' => $product ? $this->getGtin($product) : null,
            'type' => $product ? (string) $product->get_type() : null,
            'variation_count' => $product ? $this->getVariationCount($product) : null,
            default => null,
        };
    }

    public function getDefinitions(): array
    {
        return [
            new VariableDefinition('price', __('Product price', 'seopulse'), '29.99', 'woocommerce'),
            new VariableDefinition('sale_price', __('Product sale price', 'seopulse'), '19.99', 'woocommerce'),
            new VariableDefinition('regular_price', __('Product regular price', 'seopulse'), '29.99', 'woocommerce'),
            new VariableDefinition('currency', __('Currency symbol', 'seopulse'), '€', 'woocommerce'),
            new VariableDefinition('sku', __('Product SKU', 'seopulse'), 'WC-PRD-001', 'woocommerce'),
            new VariableDefinition('stock_status', __('Stock status', 'seopulse'), 'instock', 'woocommerce'),
            new VariableDefinition('stock_qty', __('Stock quantity', 'seopulse'), '42', 'woocommerce'),
            new VariableDefinition('rating', __('Average rating', 'seopulse'), '4.5', 'woocommerce'),
            new VariableDefinition('review_count', __('Number of reviews', 'seopulse'), '18', 'woocommerce'),
            new VariableDefinition('brand', __('Product brand', 'seopulse'), 'Acme', 'woocommerce'),
            new VariableDefinition('weight', __('Product weight', 'seopulse'), '0.5', 'woocommerce'),
            new VariableDefinition('dimensions', __('Product dimensions', 'seopulse'), '10 × 5 × 3 cm', 'woocommerce'),
            new VariableDefinition('category', __('Primary product category', 'seopulse'), 'Clothing', 'woocommerce'),
            new VariableDefinition(
                'short_desc',
                __('Product short description', 'seopulse'),
                'A great product…',
                'woocommerce',
            ),
            new VariableDefinition('shop_name', __('Shop name', 'seopulse'), 'My Store', 'woocommerce'),
            new VariableDefinition(
                'shop_url',
                __('Shop page URL', 'seopulse'),
                'https://example.com/shop/',
                'woocommerce',
            ),
            new VariableDefinition(
                'price_formatted',
                __('Product price with the currency, as the shop shows it', 'seopulse'),
                '€29.99',
                'woocommerce',
            ),
            new VariableDefinition(
                'price_range',
                __('Price of a variable product, from the lowest to the highest', 'seopulse'),
                '€19.99 – €39.99',
                'woocommerce',
            ),
            new VariableDefinition(
                'discount_percent',
                __('Discount of a product on sale, in percent', 'seopulse'),
                '25',
                'woocommerce',
            ),
            new VariableDefinition('sale_end', __('Date the sale ends', 'seopulse'), '31 December 2026', 'woocommerce'),
            new VariableDefinition(
                'availability',
                __('Availability in words (In stock, Out of stock…)', 'seopulse'),
                'In stock',
                'woocommerce',
            ),
            new VariableDefinition(
                'categories',
                __('All product categories, the main one first', 'seopulse'),
                'Clothing, Shirts',
                'woocommerce',
            ),
            new VariableDefinition('tags', __('Product tags', 'seopulse'), 'cotton, summer', 'woocommerce'),
            new VariableDefinition(
                'gtin',
                __('Product GTIN, UPC, EAN or ISBN', 'seopulse'),
                '3760000000017',
                'woocommerce',
            ),
            new VariableDefinition(
                'type',
                __('Product type (simple, variable…)', 'seopulse'),
                'variable',
                'woocommerce',
            ),
            new VariableDefinition(
                'variation_count',
                __('Number of variations of a variable product', 'seopulse'),
                '6',
                'woocommerce',
            ),
            new VariableDefinition(
                'currency_code',
                __('Currency code (ISO 4217), for priceCurrency', 'seopulse'),
                'EUR',
                'woocommerce',
            ),
            new VariableDefinition(
                'availability_url',
                __('Availability as a schema.org URL, for availability', 'seopulse'),
                'https://schema.org/InStock',
                'woocommerce',
            ),
            new VariableDefinition(
                'attribute_color',
                __('Value of a product attribute. Replace "color" by the slug of the attribute', 'seopulse'),
                'Blue',
                'woocommerce',
            ),
        ];
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    private function getProduct(ContextBag $context): ?object
    {
        $post = $context->getPost();

        if ($post === null || $post->post_type !== 'product') {
            return null;
        }

        if (!function_exists('wc_get_product')) {
            return null;
        }

        $product = wc_get_product($post->ID);

        // A product is what has the WC_Product getters: variations and any product class of a plugin qualify.
        return is_object($product) && method_exists($product, 'get_id') ? $product : null;
    }

    private function getBrand(?object $product = null): ?string
    {
        if ($product === null) {
            return null;
        }

        // Try common brand taxonomy/attribute names
        foreach (['pa_brand', 'brand', 'product_brand'] as $taxonomy) {
            $terms = get_the_terms($product->get_id(), $taxonomy);

            if (is_array($terms) && !empty($terms)) {
                return $this->decode((string) $terms[0]->name);
            }
        }

        return null;
    }

    private function getDimensions(object $product): string
    {
        $length = $product->get_length();
        $width = $product->get_width();
        $height = $product->get_height();

        if ($length || $width || $height) {
            $unit = function_exists('get_option') ? get_option('woocommerce_dimension_unit', 'cm') : 'cm';

            return trim("$length × $width × $height $unit");
        }

        return '';
    }

    /**
     * The main category of the product: the one chosen as such, else the first.
     */
    private function getProductCategory(object $product): string
    {
        $terms = $this->getTerms($product, 'product_cat');
        if ([] === $terms) {
            return '';
        }

        $primary = \SEOPulse\Modules\MetaSeo\PrimaryCategory::resolve($terms, (int) $product->get_id());

        return $this->decode((string) (null !== $primary ? $primary->name : $terms[0]->name));
    }

    /**
     * @return list<\WP_Term>
     */
    private function getTerms(object $product, string $taxonomy): array
    {
        $terms = get_the_terms($product->get_id(), $taxonomy);

        return is_array($terms) ? array_values($terms) : [];
    }

    /**
     * Names of the terms of a taxonomy, joined. The main category goes first when asked.
     */
    private function getTermNames(object $product, string $taxonomy, bool $primaryFirst): string
    {
        $terms = $this->getTerms($product, $taxonomy);

        if ($primaryFirst && count($terms) > 1) {
            $primary = \SEOPulse\Modules\MetaSeo\PrimaryCategory::resolve($terms, (int) $product->get_id());
            if (null !== $primary) {
                usort(
                    $terms,
                    static fn($a, $b): int => (int) ((int) $b->term_id === (int) $primary->term_id) <=>
                        (int) ((int) $a->term_id === (int) $primary->term_id),
                );
            }
        }

        return implode(', ', array_map(fn($term): string => $this->decode((string) $term->name), $terms));
    }

    /**
     * The price a visitor sees: with or without tax as the shop displays it (the stored price can be the other one).
     * Empty when the product has no price.
     */
    private function displayPrice(object $product): string
    {
        $price = (string) $product->get_price();

        if ('' === $price || !function_exists('wc_get_price_to_display')) {
            return $price;
        }

        return (string) wc_get_price_to_display($product);
    }

    /**
     * A price as the shop writes it ("€29.99"), without markup. Empty when there is no price.
     */
    private function formatPrice(string $price): string
    {
        if ('' === $price || !is_numeric($price)) {
            return '';
        }

        if (!function_exists('wc_price')) {
            return $price;
        }

        $text = html_entity_decode(wp_strip_all_tags((string) wc_price((float) $price)), ENT_QUOTES, 'UTF-8');

        return trim(str_replace("\xc2\xa0", ' ', $text));
    }

    /**
     * "from – to" for a variable product whose variations differ in price, else the price.
     */
    private function getPriceRange(object $product): string
    {
        if (
            method_exists($product, 'is_type') &&
            $product->is_type('variable') &&
            method_exists($product, 'get_variation_prices')
        ) {
            $prices = (array) ($product->get_variation_prices(true)['price'] ?? []);
            $prices = array_filter(array_map('floatval', $prices), static fn(float $p): bool => $p >= 0);

            if ([] !== $prices) {
                $min = (string) min($prices);
                $max = (string) max($prices);

                return $min === $max
                    ? $this->formatPrice($min)
                    : $this->formatPrice($min) . ' – ' . $this->formatPrice($max);
            }
        }

        return $this->formatPrice($this->displayPrice($product));
    }

    /**
     * Percentage taken off the regular price, for a product on sale. Empty otherwise.
     */
    private function getDiscountPercent(object $product): string
    {
        if (!$product->is_on_sale()) {
            return '';
        }

        $regular = (float) $product->get_regular_price();
        $sale = (string) $product->get_sale_price();

        if ($regular <= 0 || '' === $sale || (float) $sale >= $regular) {
            return '';
        }

        return (string) (int) round((($regular - (float) $sale) / $regular) * 100);
    }

    /**
     * Date the sale ends, in the format of the site. Empty when the product is not on sale or the sale has no end.
     */
    private function getSaleEnd(object $product): string
    {
        if (!$product->is_on_sale() || !method_exists($product, 'get_date_on_sale_to')) {
            return '';
        }

        $date = $product->get_date_on_sale_to();
        if (!is_object($date)) {
            return '';
        }

        if (function_exists('wc_format_datetime')) {
            return (string) wc_format_datetime($date);
        }

        return $date->format('Y-m-d');
    }

    private function decode(string $text): string
    {
        // Tags are removed after decoding, so an escaped tag cannot come back.
        return wp_strip_all_tags(html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    /**
     * The GTIN of the product: WooCommerce's own field (9.2+), else the override of SEOPulse's product box.
     */
    private function getGtin(object $product): ?string
    {
        $native = method_exists($product, 'get_global_unique_id')
            ? trim((string) $product->get_global_unique_id())
            : '';
        if ('' !== $native) {
            return $native;
        }

        if (function_exists('get_post_meta')) {
            foreach (['_seopulse_product_schema_gtin', '_seopulse_product_gtin'] as $key) {
                $value = get_post_meta((int) $product->get_id(), $key, true);
                if (is_scalar($value) && '' !== trim((string) $value)) {
                    return trim((string) $value);
                }
            }
        }

        return method_exists($product, 'get_global_unique_id') ? '' : null;
    }

    /**
     * Stock status as the schema.org URL that `availability` expects.
     */
    private function getAvailabilityUrl(object $product): string
    {
        $map = ['instock' => 'InStock', 'outofstock' => 'OutOfStock', 'onbackorder' => 'BackOrder'];
        $status = (string) $product->get_stock_status();

        return isset($map[$status]) ? 'https://schema.org/' . $map[$status] : '';
    }

    /**
     * Stock status in words, as WooCommerce names it (so it follows the shop language).
     */
    private function getAvailability(object $product): string
    {
        $status = (string) $product->get_stock_status();

        if (function_exists('wc_get_product_stock_status_options')) {
            $options = (array) wc_get_product_stock_status_options();
            if (isset($options[$status])) {
                return (string) $options[$status];
            }
        }

        return [
            'instock' => __('In stock', 'seopulse'),
            'outofstock' => __('Out of stock', 'seopulse'),
            'onbackorder' => __('On backorder', 'seopulse'),
        ][$status] ?? $status;
    }

    private function getVariationCount(object $product): string
    {
        if (
            !method_exists($product, 'is_type') ||
            !$product->is_type('variable') ||
            !method_exists($product, 'get_children')
        ) {
            return '';
        }

        return (string) count((array) $product->get_children());
    }
}
