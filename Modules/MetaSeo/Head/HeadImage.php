<?php

/**
 * Describes the Open Graph image of a page: URL, size and alternative text.
 *
 * @package SEOPulse\Modules\MetaSeo\Head
 * @since 1.9.5
 */

declare(strict_types=1);

namespace SEOPulse\Modules\MetaSeo\Head;

use SEOPulse\Core\Cache\ObjectCache;
use SEOPulse\Modules\MetaSeo\Headless\ImageSize;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Media-library images are described from their attachment (cached per URL).
 * Other images need their file read over HTTP: the headless pipeline, which caches
 * whole payloads, may do it; the HTML <head> never does, it only reuses a size
 * already known, so a page view never waits for a remote server.
 */
final class HeadImage
{
    private ImageSize $remote;

    public function __construct(private readonly bool $fetchRemote = true, ?ImageSize $remote = null)
    {
        $this->remote = $remote ?? new ImageSize();
    }

    /**
     * @param string $rawUrl Image URL as resolved by the engine (HTML-escaped).
     * @return array{url: string, width: int|null, height: int|null, alt: string}|null Null when there is no usable URL.
     */
    public function describe(string $rawUrl): ?array
    {
        $url = HeadModel::url($rawUrl);

        if ('' === $url) {
            return null;
        }

        $library = ObjectCache::remember(
            'head_lib_' . md5($url),
            'images',
            DAY_IN_SECONDS,
            fn () => $this->fromLibrary($url) ?? false,
        );

        if (is_array($library)) {
            return ['url' => $url] + $library;
        }

        $size = $this->fetchRemote ? $this->remote->lookup($url) : $this->remote->cached($url);

        return ['url' => $url, 'width' => $size[0], 'height' => $size[1], 'alt' => ''];
    }

    /**
     * @return array{width: int|null, height: int|null, alt: string}|null Null when the URL is not a media-library file.
     */
    private function fromLibrary(string $url): ?array
    {
        $attachment_id = attachment_url_to_postid($url);

        if ($attachment_id <= 0) {
            return null;
        }

        $size = $this->attachmentSize($attachment_id, $url);

        return [
            'width'  => $size[0],
            'height' => $size[1],
            'alt'    => HeadModel::text((string) get_post_meta($attachment_id, '_wp_attachment_image_alt', true)),
        ];
    }

    /**
     * Finds the dimensions of the attachment file that matches a URL (original or a generated size).
     *
     * @return array{0: int|null, 1: int|null}
     */
    private function attachmentSize(int $attachment_id, string $url): array
    {
        $metadata = wp_get_attachment_metadata($attachment_id);

        if (!is_array($metadata)) {
            return [null, null];
        }

        $file = wp_basename((string) wp_parse_url($url, PHP_URL_PATH));

        if (isset($metadata['file']) && wp_basename((string) $metadata['file']) === $file) {
            return [
                ((int) ($metadata['width'] ?? 0)) ? (int) $metadata['width'] : null,
                ((int) ($metadata['height'] ?? 0)) ? (int) $metadata['height'] : null,
            ];
        }

        foreach ((array) ($metadata['sizes'] ?? []) as $size) {
            if (is_array($size) && ($size['file'] ?? '') === $file) {
                return [
                    ((int) ($size['width'] ?? 0)) ? (int) $size['width'] : null,
                    ((int) ($size['height'] ?? 0)) ? (int) $size['height'] : null,
                ];
            }
        }

        return [null, null];
    }
}
