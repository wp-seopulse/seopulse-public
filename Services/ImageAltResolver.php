<?php

/**
 * Image text resolver — one place that builds the alt text and the other
 * texts of an image (title, caption, description).
 *
 * Used on upload, by the batch fill, by the Image Diagnostic and by the
 * media library actions, so the same image always gets the same text.
 *
 * @package SEOPulse\Services
 * @since 2.1.1
 */

declare(strict_types=1);

namespace SEOPulse\Services;

if (!defined('ABSPATH')) {
    exit;
}

use WP_Post;

/**
 * ImageAltResolver class
 */
class ImageAltResolver
{
    public const STRATEGY_FILENAME = 'filename';
    public const STRATEGY_TITLE    = 'title';
    public const STRATEGY_PARENT   = 'parent';

    /**
     * Alt text an attachment gets with a strategy ('' when there is none).
     *
     * @param WP_Post $post Attachment
     * @param string $strategy filename | title | parent
     */
    public function generate(WP_Post $post, string $strategy): string
    {
        switch ($strategy) {
            case self::STRATEGY_TITLE:
                $alt = $this->from_title($post);
                break;

            case self::STRATEGY_PARENT:
                $alt = $this->from_parent($post);
                break;

            case self::STRATEGY_FILENAME:
            default:
                $alt = $this->from_filename($post);
                break;
        }

        /**
         * Filters the alt text generated for an image.
         *
         * @param string $alt Generated alt text
         * @param WP_Post $post Attachment
         * @param string $strategy Strategy used
         */
        return trim((string) apply_filters('seopulse_image_generated_alt', $alt, $post, $strategy));
    }

    /**
     * Text used for the title, the caption and the description of an image:
     * the product title for the images of a WooCommerce product, the file name
     * otherwise.
     */
    public function source_text(WP_Post $post): string
    {
        $product = $this->product_title($post);

        return $product !== '' ? $product : $this->from_filename($post);
    }

    /**
     * Title of the WooCommerce product an image is attached to ('' when none).
     */
    protected function product_title(WP_Post $post): string
    {
        if ($post->post_parent < 1 || get_post_type($post->post_parent) !== 'product') {
            return '';
        }

        $parent = get_post($post->post_parent);

        return $parent instanceof WP_Post ? trim((string) $parent->post_title) : '';
    }

    /**
     * Alt text saved in the media library for an attachment ('' when none).
     */
    public function library_alt(int $attachment_id): string
    {
        return trim((string) get_post_meta($attachment_id, '_wp_attachment_image_alt', true));
    }

    /**
     * "my-product-photo" becomes "My Product Photo".
     */
    public function humanize_slug(string $slug): string
    {
        $text = str_replace(['-', '_'], ' ', $slug);
        $text = preg_replace('/\s+/', ' ', $text) ?? $text;

        return ucwords(strtolower(trim($text)));
    }

    protected function from_filename(WP_Post $post): string
    {
        $file = get_attached_file($post->ID);

        if (!$file) {
            return '';
        }

        return $this->humanize_slug((string) pathinfo(basename((string) $file), PATHINFO_FILENAME));
    }

    private function from_title(WP_Post $post): string
    {
        $title = (string) $post->post_title;

        // WordPress often sets the title to the file name: make it readable
        if (preg_match('/^[a-z0-9_-]+$/i', $title)) {
            return $this->humanize_slug($title);
        }

        return $title;
    }

    private function from_parent(WP_Post $post): string
    {
        if ($post->post_parent > 0) {
            $parent = get_post($post->post_parent);

            if ($parent instanceof WP_Post && $parent->post_title !== '') {
                return (string) $parent->post_title;
            }
        }

        return $this->from_filename($post);
    }
}
