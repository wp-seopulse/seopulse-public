<?php

/**
 * Post variable provider (post.*).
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
use WP_Post;

/**
 * PostProvider — resolves post.* variables.
 */
final class PostProvider implements VariableProviderInterface
{
    private const VARIABLES = [
        'title',
        'excerpt',
        'content',
        'date',
        'modified',
        'author',
        'author_first',
        'author_last',
        'id',
        'slug',
        'url',
        'type',
        'status',
        'thumbnail',
        'thumbnail_alt',
        'word_count',
        'reading_time',
        'comment_count',
        'category',
        'categories',
        'tag',
        'tags',
        'parent_title',
    ];

    public function supports(string $variable): bool
    {
        return in_array($variable, self::VARIABLES, true);
    }

    public function resolve(string $variable, ContextBag $context): ?string
    {
        $post = $context->getPost();

        if (!($post instanceof WP_Post)) {
            return null;
        }

        return match ($variable) {
            'title' => get_the_title($post),
            'excerpt' => $this->getExcerpt($post),
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core WP filter.
            'content' => wp_strip_all_tags((string) apply_filters('the_content', $post->post_content)),
            'date' => (string) get_the_date('', $post),
            'modified' => (string) get_the_modified_date('', $post),
            'author' => (string) get_the_author_meta('display_name', (int) $post->post_author),
            'author_first' => (string) get_the_author_meta('first_name', (int) $post->post_author),
            'author_last' => (string) get_the_author_meta('last_name', (int) $post->post_author),
            'id' => (string) $post->ID,
            'slug' => $post->post_name,
            'url' => (string) get_permalink($post),
            'type' => $post->post_type,
            'status' => $post->post_status,
            'thumbnail' => (string) get_the_post_thumbnail_url($post, 'large'),
            'thumbnail_alt' => $this->getThumbnailAlt($post),
            'word_count' => (string) \SEOPulse\Core\Text\Words::count(wp_strip_all_tags($post->post_content)),
            'reading_time' => $this->getReadingTime($post),
            'comment_count' => (string) ($post->comment_count ?? 0),
            'category' => \SEOPulse\Modules\MetaSeo\PrimaryCategory::forPost($post->ID)?->name ?? '',
            'categories' => $this->getTermList($post->ID, 'category'),
            'tag' => $this->getFirstTerm($post->ID, 'post_tag'),
            'tags' => $this->getTermList($post->ID, 'post_tag'),
            'parent_title' => $post->post_parent ? get_the_title($post->post_parent) : '',
            default => null,
        };
    }

    public function getDefinitions(): array
    {
        return [
            new VariableDefinition('title', __('Post title', 'seopulse'), 'My Blog Post', 'post'),
            new VariableDefinition(
                'excerpt',
                __('Post excerpt (auto-generated if empty)', 'seopulse'),
                'Lorem ipsum dolor sit amet…',
                'post',
            ),
            new VariableDefinition(
                'content',
                __('Post content (HTML stripped)', 'seopulse'),
                'Full text content…',
                'post',
            ),
            new VariableDefinition('date', __('Publication date', 'seopulse'), 'March 2, 2026', 'post'),
            new VariableDefinition('modified', __('Last modification date', 'seopulse'), 'March 2, 2026', 'post'),
            new VariableDefinition('author', __('Author display name', 'seopulse'), 'John Doe', 'post'),
            new VariableDefinition('author_first', __('Author first name', 'seopulse'), 'John', 'post'),
            new VariableDefinition('author_last', __('Author last name', 'seopulse'), 'Doe', 'post'),
            new VariableDefinition('id', __('Post ID', 'seopulse'), '42', 'post'),
            new VariableDefinition('slug', __('Post slug', 'seopulse'), 'my-blog-post', 'post'),
            new VariableDefinition(
                'url',
                __('Post permalink', 'seopulse'),
                'https://example.com/my-blog-post/',
                'post',
            ),
            new VariableDefinition('type', __('Post type slug', 'seopulse'), 'post', 'post'),
            new VariableDefinition('status', __('Post status', 'seopulse'), 'publish', 'post'),
            new VariableDefinition(
                'thumbnail',
                __('Featured image URL', 'seopulse'),
                'https://example.com/image.jpg',
                'post',
            ),
            new VariableDefinition(
                'thumbnail_alt',
                __('Featured image alt text', 'seopulse'),
                'Blog header image',
                'post',
            ),
            new VariableDefinition('word_count', __('Content word count', 'seopulse'), '1250', 'post'),
            new VariableDefinition('reading_time', __('Estimated reading time', 'seopulse'), '5 min', 'post'),
            new VariableDefinition('comment_count', __('Number of comments', 'seopulse'), '12', 'post'),
            new VariableDefinition('category', __('Primary category name', 'seopulse'), 'Technology', 'post'),
            new VariableDefinition(
                'categories',
                __('All categories (comma-separated)', 'seopulse'),
                'Tech, WordPress',
                'post',
            ),
            new VariableDefinition('tag', __('Primary tag name', 'seopulse'), 'SEO', 'post'),
            new VariableDefinition(
                'tags',
                __('All tags (comma-separated)', 'seopulse'),
                'SEO, WordPress, Meta',
                'post',
            ),
            new VariableDefinition('parent_title', __('Parent post/page title', 'seopulse'), 'Parent Page', 'post'),
        ];
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    private function getExcerpt(WP_Post $post): string
    {
        if (!empty($post->post_excerpt)) {
            return wp_strip_all_tags($post->post_excerpt);
        }

        return wp_trim_words(wp_strip_all_tags($post->post_content), 30, '…');
    }

    private function getThumbnailAlt(WP_Post $post): string
    {
        $thumbId = get_post_thumbnail_id($post);

        if (!$thumbId) {
            return '';
        }

        return (string) get_post_meta((int) $thumbId, '_wp_attachment_image_alt', true);
    }

    private function getReadingTime(WP_Post $post): string
    {
        $words = \SEOPulse\Core\Text\Words::count(wp_strip_all_tags($post->post_content));
        $minutes = max(1, (int) ceil($words / 200));

        return sprintf(
            /* translators: %d: number of minutes */
            _n('%d min', '%d min', $minutes, 'seopulse'),
            $minutes,
        );
    }

    private function getFirstTerm(int $postId, string $taxonomy): string
    {
        $terms = get_the_terms($postId, $taxonomy);

        return is_array($terms) && !empty($terms) ? $terms[0]->name : '';
    }

    private function getTermList(int $postId, string $taxonomy): string
    {
        $terms = get_the_terms($postId, $taxonomy);

        if (!is_array($terms)) {
            return '';
        }

        return implode(', ', wp_list_pluck($terms, 'name'));
    }
}
