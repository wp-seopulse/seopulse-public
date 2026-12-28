<?php

/**
 * Brand, GTIN and MPN fields of the WooCommerce product form, read by the Product schema.
 *
 * The values are stored under the keys the schema already reads (GTIN, MPN) and under
 * `_seopulse_product_brand`, the key SEOPulse Pro's WooCommerce module has always used, so the
 * values a site entered there show up here with nothing to move. The Product schema also reads the
 * two older Pro keys for GTIN and MPN (see LEGACY_GTIN_META and LEGACY_MPN_META).
 *
 * @package SEOPulse
 * @since   2.2.0
 */

declare(strict_types=1);

namespace SEOPulse\Modules\MetaSeo;

if (!defined('ABSPATH')) {
    exit();
}

final class ProductSchemaFields
{
    /** Brand of this product; wins over the brand taxonomies. */
    public const BRAND_META = '_seopulse_product_brand';

    /** GTIN / EAN / UPC override. */
    public const GTIN_META = '_seopulse_product_schema_gtin';

    /** Manufacturer part number override. */
    public const MPN_META = '_seopulse_product_schema_mpn';

    /** Key under which SEOPulse Pro (up to 1.5.5) kept the GTIN: still read, never written. */
    public const LEGACY_GTIN_META = '_seopulse_product_gtin';

    /** Key under which SEOPulse Pro (up to 1.5.5) kept the MPN: still read, never written. */
    public const LEGACY_MPN_META = '_seopulse_product_mpn';

    /**
     * Form field name => meta key.
     *
     * The brand and the legacy field names are kept as they are, so a form posted by an older
     * add-on keeps working.
     *
     * @return array<string, string>
     */
    public static function fields(): array
    {
        return [
            self::BRAND_META => self::BRAND_META,
            self::GTIN_META => self::GTIN_META,
            self::MPN_META => self::MPN_META,
        ];
    }

    public static function hooks(): void
    {
        add_action('woocommerce_product_options_general_product_data', [self::class, 'render']);
        add_action('woocommerce_process_product_meta', [self::class, 'save'], 10, 1);
    }

    /**
     * Prints the three fields at the end of the General tab.
     */
    public static function render(): void
    {
        if (!function_exists('woocommerce_wp_text_input')) {
            return;
        }

        echo '<div class="options_group seopulse-product-schema-fields">';
        echo '<p class="form-field"><strong>' .
            esc_html__('SEOPulse: product data for search engines', 'seopulse') .
            '</strong></p>';

        woocommerce_wp_text_input([
            'id' => self::BRAND_META,
            'label' => __('Brand', 'seopulse'),
            'description' => __(
                'Brand in the Product schema. Leave empty to use the brand taxonomy, then the site name.',
                'seopulse',
            ),
            'desc_tip' => true,
        ]);

        woocommerce_wp_text_input([
            'id' => self::GTIN_META,
            'label' => __('GTIN / EAN / UPC', 'seopulse'),
            'description' => __(
                '8, 12, 13 or 14 digits. Leave empty to use the WooCommerce "GTIN, UPC, EAN or ISBN" field.',
                'seopulse',
            ),
            'desc_tip' => true,
            'value' => self::gtin_to_show((int) get_the_ID()),
        ]);

        woocommerce_wp_text_input([
            'id' => self::MPN_META,
            'label' => __('MPN', 'seopulse'),
            'description' => __('Manufacturer part number.', 'seopulse'),
            'desc_tip' => true,
            'value' => self::mpn_to_show((int) get_the_ID()),
        ]);

        echo '</div>';
    }

    /**
     * Saves the fields posted with the product form.
     *
     * Hooked on woocommerce_process_product_meta: WooCommerce has already verified its nonce.
     * A field that is not in the request is left alone; an empty one removes the value.
     */
    public static function save($post_id): void
    {
        $post_id = (int) $post_id;

        if ($post_id <= 0 || !current_user_can('edit_post', $post_id)) {
            return;
        }

        foreach (self::fields() as $field => $meta_key) {
            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- read-only routing flag, or the nonce is verified by the caller.
            if (!isset($_POST[$field])) {
                // phpcs:ignore WordPress.Security.NonceVerification.Missing
                continue;
            }

            // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
            $value = sanitize_text_field(wp_unslash($_POST[$field]));

            if ($value === '') {
                delete_post_meta($post_id, $meta_key);
            } else {
                update_post_meta($post_id, $meta_key, $value);
            }
        }
    }

    /**
     * GTIN shown in the field: the current key, else the one SEOPulse Pro used. Saving the product
     * then stores it under the current key.
     */
    private static function gtin_to_show(int $post_id): string
    {
        return self::first_value($post_id, [self::GTIN_META, self::LEGACY_GTIN_META]);
    }

    private static function mpn_to_show(int $post_id): string
    {
        return self::first_value($post_id, [self::MPN_META, self::LEGACY_MPN_META]);
    }

    /**
     * @param list<string> $keys
     */
    private static function first_value(int $post_id, array $keys): string
    {
        foreach ($keys as $key) {
            $value = get_post_meta($post_id, $key, true);

            if (is_scalar($value) && trim((string) $value) !== '') {
                return (string) $value;
            }
        }

        return '';
    }
}
