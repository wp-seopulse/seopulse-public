<?php

/**
 * The sitemap settings of one post: exclusion, priority and change frequency.
 *
 * One place that reads, validates and writes them, shared by the classic SEO box and the REST route of the
 * block editor sidebar. The meta keys are the ones the generator, the indexability check and the bulk actions
 * already read, so nothing else changes.
 *
 * @package SEOPulse\Modules\Sitemap
 * @since   2.0.0
 */

declare(strict_types=1);

namespace SEOPulse\Modules\Sitemap;

if (!defined('ABSPATH')) {
    exit();
}

final class PostSitemapSettings
{
    public const META_EXCLUDE = '_seopulse_exclude_sitemap';
    public const META_PRIORITY = '_seopulse_sitemap_priority';
    public const META_CHANGEFREQ = '_seopulse_sitemap_changefreq';

    public const PRIORITIES = ['0.1', '0.2', '0.3', '0.4', '0.5', '0.6', '0.7', '0.8', '0.9', '1.0'];
    public const CHANGEFREQS = ['always', 'hourly', 'daily', 'weekly', 'monthly', 'yearly', 'never'];

    /**
     * @return array{exclude:bool,priority:string,changefreq:string,news_enabled:bool}
     */
    public static function get(int $postId): array
    {
        $options = get_option('seopulse_sitemap_settings', []);

        return [
            'exclude' => '' !== (string) get_post_meta($postId, self::META_EXCLUDE, true),
            'priority' => (string) get_post_meta($postId, self::META_PRIORITY, true),
            'changefreq' => (string) get_post_meta($postId, self::META_CHANGEFREQ, true),
            'news_enabled' => is_array($options) && !empty($options['enable_news_sitemap']),
        ];
    }

    /**
     * Writes the settings whose key is in $values. An unknown priority or frequency is refused, empty means "default".
     *
     * @param array<string,mixed> $values Keys among exclude, priority, changefreq.
     * @return bool False when a value was refused (the valid ones are still saved).
     */
    public static function save(int $postId, array $values): bool
    {
        $valid = true;
        $changed = false;

        if (array_key_exists('exclude', $values)) {
            $on = filter_var($values['exclude'], FILTER_VALIDATE_BOOLEAN);
            $on ? update_post_meta($postId, self::META_EXCLUDE, '1') : delete_post_meta($postId, self::META_EXCLUDE);
            $changed = true;
        }

        $items = [
            'priority' => [self::META_PRIORITY, self::PRIORITIES],
            'changefreq' => [self::META_CHANGEFREQ, self::CHANGEFREQS],
        ];
        foreach ($items as $key => [$meta, $allowed]) {
            if (!array_key_exists($key, $values)) {
                continue;
            }

            $value = is_scalar($values[$key]) ? trim((string) $values[$key]) : '';

            if ('' === $value) {
                delete_post_meta($postId, $meta);
                $changed = true;
            } elseif (in_array($value, $allowed, true)) {
                update_post_meta($postId, $meta, $value);
                $changed = true;
            } else {
                $valid = false;
            }
        }

        if ($changed) {
            // The sitemap is rebuilt (the meta hooks of the module do it too; this covers a value left unchanged).
            do_action('seopulse_sitemap_clear_cache');
        }

        return $valid;
    }
}
