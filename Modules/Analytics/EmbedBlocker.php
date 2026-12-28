<?php

/**
 * Embedded content held back until consent
 *
 * @package SEOPulse\Modules\Analytics
 * @since 2.2.1
 */

declare(strict_types=1);

namespace SEOPulse\Modules\Analytics;

use SEOPulse\Core\Contracts\ExecuteHooks;

if (!defined('ABSPATH')) {
    exit();
}

/**
 * Videos, maps and social posts contact their provider as soon as the page is displayed.
 * With the SEOPulse banner, their address is set aside in the HTML: the frame shows an
 * explanation and a button instead, and the banner script restores it after consent.
 *
 * The HTML is the same for every visitor, so it can be cached.
 */
final class EmbedBlocker implements ExecuteHooks
{
    /** Filtered outputs. "seopulse_block_embeds" lets a theme pass its own HTML. */
    private const FILTERS = [
        'the_content',
        'render_block',
        'embed_oembed_html',
        'widget_text_content',
        'widget_block_content',
        'widget_custom_html_content',
        'seopulse_block_embeds',
    ];

    /** Query variables of page builder editors, which must show the real content. */
    private const EDITOR_PREVIEWS = ['elementor-preview', 'et_fb', 'fl_builder', 'bricks'];

    public function hooks(): void
    {
        foreach (self::FILTERS as $filter) {
            add_filter($filter, [$this, 'filter'], PHP_INT_MAX);
        }
    }

    /**
     * @param mixed $html
     * @return mixed
     */
    public function filter($html)
    {
        if (!is_string($html) || (stripos($html, '<iframe') === false && stripos($html, '<script') === false)) {
            return $html;
        }

        return self::applies() ? self::block($html) : $html;
    }

    /** Only the pages sent to visitors, and only while the SEOPulse banner asks for consent. */
    private static function applies(): bool
    {
        if (defined('REST_REQUEST') && REST_REQUEST) {
            return false;
        }

        if (wp_doing_ajax()) {
            // Content loaded by a page of the site, not by the administration.
            if (str_starts_with((string) wp_get_referer(), admin_url())) {
                return false;
            }
        } elseif (is_admin() || !did_action('template_redirect') || is_feed() || is_embed()) {
            // Before "template_redirect": sitemaps, scheduled tasks and other readers of the content.
            return false;
        }

        foreach (self::EDITOR_PREVIEWS as $preview) {
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
            if (isset($_GET[$preview])) {
                return false;
            }
        }

        $settings = (new ConsentManager())->getSettings();

        return !empty($settings['enabled']) && !empty($settings['block_embeds']);
    }

    /**
     * Services whose embedded content waits for consent.
     *
     * The pattern is tested against the host followed by the path.
     *
     * @return array<string, array{name: string, pattern: string, category: string}>
     */
    public static function services(): array
    {
        $services = [];

        foreach (
            [
                'youtube' => ['YouTube', '~^([a-z0-9-]+\.)*(youtube(-nocookie)?\.com|youtu\.be)/~'],
                'vimeo' => ['Vimeo', '~^([a-z0-9-]+\.)*vimeo\.com/~'],
                'dailymotion' => ['Dailymotion', '~^([a-z0-9-]+\.)*(dailymotion\.com|dai\.ly)/~'],
                'google_maps' => ['Google Maps', '~^(maps\.google\.[a-z.]{2,6}/|(www\.)?google\.[a-z.]{2,6}/maps)~'],
                'spotify' => ['Spotify', '~^open\.spotify\.com/~'],
                'soundcloud' => ['SoundCloud', '~^([a-z0-9-]+\.)*soundcloud\.com/~'],
                'x' => ['X (Twitter)', '~^(platform|syndication)\.(twitter|x)\.com/~'],
                'tiktok' => ['TikTok', '~^([a-z0-9-]+\.)*tiktok\.com/~'],
                'facebook' => ['Facebook', '~^((www\.)?facebook\.com/plugins/|connect\.facebook\.net/)~'],
                'instagram' => ['Instagram', '~^([a-z0-9-]+\.)*instagram\.com/~'],
            ] as $key => [$name, $pattern]
        ) {
            $services[$key] = ['name' => $name, 'pattern' => $pattern, 'category' => 'marketing'];
        }

        /**
         * Filters the services whose embedded content waits for consent.
         *
         * @since 2.2.1
         *
         * @param array $services Services by key: name, pattern (on host and path), category.
         */
        $filtered = apply_filters('seopulse_consent_embed_services', $services);

        return is_array($filtered) ? $filtered : $services;
    }

    /**
     * Key of the service an address belongs to, or an empty string.
     *
     * @param array<string, array<string, string>> $services
     */
    public static function match(string $url, array $services): string
    {
        $url = trim($url);
        $parts = wp_parse_url(str_starts_with($url, '//') ? 'https:' . $url : $url);

        if (!is_array($parts) || empty($parts['host']) || !in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)) {
            return '';
        }

        $target = strtolower((string) $parts['host']) . (string) ($parts['path'] ?? '/');

