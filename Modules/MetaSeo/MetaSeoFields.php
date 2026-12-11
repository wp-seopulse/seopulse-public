<?php

/**
 * The fields of the per-post SEO meta (`_seopulse_meta_seo`) and how they are cleaned.
 *
 * One place for three users: the REST controller (`POST /meta-seo/{id}`), the classic box and, since 2.0.0,
 * the post meta registered for the block editor (see `MetaSeoModule::register_meta_seo_entity()`), which
 * lets the editor save the SEO fields together with the post.
 *
 * @package SEOPulse
 * @since   2.0.0
 */

declare(strict_types=1);

namespace SEOPulse\Modules\MetaSeo;

if (!defined('ABSPATH')) {
    exit;
}

final class MetaSeoFields
{
    public const TEXT = [
        'title',
        'author',
        'theme_color',
        'og_title',
        'og_type',
        'og_site_name',
        'twitter_card',
        'twitter_title',
        'twitter_site',
        'twitter_creator',
        'geo_region',
        'geo_placename',
        'geo_position',
    ];

    public const TEXTAREA = ['description', 'og_description', 'twitter_description'];

    public const URL = ['og_url', 'og_image', 'twitter_image', 'canonical'];

    /**
     * Cleans the known fields. A field that is absent stays absent.
     *
     * @param array<string|int, mixed> $data Raw data.
     * @return array<string, mixed>
     */
    public static function sanitize(array $data): array
    {
        $sanitized = [];

        foreach (self::TEXT as $field) {
            if (isset($data[$field])) {
                $sanitized[$field] = sanitize_text_field($data[$field]);
            }
        }

        // Robots: only known directives are stored (see RobotsDirectives).
        if (isset($data['robots']) && is_scalar($data['robots'])) {
            $sanitized['robots'] = RobotsDirectives::normalize((string) $data['robots']);
        }

        foreach (self::TEXTAREA as $field) {
            if (isset($data[$field])) {
                $sanitized[$field] = sanitize_textarea_field($data[$field]);
            }
        }

        foreach (self::URL as $field) {
            if (isset($data[$field])) {
                $sanitized[$field] = esc_url_raw($data[$field]);
            }
        }

        return $sanitized;
    }

    /**
     * Cleans the whole value the editor sends for the registered post meta.
     *
     * The importers store other flat keys in the same array, so a scalar key that is not a known field
     * is kept (as text) and anything else is dropped. An empty `robots` means "follow the template".
     *
     * @param mixed $value Value sent by the editor.
     * @return array<string, mixed>
     */
    public static function sanitize_stored($value): array
    {
        if (!is_array($value)) {
            return [];
        }

        $known = array_merge(self::TEXT, self::TEXTAREA, self::URL, ['robots']);
        $clean = self::sanitize($value);

        foreach ($value as $key => $item) {
            if (!is_string($key) || '' === $key || in_array($key, $known, true) || !is_scalar($item)) {
                continue;
            }

            $clean[sanitize_key($key)] = sanitize_text_field((string) $item);
        }

        if (array_key_exists('robots', $clean) && '' === $clean['robots']) {
            unset($clean['robots']);
        }

        return $clean;
    }

    /**
     * JSON schema of the registered meta (REST `meta` field of the post).
     *
     * @return array<string, mixed>
     */
    public static function schema(): array
    {
        $properties = [];

        foreach (array_merge(self::TEXT, self::TEXTAREA, self::URL, ['robots']) as $field) {
            // Lenient on purpose: a value of another type must not make the whole post fail to save.
            $properties[$field] = ['type' => ['string', 'number', 'boolean', 'null']];
        }

        return [
            'type'                 => 'object',
            'properties'           => $properties,
            'additionalProperties' => true,
        ];
    }
}
