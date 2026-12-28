<?php

/**
 * WooCommerce product checks: product sheet, sales data and content that sets a product page apart.
 *
 * One check, several lines in the list (the way FeaturedImageCheck adds the image size). It does nothing
 * on other post types, and on a site without WooCommerce.
 *
 * Filters:
 * - `seopulse_product_checks_enabled` (bool, $post): false turns all of it off.
 * - `seopulse_product_checks` (list of names, $post): the lines that are checked (see NAMES).
 * - `seopulse_product_check_facts`: see ProductFacts.
 *
 * @package SEOPulse\Modules\Content\Checks
 * @since 1.9.6
 */

declare(strict_types=1);

namespace SEOPulse\Modules\Content\Checks;

if (!defined('ABSPATH')) {
    exit();
}

use SEOPulse\Modules\Content\CheckResult;
use SEOPulse\Modules\Content\ProductFacts;

/**
 * ProductSeoCheck class
 */
final class ProductSeoCheck implements ContentCheck
{
    /** Lines of the check, in the order of the list. */
    public const NAMES = [
        'product_price',
        'product_short_description',
        'product_image_alt',
        'product_category',
        'product_sku',
        'product_gtin',
        'product_gallery',
        'product_attributes',
        'product_reviews',
        'product_upsells',
        'product_stock',
    ];

    /** Points taken off the content score when a line fails. */
    public const PENALTIES = [
        'product_price' => 4,
        'product_short_description' => 3,
        'product_image_alt' => 3,
        'product_category' => 2,
        'product_sku' => 1,
        'product_gtin' => 1,
        'product_gallery' => 1,
        'product_attributes' => 2,
        'product_reviews' => 1,
        'product_upsells' => 1,
        'product_stock' => 0,
    ];

    public function getName(): string
    {
        return 'product_seo';
    }

    public function run(AnalysisContext $context): CheckResult
    {
        $post = $context->post;

        // Not a product (or no WooCommerce): no line at all, the result is left out of the list.
        if ('product' !== $post->post_type || !function_exists('wc_get_product')) {
            return new CheckResult($this->getName(), 'success', '');
        }

        if (!apply_filters('seopulse_product_checks_enabled', true, $post)) {
            return new CheckResult($this->getName(), 'success', '');
        }

        $facts = ProductFacts::forPost($post);
        if (null === $facts) {
            return new CheckResult($this->getName(), 'success', '');
        }

        $enabled = apply_filters('seopulse_product_checks', self::NAMES, $post);
        $enabled = is_array($enabled)
            ? array_values(array_intersect(self::NAMES, array_map('strval', $enabled)))
            : self::NAMES;

        return self::evaluate($facts, $enabled);
    }

    /**
     * Result of the check for the facts of a product.
     *
     * @param array<string, mixed> $facts   See ProductFacts::forPost().
     * @param list<string>         $enabled Lines to check.
     */
    public static function evaluate(array $facts, array $enabled = self::NAMES): CheckResult
    {
        $lines = [];
        $penalty = 0;
        $recommendations = [];
        $failed = 0;

        foreach (self::NAMES as $name) {
            if (!in_array($name, $enabled, true)) {
                continue;
            }

            $line = self::line($name, $facts);
            if (null === $line) {
                continue; // Does not apply to this product.
            }

            $lines[] = [
                'name' => $name,
                'status' => $line['ok'] ? 'success' : 'warning',
                'message' => $line['message'],
            ];

            if (!$line['ok']) {
                ++$failed;
                $penalty += self::PENALTIES[$name];
                $recommendations[] = [
                    'type' => $name,
                    'priority' => $line['priority'],
                    'message' => $line['message'],
                    'action' => $line['action'],
                    'estimated_impact' => self::PENALTIES[$name],
                ];
            }
        }

        if ([] === $lines) {
            return new CheckResult('product_seo', 'success', '');
        }

        if (0 === $failed) {
            return new CheckResult(
                'product_seo',
                'success',
                __('Product details are complete', 'seopulse'),
                0,
                [],
                [],
                ['extra_checks' => $lines],
            );
        }

        return new CheckResult(
            'product_seo',
            'warning',
            sprintf(
                /* translators: %d: number of product details to complete */
                _n('%d product detail to complete', '%d product details to complete', $failed, 'seopulse'),
                $failed,
            ),
            $penalty,
            [],
            $recommendations,
            ['extra_checks' => $lines],
        );
    }