        foreach ($services as $key => $service) {
            if (!empty($service['pattern']) && preg_match($service['pattern'], $target) === 1) {
                return (string) $key;
            }
        }

        return '';
    }

    /**
     * Sets aside the address of the frames and scripts of the listed services.
     */
    public static function block(string $html): string
    {
        $services = self::services();
        $tags = new \WP_HTML_Tag_Processor($html);

        while ($tags->next_tag()) {
            $tag = $tags->get_tag();

            if (($tag !== 'IFRAME' && $tag !== 'SCRIPT') || $tags->get_attribute('data-seopulse-src') !== null) {
                continue;
            }

            // A frame with its own document does not load its address.
            if ($tag === 'IFRAME' && $tags->get_attribute('srcdoc') !== null) {
                continue;
            }

            $url = '';
            $key = '';

            // "data-src": lazy loading added before this filter.
            foreach ($tag === 'IFRAME' ? ['src', 'data-src', 'data-lazy-src'] : ['src'] as $attribute) {
                $candidate = $tags->get_attribute($attribute);
                $found = is_string($candidate) ? self::match($candidate, $services) : '';

                if ($found !== '') {
                    $url = trim((string) $candidate);
                    $key = $found;
                    break;
                }
            }

            if ($key === '') {
                continue;
            }

            $name = self::plain((string) ($services[$key]['name'] ?? $key));

            $tags->set_attribute('data-seopulse-src', $url);
            $tags->set_attribute('data-seopulse-embed', $key);
            $tags->set_attribute('data-seopulse-category', (string) ($services[$key]['category'] ?? 'marketing'));
            $tags->remove_attribute('src');

            if ($tag === 'SCRIPT') {
                $tags->set_attribute('type', 'text/plain');
                $tags->set_attribute('data-seopulse-name', $name);
                continue;
            }

            $tags->remove_attribute('data-src');
            $tags->remove_attribute('data-lazy-src');

            // The explanation is read by the banner script: a sandbox would forbid it.
            $sandbox = $tags->get_attribute('sandbox');

            if ($sandbox !== null) {
                $tags->set_attribute('data-seopulse-sandbox', is_string($sandbox) ? $sandbox : '');
                $tags->remove_attribute('sandbox');
            }

            $tags->set_attribute('srcdoc', self::placeholder($name, self::publicPage($url)));
        }

        return $tags->get_updated_html();
    }

    /**
     * Page of a video on its provider's site, for visitors who prefer not to display it here.
     */
    public static function publicPage(string $url): string
    {
        $patterns = [
            '~(?:youtube(?:-nocookie)?\.com/embed/|youtube\.com/watch\?v=|youtu\.be/)([A-Za-z0-9_-]{11})~' => 'https://www.youtube.com/watch?v=%s',
            '~player\.vimeo\.com/video/([0-9]+)~' => 'https://vimeo.com/%s',
            '~dailymotion\.com/embed/video/([A-Za-z0-9]+)~' => 'https://www.dailymotion.com/video/%s',
        ];

        foreach ($patterns as $pattern => $page) {
            if (preg_match($pattern, $url, $found) === 1) {
                return sprintf($page, $found[1]);
            }
        }

        return '';
    }

    /** Text without the characters that would need escaping twice inside "srcdoc". */
    private static function plain(string $text): string
    {
        return str_replace(["'", '"', '<', '>', '&'], ['’', '’', '', '', '+'], $text);
    }

    /** Document shown in a held back frame. The button only appears once the script can act on it. */
    private static function placeholder(string $name, string $page): string
    {
        $message = sprintf(
            /* translators: %s: name of the service, such as YouTube */
            __('This content comes from %s. If you display it, this service can set trackers on your device.', 'seopulse'),
            $name,
        );
        $link = $page === ''
            ? ''
            : '<a href="' . $page . '" target="_blank" rel="noopener noreferrer">' . self::plain(sprintf(
                /* translators: %s: name of the service, such as YouTube */
                __('Open on %s', 'seopulse'),
                $name,
            )) . '</a>';

        return '<!DOCTYPE html><html lang="' . preg_replace('/[^A-Za-z0-9-]/', '', (string) get_bloginfo('language')) . '">'
            . '<meta charset="utf-8"><title>' . $name . '</title>'
            . '<style>body{margin:0;min-height:100vh;display:flex;background:#f5f5f7;color:#1d1d1f;font:14px/1.4 system-ui,sans-serif}'
            . 'main{margin:auto;padding:8px;max-width:32em;text-align:center}p{margin:0 0 8px}'
            . 'button{font:600 14px system-ui,sans-serif;padding:8px 16px;border:0;border-radius:8px;background:#0066cc;color:#fff;cursor:pointer}'
            . 'a{display:block;margin-top:8px;color:#0057ad}</style>'
            . '<main><p>' . self::plain($message) . '</p>'
            . '<button type="button" hidden>' . self::plain(__('Show this content', 'seopulse')) . '</button>'
            . $link . '</main></html>';
    }
}
