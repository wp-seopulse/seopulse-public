<?php

/**
 * Author sitemap (SEO-05).
 *
 * Lists the author archives that are worth indexing: authors with published content, only while
 * author archives are enabled, and not on a single-author site that noindexes its author page.
 *
 * @package SEOPulse
 * @since   1.10.0
 */

declare(strict_types=1);

namespace SEOPulse\Modules\Sitemap;

use SEOPulse\Modules\MetaSeo\Archives\ArchiveAnalyzer;
use SEOPulse\Modules\MetaSeo\Archives\ArchiveSettingsManager;

if (!defined('ABSPATH')) {
    exit;
}

final class SitemapAuthors
{
    public const PER_SITEMAP = 500;

    private ArchiveSettingsManager $archives;

    public function __construct(?ArchiveSettingsManager $archives = null)
    {
        $this->archives = $archives ?? new ArchiveSettingsManager();
    }

    /**
     * Whether the author sitemap exists at all.
     *
     * @param array<string,mixed> $options Sitemap settings.
     */
    public function enabled(array $options): bool
    {
        if (array_key_exists('enable_authors', $options) && empty($options['enable_authors'])) {
            return false;
        }

        $author = $this->archives->get('author');

        if (!empty($author['disable_archives'])) {
            return false;
        }

        // A single author: the author page repeats the blog, and the robots rule already noindexes it.
        return !(!empty($author['noindex_single_author']) && (new ArchiveAnalyzer($this->archives))->getActiveAuthorCount() <= 1);
    }

    /**
     * Number of candidate batches.
     *
     * @param list<string> $postTypes Post types of the sitemap.
     */
    public function pages(array $postTypes): int
    {
        $query = new \WP_User_Query($this->args($postTypes, 1, 1));

        return (int) ceil($query->get_total() / self::PER_SITEMAP);
    }

    /**
     * URL entries of one batch.
     *
     * @param list<string>        $postTypes Post types of the sitemap.
     * @param array<string,mixed> $options   Sitemap settings.
     * @return list<array<string,mixed>>
     */
    public function urls(array $postTypes, int $page, array $options): array
    {
        $priorities  = ['0.1', '0.2', '0.3', '0.4', '0.5', '0.6', '0.7', '0.8', '0.9', '1.0'];
        $frequencies = ['always', 'hourly', 'daily', 'weekly', 'monthly', 'yearly', 'never'];
        $priority    = (string) ($options['priority_authors'] ?? '0.3');
        $changefreq  = (string) ($options['changefreq_authors'] ?? 'weekly');
        $urls        = [];

        foreach ((new \WP_User_Query($this->args($postTypes, $page, self::PER_SITEMAP)))->get_results() as $userId) {
            $link = get_author_posts_url((int) $userId);

            if ('' === $link) {
                continue;
            }

            $urls[] = [
                'loc'        => $link,
                'changefreq' => in_array($changefreq, $frequencies, true) ? $changefreq : 'weekly',
                'priority'   => in_array($priority, $priorities, true) ? $priority : '0.3',
            ];
        }

        return $urls;
    }

    /**
     * @param list<string> $postTypes
     * @return array<string,mixed>
     */
    private function args(array $postTypes, int $page, int $number): array
    {
        return [
            'has_published_posts' => [] === $postTypes ? ['post'] : $postTypes,
            'fields'              => 'ID',
            'orderby'             => 'ID',
            'order'               => 'ASC',
            'number'              => $number,
            'paged'               => $page,
            'count_total'         => true,
        ];
    }
}
