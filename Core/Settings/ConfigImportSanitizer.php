<?php

/**
 * Cleans what a configuration file brings in, module by module, before it reaches the options.
 *
 * - local_seo goes through the Local SEO validator, which keeps only the fields it knows.
 * - modules_enabled is reduced to booleans.
 * - sitemap goes through the sitemap module's own sanitizer, merged with the stored values.
 * - Every other module is cleaned by type: scalars are kept, strings lose their tags (but not
 *   their %%variables%%), address fields become URLs, depth and size are bounded.
 * - A few fields have a strict shape (tag manager ids, X account, entity type).
 *
 * @package SEOPulse\Core\Settings
 * @since 2.1.0
 */

declare(strict_types=1);

namespace SEOPulse\Core\Settings;

if (!defined('ABSPATH')) {
    exit;
}

use SEOPulse\Core\AnalyticsSettingsGuard;
use SEOPulse\Core\Constants\Options;
use SEOPulse\Modules\LocalSeo\LocalSeoValidator;
use SEOPulse\Modules\Sitemap\SitemapSettings;

final class ConfigImportSanitizer
{
    public const MAX_DEPTH = 6;

    public const MAX_ITEMS = 500;

    public const MAX_CODE_BYTES = 200000;

    /** Keys whose value is an address. */
    private const URL_KEY = '/(?:^|_)(?:url|image|logo|canonical|href|link)$/i';

    /**
     * @param string               $module Module key of the file (general, local_seo…).
     * @param array<string, mixed> $data   Raw data of the module.
     * @return array{data: array<string, mixed>, ignored: list<string>} Clean data and the top-level keys that were dropped.
     */
    public static function sanitize(string $module, array $data): array
    {
        $clean = match ($module) {
            'local_seo'       => LocalSeoValidator::sanitize_settings($data),
            'modules_enabled' => self::booleans($data),
            'sitemap'         => self::sitemap($data),
            default           => self::strict($module, self::generic($data, 0)),
        };

        if ('analytics' === $module) {
            $clean = self::custom_code($clean, $data);
        }

        $aliases = 'local_seo' === $module ? ['type', '@type', '@context'] : [];
        $ignored = [];

        // The sitemap result also carries stored keys the file did not mention: judge the file against what it set.
        $kept = 'sitemap' === $module ? self::sitemap_checked($data) : $clean;

        foreach (array_keys($data) as $key) {
            // A key that only lost odd characters is kept under its cleaned name, not dropped.
            $slug = is_int($key) || 'local_seo' === $module ? $key : self::key($key);

            if (!array_key_exists($slug, $kept) && !in_array($key, $aliases, true)) {
                $ignored[] = $module . '.' . $key;
            }
        }

        return ['data' => $clean, 'ignored' => $ignored];
    }

    /**
     * The custom code fields hold JavaScript and HTML: cleaning them as text cuts `if(a<b)`.
     * They are kept as written for a user allowed to post unfiltered HTML (or WP-CLI without a
     * user), and dropped for anyone else, so that the stored code stays.
     *
     * @param array<string|int, mixed> $clean
     * @param array<string, mixed>     $data
     * @return array<string|int, mixed>
     */
    private static function custom_code(array $clean, array $data): array
    {
        $allowed = !is_user_logged_in() || current_user_can('unfiltered_html');

        foreach ([...AnalyticsSettingsGuard::CODE_KEYS, 'ga4_custom_head_code', 'ga4_custom_footer_code'] as $key) {
            unset($clean[ $key ]);

            if ($allowed && isset($data[ $key ]) && is_string($data[ $key ]) && strlen($data[ $key ]) <= self::MAX_CODE_BYTES) {
                $clean[ $key ] = $data[ $key ];
            }
        }

        return $clean;
    }

