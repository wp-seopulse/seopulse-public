<?php

/**
 * Article (BlogPosting) schema provider for JSON-LD
 *
 * @package SEOPulse\Modules\MetaSeo\Engine\Providers
 * @since 1.0.0
 */

declare(strict_types=1);

namespace SEOPulse\Modules\MetaSeo\Engine\Providers;

if (!defined('ABSPATH')) {
    exit();
}

use SEOPulse\Core\Constants\Options;
use SEOPulse\Modules\I18n\LanguageDetector;

/**
 * ArticleProvider — generates BlogPosting schema for single posts
 */
final class ArticleProvider implements SchemaProvider
{
    private ?string $error = null;

    /**
     * Get the schema type
     *
     * @return string
     */
    public function get_type(): string
    {
        return 'BlogPosting';
    }

    /**
     * Check if this provider should inject on the current request
     *
     * @return bool
     */
    public function should_inject(): bool
    {
        // Check admin toggle (default: enabled)
        $settings = get_option('seopulse_meta_seo_global', []);
        if (isset($settings['schema_article_enabled']) && !$settings['schema_article_enabled']) {
            return false;
        }

        // The editor panel configuration replaces the automatic provider
        if (SchemaCatalog::overrides('Article')) {
            return false;
        }

        // Only inject for single posts (not pages)
        if (!is_singular('post') || is_page()) {
            return false;
        }

        /**
         * Lets an add-on that prints its own Article-family node (NewsArticle,
         * TechArticle…) for this post replace the automatic BlogPosting,
         * so the page never carries two Article nodes.
         *
         * @since 2.2.0
         * @param bool $external Whether an add-on already prints the Article node.
         * @param int  $post_id  Current post ID.
         */
        return !apply_filters('seopulse_schema_article_external', false, (int) get_queried_object_id());
    }

    /**
     * Build the BlogPosting schema
     *
     * @return array<string, mixed>
     */
    public function build(): array
    {
        global $post;

        if (!($post instanceof \WP_Post)) {
            return [];
        }

        $headline = html_entity_decode(get_the_title($post), ENT_QUOTES, 'UTF-8');
        $description = $this->get_description($post);
        $image = $this->get_featured_image($post);
        $author = $this->get_author_schema($post);
        $date_published = $this->get_date_published($post);
        $date_modified = $this->get_date_modified($post);

        $schema = [
            '@context' => 'https://schema.org',
            '@type' => 'BlogPosting',
            'headline' => $headline,
            'description' => $description,
            'datePublished' => $date_published,
            'dateModified' => $date_modified,
            'author' => $author,
            'mainEntityOfPage' => [
                '@type' => 'WebPage',
                '@id' => get_permalink($post),
            ],
        ];

        // Add image if available
        if (!empty($image)) {
            $schema['image'] = $image;
        }

        // Add language
        $language = LanguageDetector::locale();
        if (!empty($language)) {
            // BCP 47 tag (fr-FR), not the WordPress locale (fr_FR).
            $schema['inLanguage'] = str_replace('_', '-', $language);
        }

        // Add publisher (organization from local SEO settings)
        $publisher = $this->get_publisher_schema();
        if (!empty($publisher)) {
            $schema['publisher'] = $publisher;
        }

        return $schema;
    }

    /**
     * Validate the schema
     *
     * @return bool
     */
    public function validate(): bool
    {
        $schema = $this->build();

        if (empty($schema)) {
            $this->error = 'Schema is empty';

            return false;
        }

        if (empty($schema['headline'])) {
            $this->error = 'Missing headline';

            return false;
        }

        if (empty($schema['datePublished'])) {
            $this->error = 'Missing datePublished';

            return false;
        }

        if (empty($schema['author'])) {
            $this->error = 'Missing author';

            return false;
        }

        return true;
    }

    /**
     * Get error message
     *
     * @return string|null
     */
    public function get_error(): ?string
    {
        return $this->error ?? null;
    }

    /**
     * Get post description (excerpt or auto-generated from content)
     *
     * @param \WP_Post $post
     * @return string
     */
    private function get_description(\WP_Post $post): string
    {
        if (!empty($post->post_excerpt)) {
            return html_entity_decode(wp_strip_all_tags($post->post_excerpt), ENT_QUOTES, 'UTF-8');
        }

        // Auto-generate from content
        $content = wp_strip_all_tags($post->post_content);

        return html_entity_decode(wp_trim_words($content, 30, '…'), ENT_QUOTES, 'UTF-8');
    }

