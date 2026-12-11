<?php

/**
 * Primary category of a post (SEO-04).
 *
 * One answer to "which category represents this post" for the breadcrumb, the %category% part of
 * the permalink and the {category} title variable. The owner's choice is stored in
 * `_seopulse_primary_category`; Yoast and Rank Math choices are honoured when SEOPulse has none,
 * and a choice that is no longer one of the post's categories is ignored.
 *
 * @package SEOPulse
 * @since   1.9.5
 */

declare(strict_types=1);

namespace SEOPulse\Modules\MetaSeo;

if (!defined('ABSPATH')) {
    exit;
}

final class PrimaryCategory
{
    public const META = '_seopulse_primary_category';

    /** Meta keys of other SEO plugins, read after SEOPulse's own. */
    private const FOREIGN_META = ['_yoast_wpseo_primary_category', 'rank_math_primary_category'];

    /**
     * Chooses the primary category among the post's categories.
     *
     * @param list<\WP_Term> $categories The post's categories.
     */
    public static function resolve(array $categories, int $postId): ?\WP_Term
    {
        if ([] === $categories) {
            return null;
        }

        foreach ([self::META, ...self::FOREIGN_META] as $key) {
            $wanted = (int) get_post_meta($postId, $key, true);

            if ($wanted <= 0) {
                continue;
            }

            foreach ($categories as $category) {
                if ((int) $category->term_id === $wanted) {
                    return $category;
                }
            }
        }

        return $categories[0];
    }

    /**
     * Primary category of a post, or null when it has none.
     */
    public static function forPost(int $postId): ?\WP_Term
    {
        $categories = get_the_category($postId);

        return is_array($categories) ? self::resolve(array_values($categories), $postId) : null;
    }

    /**
     * Filter for `post_link_category`: the %category% of the permalink follows the primary category.
     *
     * @param \WP_Term $category Category WordPress picked.
     * @param list<\WP_Term> $categories Categories of the post.
     * @param \WP_Post $post The post.
     */
    public static function filterPermalinkCategory($category, $categories, $post)
    {
        $primary = self::resolve(is_array($categories) ? array_values($categories) : [], (int) $post->ID);

        return $primary ?? $category;
    }

    /**
     * Stores the owner's choice from the editor ("0" = automatic).
     *
     * @param int $postId Post ID.
     * @param int $termId Chosen category, 0 for automatic.
     */
    public static function save(int $postId, int $termId): void
    {
        if ($termId > 0 && has_category($termId, $postId)) {
            update_post_meta($postId, self::META, $termId);

            return;
        }

        delete_post_meta($postId, self::META);
    }

    /**
     * Stores the owner's choice made in the block editor, where the categories ticked in the panel may not
     * be saved yet: any existing category is accepted, and resolve() ignores it while the post lacks it.
     *
     * @param int $postId Post ID.
     * @param int $termId Chosen category, 0 for automatic.
     * @return bool False when the category does not exist.
     */
    public static function choose(int $postId, int $termId): bool
    {
        if ($termId <= 0) {
            delete_post_meta($postId, self::META);

            return true;
        }

        if (!term_exists($termId, 'category')) {
            return false;
        }

        update_post_meta($postId, self::META, $termId);

        return true;
    }
}