    /**
     * The sitemap module's own rules (allowed priorities and frequencies, news days, text fields),
     * the same ones its settings screen uses. Keys the file does not mention keep their stored value.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private static function sitemap(array $data): array
    {
        $current = get_option(Options::SITEMAP, []);

        return array_merge(is_array($current) ? $current : [], self::sitemap_checked($data));
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private static function sitemap_checked(array $data): array
    {
        static $cache = [];
        $id = md5(serialize($data));

        if (!isset($cache[ $id ])) {
            if (!class_exists(SitemapSettings::class)) {
                require_once dirname(__DIR__, 2) . '/Modules/Sitemap/SitemapSettings.php';
            }
            $cache[ $id ] = (new SitemapSettings())->sanitize_settings($data);
        }

        return $cache[ $id ];
    }

    /**
     * @param array<mixed> $data
     * @return array<string, bool>
     */
    private static function booleans(array $data): array
    {
        $out = [];

        foreach ($data as $key => $value) {
            $slug = self::key($key);
            $flag = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

            if ('' !== $slug && null !== $flag) {
                $out[ $slug ] = $flag;
            }
        }

        return $out;
    }

    /**
     * @param array<mixed> $data
     * @return array<string|int, mixed>
     */
    private static function generic(array $data, int $depth): array
    {
        $out = [];

        foreach (array_slice($data, 0, self::MAX_ITEMS, true) as $key => $value) {
            $slug = is_int($key) ? $key : self::key($key);

            if ('' === $slug) {
                continue;
            }

            if (is_bool($value) || is_int($value) || is_float($value)) {
                $out[ $slug ] = $value;
            } elseif (is_string($value)) {
                $out[ $slug ] = is_string($slug) && preg_match(self::URL_KEY, $slug) && '' !== trim($value)
                    ? esc_url_raw($value)
                    : trim(wp_strip_all_tags($value));
            } elseif (is_array($value) && $depth < self::MAX_DEPTH) {
                $out[ $slug ] = self::generic($value, $depth + 1);
            }
            // null, objects and anything deeper than MAX_DEPTH are dropped.
        }

        return $out;
    }

    /**
     * Fields with a strict shape.
     *
     * @param array<string|int, mixed> $data
     * @return array<string|int, mixed>
     */
    private static function strict(string $module, array $data): array
    {
        if ('analytics' === $module) {
            if (array_key_exists('consent_manager', $data) && !in_array($data['consent_manager'], AnalyticsSettingsGuard::MODES, true)) {
                unset($data['consent_manager']);
            }
            foreach (['gtm_enabled', 'ga4_enabled'] as $flag) {
                if (array_key_exists($flag, $data)) {
                    $data[ $flag ] = (bool) $data[ $flag ];
                }
            }
            if (array_key_exists('gtm_id', $data)) {
                $data['gtm_id'] = preg_match('/^GTM-[A-Z0-9]{4,12}$/i', (string) $data['gtm_id']) ? strtoupper((string) $data['gtm_id']) : '';
            }
            if (array_key_exists('ga4_id', $data)) {
                $data['ga4_id'] = preg_match('/^G-[A-Z0-9]{6,14}$/i', (string) $data['ga4_id']) ? strtoupper((string) $data['ga4_id']) : '';
            }
        }

        if ('meta_seo_global' === $module) {
            foreach (['twitter_site', 'twitter_creator'] as $handle) {
                if (array_key_exists($handle, $data) && !preg_match('/^@?[A-Za-z0-9_]{0,15}$/', (string) $data[ $handle ])) {
                    $data[ $handle ] = '';
                }
            }
        }

        if ('general' === $module && array_key_exists('entity_type', $data) && !in_array($data['entity_type'], ['Organization', 'Person'], true)) {
            $data['entity_type'] = 'Organization';
        }

        return $data;
    }

    /**
     * Option key: letters, digits and a few separators; nothing that could break out of a field name.
     *
     * @param mixed $key
     */
    private static function key($key): string
    {
        return substr((string) preg_replace('/[^A-Za-z0-9_\-:.@]/', '', (string) $key), 0, 100);
    }
}
