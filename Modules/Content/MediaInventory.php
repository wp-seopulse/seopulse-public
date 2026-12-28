<?php

/**
 * Counts the media of a rendered content: images, videos, audio and embeds.
 *
 * Works on the HTML the visitor gets (after the_content), so blocks, galleries, oEmbed and shortcodes
 * are already expanded. Emoji and smiley images and 1-pixel images are ignored. A gallery is not
 * counted on top of its images; it is only reported.
 *
 * @package SEOPulse\Modules\Content
 * @since 1.9.5
 */

declare(strict_types=1);

namespace SEOPulse\Modules\Content;

if (!defined('ABSPATH')) {
    exit();
}

final class MediaInventory
{
    /** Hosts whose iframes are videos. */
    private const VIDEO_HOSTS = [
        'youtube.com',
        'youtube-nocookie.com',
        'youtu.be',
        'vimeo.com',
        'dailymotion.com',
        'wistia.com',
        'wistia.net',
        'loom.com',
        'twitch.tv',
        'videopress.com',
        'player.vimeo.com',
    ];

    /**
     * @return array{images:int, videos:int, audio:int, embeds:int, galleries:int, total:int}
     */
    public static function count(string $html): array
    {
        $images = 0;
        if (preg_match_all('/<img\b[^>]*>/i', $html, $m)) {
            foreach ($m[0] as $tag) {
                if (preg_match('/class=["\'][^"\']*\b(?:wp-smiley|emoji)\b/i', $tag) === 1) {
                    continue;
                }
                if (preg_match('/\b(?:width|height)=["\']?1["\']?(?=[\s>\/])/i', $tag) === 1) {
                    continue;
                }
                ++$images;
            }
        }

        $videos = (int) preg_match_all('/<video\b/i', $html);
        $audio = (int) preg_match_all('/<audio\b/i', $html);
        $embeds = 0;

        if (preg_match_all('/<iframe\b[^>]*>/i', $html, $m)) {
            foreach ($m[0] as $tag) {
                if (preg_match('/\b(?:width|height)=["\']?0["\']?(?=[\s>\/])|display\s*:\s*none/i', $tag) === 1) {
                    continue;
                }
                if (self::isVideoIframe($tag)) {
                    ++$videos;
                } else {
                    ++$embeds;
                }
            }
        }

        $embeds += (int) preg_match_all('/<(?:embed|object)\b/i', $html);
        $embeds += (int) preg_match_all(
            '/<blockquote\b[^>]*class=["\'][^"\']*\b(?:twitter-tweet|instagram-media|tiktok-embed|bluesky-embed)\b/i',
            $html,
        );

        $galleries = (int) preg_match_all(
            '/class=["\'][^"\']*(?<![\w-])(?:wp-block-gallery|gallery)(?![\w-])/i',
            $html,
        );

        return [
            'images' => $images,
            'videos' => $videos,
            'audio' => $audio,
            'embeds' => $embeds,
            'galleries' => $galleries,
            'total' => $images + $videos + $audio + $embeds,
        ];
    }

    /**
     * Hosts whose iframes count as video, for the editor.
     *
     * @return list<string>
     */
    public static function videoHosts(): array
    {
        return self::VIDEO_HOSTS;
    }

    private static function isVideoIframe(string $tag): bool
    {
        if (preg_match('/\bsrc=["\']([^"\']+)["\']/i', $tag, $m) !== 1) {
            return false;
        }

        $host = strtolower(
            (string) wp_parse_url(str_starts_with($m[1], '//') ? 'https:' . $m[1] : $m[1], PHP_URL_HOST),
        );
        foreach (self::VIDEO_HOSTS as $videoHost) {
            if ($host === $videoHost || str_ends_with($host, '.' . $videoHost)) {
                return true;
            }
        }

        return false;
    }
}
