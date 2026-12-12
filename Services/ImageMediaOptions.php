<?php

/**
 * Per-media image options (edit screen of a media): decorative image, replacement alt text,
 * left out of the sitemap, kept out of renames.
 *
 * @package SEOPulse\Services
 * @since 2.1.1
 */

declare(strict_types=1);

namespace SEOPulse\Services;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * ImageMediaOptions class
 */
final class ImageMediaOptions
{
    /** Decorative image: the empty alt text is intentional. */
    public const DECORATIVE = '_seopulse_image_decorative';

    /** Alt text that replaces the one of the library on the site. */
    public const ALT_OVERRIDE = '_seopulse_image_alt_override';

    /** Left out of the image sitemap. */
    public const NO_SITEMAP = '_seopulse_image_no_sitemap';

    /** Kept out of the file renames. */
    public const NO_RENAME = '_seopulse_image_no_rename';

    /** Flags (checkboxes) by form field name. */
    public const FLAGS = [
        'decorative' => self::DECORATIVE,
        'no_sitemap' => self::NO_SITEMAP,
        'no_rename'  => self::NO_RENAME,
    ];

    public static function is_decorative(int $attachment_id): bool
    {
        return self::flag($attachment_id, self::DECORATIVE);
    }

    public static function no_sitemap(int $attachment_id): bool
    {
        return self::flag($attachment_id, self::NO_SITEMAP);
    }

    public static function no_rename(int $attachment_id): bool
    {
        return self::flag($attachment_id, self::NO_RENAME);
    }

    /**
     * Replacement alt text ('' when none). A decorative image has none.
     */
    public static function alt_override(int $attachment_id): string
    {
        if ($attachment_id <= 0 || self::is_decorative($attachment_id)) {
            return '';
        }

        return trim((string) get_post_meta($attachment_id, self::ALT_OVERRIDE, true));
    }

    /**
     * Saves the options of a media. A decorative image has no replacement alt text.
     *
     * @param array<string, mixed> $values Keys: decorative, no_sitemap, no_rename (bool-like), alt_override (string)
     */
    public static function save(int $attachment_id, array $values): void
    {
        foreach (self::FLAGS as $field => $meta_key) {
            if (!empty($values[ $field ])) {
                update_post_meta($attachment_id, $meta_key, '1');
            } else {
                delete_post_meta($attachment_id, $meta_key);
            }
        }

        $alt = !empty($values['decorative']) ? '' : trim(sanitize_text_field((string) ($values['alt_override'] ?? '')));

        if ($alt !== '') {
            update_post_meta($attachment_id, self::ALT_OVERRIDE, $alt);
        } else {
            delete_post_meta($attachment_id, self::ALT_OVERRIDE);
        }

        // The Diagnostic lists and counts depend on these options
        ImageAltFiller::bump_generation();
    }

    private static function flag(int $attachment_id, string $meta_key): bool
    {
        return $attachment_id > 0 && (string) get_post_meta($attachment_id, $meta_key, true) !== '';
    }
}