    /**
     * One line of the check, or null when it does not apply to this product.
     *
     * @param array<string, mixed> $f Facts.
     * @return array{ok: bool, message: string, action: string, priority: string}|null
     */
    private static function line(string $name, array $f): ?array
    {
        $type = (string) ($f['type'] ?? '');
        // A variable product keeps its SKU and GTIN on its variations, a grouped one its price on its children.
        $ownData = !in_array($type, ['variable', 'grouped'], true);

        switch ($name) {
            case 'product_price':
                if ('grouped' === $type) {
                    return null;
                }
                return self::make(
                    '' !== (string) ($f['price'] ?? ''),
                    __('Price is set', 'seopulse'),
                    __('No price: the product cannot show an offer in its search result', 'seopulse'),
                    __('Set a price, so the product schema can carry an offer', 'seopulse'),
                    'high',
                );

            case 'product_short_description':
                return self::make(
                    (int) ($f['short_description_words'] ?? 0) > 0,
                    __('Short description is set', 'seopulse'),
                    __('No short description', 'seopulse'),
                    __(
                        'Write a short description: it is read first on the product page and is a good source for the meta description',
                        'seopulse',
                    ),
                    'medium',
                );

            case 'product_image_alt':
                if (empty($f['main_image'])) {
                    return null; // The featured image check already says there is none.
                }
                $missing = (int) ($f['gallery_missing_alt'] ?? 0) + (empty($f['main_image_alt']) ? 1 : 0);
                return self::make(
                    0 === $missing,
                    __('Product images have a text alternative', 'seopulse'),
                    sprintf(
                        /* translators: %d: number of product images without alternative text */
                        _n(
                            '%d product image has no alternative text',
                            '%d product images have no alternative text',
                            $missing,
                            'seopulse',
                        ),
                        $missing,
                    ),
                    __(
                        'Describe each product image in its alternative text, with the product name and what the image shows',
                        'seopulse',
                    ),
                    'medium',
                );

            case 'product_category':
                return self::make(
                    (int) ($f['category_count'] ?? 0) > 0,
                    __('Product is in a category', 'seopulse'),
                    __('Product is only in the default category', 'seopulse'),
                    __(
                        'Put the product in a category that describes it: it gives the page its breadcrumb and a link to its parent',
                        'seopulse',
                    ),
                    'medium',
                );

            case 'product_sku':
                if (!$ownData) {
                    return null;
                }
                return self::make(
                    '' !== (string) ($f['sku'] ?? ''),
                    __('SKU is set', 'seopulse'),
                    __('No SKU', 'seopulse'),
                    __('Add a SKU: search engines use it to tell products apart', 'seopulse'),
                    'low',
                );

            case 'product_gtin':
                if (!$ownData || empty($f['gtin_supported'])) {
                    return null;
                }
                return self::make(
                    '' !== (string) ($f['gtin'] ?? ''),
                    __('GTIN is set', 'seopulse'),
                    __('No GTIN, UPC, EAN or ISBN', 'seopulse'),
                    __(
                        'Add the GTIN, UPC, EAN or ISBN if the product has one: it helps shopping results match your product',
                        'seopulse',
                    ),
                    'low',
                );

            case 'product_gallery':
                return self::make(
                    (int) ($f['gallery_count'] ?? 0) > 0,
                    __('Product has gallery images', 'seopulse'),
                    __('No gallery image', 'seopulse'),
                    __('Add more images of the product, seen from other sides or in use', 'seopulse'),
                    'low',
                );

            case 'product_attributes':
                return self::make(
                    (int) ($f['attributes_count'] ?? 0) > 0,
                    __('Product has attributes', 'seopulse'),
                    __('No attribute', 'seopulse'),
                    __(
                        'Fill in the attributes (material, size, colour…): they add words buyers search for',
                        'seopulse',
                    ),
                    'medium',
                );

            case 'product_reviews':
                return self::make(
                    !empty($f['reviews_allowed']),
                    __('Customer reviews are allowed', 'seopulse'),
                    __('Customer reviews are turned off', 'seopulse'),
                    __(
                        'Allow reviews on the product: they add fresh text and can show stars in search results',
                        'seopulse',
                    ),
                    'low',
                );

            case 'product_upsells':
                return self::make(
                    (int) ($f['upsell_count'] ?? 0) > 0,
                    __('Product has up-sells', 'seopulse'),
                    __('No up-sell', 'seopulse'),
                    __(
                        'Link complementary or better products as up-sells: they are internal links from this page',
                        'seopulse',
                    ),
                    'low',
                );

            case 'product_stock':
                $status = (string) ($f['stock_status'] ?? '');
                if ('' === $status) {
                    return null;
                }
                return self::make(
                    'outofstock' !== $status,
                    __('Product is available', 'seopulse'),
                    __('Product is out of stock: its schema says so', 'seopulse'),
                    __('Keep the page online and say when the product comes back, rather than removing it', 'seopulse'),
                    'low',
                );
        }

        return null;
    }

    /**
     * @return array{ok: bool, message: string, action: string, priority: string}
     */
    private static function make(
        bool $ok,
        string $passMessage,
        string $failMessage,
        string $action,
        string $priority,
    ): array {
        return [
            'ok' => $ok,
            'message' => $ok ? $passMessage : $failMessage,
            'action' => $action,
            'priority' => $priority,
        ];
    }
}