    /**
     * Featured image sizes matching Google's recommended ratios (16x9, 4x3, 1x1).
     * Each ratio gets the largest WordPress size of at least 50,000 pixels.
     *
     * @return array<int, array{0: string, 1: int, 2: int}> [url, width, height], 16x9 first
     */
    public static function image_ratio_variants(int $thumb_id): array
    {
        $meta = wp_get_attachment_metadata($thumb_id);
        if (!is_array($meta)) {
            return [];
        }

        $candidates = [];
        $names = array_merge(['full'], array_keys((array) ($meta['sizes'] ?? [])));
        foreach ($names as $name) {
            $src = wp_get_attachment_image_src($thumb_id, (string) $name);
            if (is_array($src) && !empty($src[0]) && !empty($src[1]) && !empty($src[2])) {
                $candidates[] = [(string) $src[0], (int) $src[1], (int) $src[2]];
            }
        }

        $picked = [];
        foreach ([16 / 9, 4 / 3, 1.0] as $ratio) {
            $best = null;
            foreach ($candidates as $c) {
                if ($c[1] * $c[2] < 50000 || abs($c[1] / $c[2] - $ratio) / $ratio > 0.02) {
                    continue;
                }
                if ($best === null || $c[1] * $c[2] > $best[1] * $best[2]) {
                    $best = $c;
                }
            }
            if ($best !== null) {
                $picked[$best[0]] = $best;
            }
        }

        return array_values($picked);
    }

    /**
     * Get featured image as schema
     *
     * @param \WP_Post $post
     * @return array<string, mixed>|array<int, array<string, mixed>>|string
     */
    private function get_featured_image(\WP_Post $post)
    {
        $thumb_id = get_post_thumbnail_id($post);

        if (!$thumb_id) {
            return '';
        }

        // One ImageObject per Google ratio when WordPress has the sizes.
        $variants = self::image_ratio_variants((int) $thumb_id);
        if ($variants) {
            $objects = array_map(
                static fn(array $v): array => [
                    '@type' => 'ImageObject',
                    'url' => $v[0],
                    'width' => $v[1],
                    'height' => $v[2],
                ],
                $variants,
            );

            return count($objects) === 1 ? $objects[0] : $objects;
        }

        // URL and dimensions must describe the same image size.
        $src = wp_get_attachment_image_src($thumb_id, 'large');
        if (!is_array($src) || empty($src[0])) {
            return '';
        }

        $image = [
            '@type' => 'ImageObject',
            'url' => $src[0],
        ];

        if (!empty($src[1]) && !empty($src[2])) {
            $image['width'] = (int) $src[1];
            $image['height'] = (int) $src[2];
        }

        return $image;
    }

    /**
     * Get author as schema
     *
     * @param \WP_Post $post
     * @return array<string, mixed>
     */
    private function get_author_schema(\WP_Post $post): array
    {
        $author_id = (int) $post->post_author;
        $author_name = get_the_author_meta('display_name', $author_id);

        return [
            '@type' => 'Person',
            'name' => $author_name,
            'url' => get_author_posts_url($author_id),
        ];
    }

    /**
     * Get publication date in ISO 8601 format
     *
     * @param \WP_Post $post
     * @return string
     */
    private function get_date_published(\WP_Post $post): string
    {
        // post_date is site-local time: let WordPress apply the site timezone itself.
        return (string) get_post_time('c', false, $post);
    }

    /**
     * Get modification date in ISO 8601 format
     *
     * @param \WP_Post $post
     * @return string
     */
    private function get_date_modified(\WP_Post $post): string
    {
        return (string) get_post_modified_time('c', false, $post);
    }

    /**
     * Get publisher organization schema
     *
     * @return array<string, mixed>|array
     */
    private function get_publisher_schema(): array
    {
        $reference = OrgSchemaProvider::reference();
        if ($reference !== null) {
            return $reference;
        }

        $org_name = get_bloginfo('name');
        $org_logo = $this->get_site_logo();

        if (empty($org_name)) {
            return [];
        }

        $publisher = [
            '@type' => 'Organization',
            'name' => $org_name,
        ];

        if (!empty($org_logo)) {
            $publisher['logo'] = [
                '@type' => 'ImageObject',
                'url' => $org_logo,
            ];
        }

        return $publisher;
    }

    /**
     * Get site logo URL
     *
     * @return string
     */
    private function get_site_logo(): string
    {
        // Try custom logo
        if (has_custom_logo()) {
            $logo_id = (int) get_theme_mod('custom_logo');
            $logo_url = wp_get_attachment_image_url($logo_id, 'full');
            if ($logo_url) {
                return $logo_url;
            }
        }

        // Try local SEO settings
        $local_seo = get_option(Options::LOCAL_SEO, []);
        if (is_array($local_seo) && !empty($local_seo['logo']) && is_string($local_seo['logo'])) {
            return $local_seo['logo'];
        }

        return '';
    }
}
