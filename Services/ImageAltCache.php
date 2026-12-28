<?php

/**
 * Image text cache — keeps the alt and title built from the formats of Image SEO.
 *
 * Building them goes through the variable engine; on a page with many images, or a site with a
 * persistent object cache, the result is kept instead of being built again on every request.
 * An entry is only used while its signature (the formats, the attachment, the Diagnostic
 * generation) is unchanged. Without a persistent object cache it lives for one request, as before.
 *
 * @package SEOPulse\Services
 * @since 2.1.1
 */

declare(strict_types=1);

namespace SEOPulse\Services;

if (!defined('ABSPATH')) {
    exit();
}

use WP_Post;

/**
 * ImageAltCache class
 */
class ImageAltCache
{
    public const GROUP = 'seopulse_images';

    /** Seconds an entry lives: a parent title that changed is picked up within the hour. */
    public const TTL = 3600;

    private ?string $generation = null;

    /**
     * Signature of what an entry was built from.
     */
    public function signature(WP_Post $attachment, string $alt_format, string $title_format): string
    {
        $this->generation ??= (string) get_option(ImageAltFiller::GENERATION_OPTION, '0');

        return md5(
            implode("\x1f", [
                $alt_format,
                $title_format,
                $this->generation,
                (string) ($attachment->post_modified_gmt ?? ''),
                (string) ($attachment->post_title ?? ''),
                (string) ($attachment->post_parent ?? ''),
                function_exists('determine_locale') ? determine_locale() : '',
            ]),
        );
    }

    /**
     * Values kept for an attachment, null when there is none or when it is out of date.
     *
     * @return array{alt: string, title: string}|null
     */
    public function get(int $attachment_id, string $signature): ?array
    {
        $entry = $this->read($this->key($attachment_id));

        if (!is_array($entry) || ($entry['sig'] ?? null) !== $signature || !isset($entry['alt'], $entry['title'])) {
            return null;
        }

        return ['alt' => (string) $entry['alt'], 'title' => (string) $entry['title']];
    }

    /**
     * @param array{alt: string, title: string} $values
     */
    public function set(int $attachment_id, string $signature, array $values): void
    {
        $this->write($this->key($attachment_id), [
            'sig' => $signature,
            'alt' => $values['alt'],
            'title' => $values['title'],
        ]);
    }

    public function forget(int $attachment_id): void
    {
        $this->remove($this->key($attachment_id));
    }

    private function key(int $attachment_id): string
    {
        return 'alt_' . $attachment_id;
    }

    // ──────────────────────────────────────────────
    // OBJECT CACHE (replaced in tests)
    // ──────────────────────────────────────────────

    /**
     * @return mixed
     */
    protected function read(string $key)
    {
        return function_exists('wp_cache_get') ? wp_cache_get($key, self::GROUP) : false;
    }

    /**
     * @param array<string, string> $entry
     */
    protected function write(string $key, array $entry): void
    {
        if (function_exists('wp_cache_set')) {
            wp_cache_set($key, $entry, self::GROUP, self::TTL);
        }
    }

    protected function remove(string $key): void
    {
        if (function_exists('wp_cache_delete')) {
            wp_cache_delete($key, self::GROUP);
        }
    }
}
