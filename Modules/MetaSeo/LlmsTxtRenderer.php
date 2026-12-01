<?php

/**
 * llms.txt renderer for SEOPulse
 *
 * Serves a virtual /llms.txt file (llmstxt.org format) generated from the
 * site content: H1 with the site name, blockquote summary, optional details,
 * then one H2 section per selected post type with a list of links.
 *
 * Noindex, password-protected and non-public content is never listed.
 * The output is cached in a transient and flushed when content changes.
 *
 * If a physical llms.txt exists at the site root, the web server serves it
 * directly and this renderer is never reached.
 *
 * Settings (stored in the seopulse_meta_seo_global option):
 *  - llms_txt_enabled     bool      Master toggle.
 *  - llms_txt_summary     string    Blockquote summary (defaults to the site tagline).
 *  - llms_txt_details     string    Optional paragraphs shown under the summary.
 *  - llms_txt_post_types  string[]  Post types to list (defaults to page + post).
 *  - llms_txt_limit       int       Max links per post type (default 50, max 500).
 *
 * @package SEOPulse\Modules\MetaSeo
 * @since 1.9.2
 */

declare(strict_types=1);

namespace SEOPulse\Modules\MetaSeo;

if (!defined('ABSPATH')) {
    exit;
}

use SEOPulse\Core\Constants\Options;
use SEOPulse\Core\Contracts\ExecuteHooks;

/**
 * LlmsTxtRenderer class
 */
class LlmsTxtRenderer implements ExecuteHooks
{
    /** Transient holding the generated file. */
    private const CACHE_KEY = 'seopulse_llms_txt';

    /** Cache lifetime in seconds (12 hours). */
    private const CACHE_TTL = 43200;

    /** Per-post meta key holding the Meta SEO fields (robots, ...). */
    private const POST_META_KEY = '_seopulse_meta_seo';

    private const DEFAULT_LIMIT = 50;
    private const MAX_LIMIT     = 500;

    /**
     * Registers WordPress hooks.
     */
    public function hooks(): void
    {
        add_action('parse_request', [$this, 'maybe_serve'], 1);

        // Cache invalidation (cheap, so always registered).
        add_action('transition_post_status', [$this, 'flush_cache']);
        add_action('deleted_post', [$this, 'flush_cache']);
        add_action('added_post_meta', [$this, 'maybe_flush_on_meta'], 10, 3);
        add_action('updated_post_meta', [$this, 'maybe_flush_on_meta'], 10, 3);
        add_action('update_option_' . Options::META_SEO_GLOBAL, [$this, 'flush_cache']);
    }

    /**
     * Whether llms.txt generation is enabled in settings.
     */
    public static function is_enabled(): bool
    {
        return !empty(self::get_settings()['llms_txt_enabled']);
    }

    /**
     * Serves /llms.txt when requested.
     */
    public function maybe_serve(): void
    {
        if (!self::is_enabled() || !$this->is_llms_request()) {
            return;
        }

        $body = $this->get_content();

        status_header(200);
        header('Content-Type: text/plain; charset=utf-8');
        header('X-Robots-Tag: noindex, follow');
        header('Cache-Control: public, max-age=3600');

        echo $body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- plain text, built from escaped/cleaned parts.
        exit;
    }

    /**
     * Deletes the cached file.
     */
    public function flush_cache(): void
    {
        delete_transient(self::CACHE_KEY);
    }

    /**
     * Flushes the cache when the Meta SEO post meta changes (e.g. noindex toggled).
     *
     * @param int $meta_id Meta row ID.
     * @param int $object_id Post ID.
     * @param string $meta_key Meta key.
     */
    public function maybe_flush_on_meta(int $meta_id, int $object_id, string $meta_key): void
    {
        if ($meta_key === self::POST_META_KEY) {
            $this->flush_cache();
        }
    }

    /**
     * Whether the current request targets the site's /llms.txt.
     */
    private function is_llms_request(): bool
    {
        $uri      = isset($_SERVER['REQUEST_URI']) ? (string) wp_unslash($_SERVER['REQUEST_URI']) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- compared, never output.
        $path     = (string) wp_parse_url($uri, PHP_URL_PATH);
        $expected = (string) wp_parse_url(home_url('/llms.txt'), PHP_URL_PATH);

        return $expected !== '' && $path === $expected;
    }

    /**
     * Returns the file content (cached).
     */
    private function get_content(): string
    {
        $cached = get_transient(self::CACHE_KEY);

        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        $content = $this->build_content();
        set_transient(self::CACHE_KEY, $content, self::CACHE_TTL);

        return $content;
    }

    /**
     * Builds the llms.txt content.
     */
    private function build_content(): string
    {
        $settings = self::get_settings();

        $name = $this->clean((string) get_bloginfo('name'));
        if ($name === '') {
            $name = $this->clean((string) wp_parse_url(home_url(), PHP_URL_HOST));
        }

        $summary = $this->clean((string) ($settings['llms_txt_summary'] ?? ''));
        if ($summary === '') {
            $summary = $this->clean((string) get_bloginfo('description'));
        }

        $lines = ['# ' . $name, ''];

        if ($summary !== '') {
            $lines[] = '> ' . $summary;
            $lines[] = '';
        }

        // Details: free text, headings are not allowed by the spec at this level.
        $details = trim((string) ($settings['llms_txt_details'] ?? ''));
        $details = trim((string) preg_replace('/^\s*#+\s?/m', '', $details));
        if ($details !== '') {
            $lines[] = $details;
            $lines[] = '';
        }

        foreach ($this->get_post_types() as $post_type) {
            $object = get_post_type_object($post_type);
            if (!$object) {
                continue;
            }

            $items = $this->get_items($post_type, $this->get_limit());
            if ($items === []) {
                continue;
            }

            $lines[] = '## ' . $this->clean((string) $object->labels->name);
            $lines[] = '';
            foreach ($items as $item) {
                $lines[] = $item;
            }
            $lines[] = '';
        }

        $content = rtrim(implode("\n", $lines)) . "\n";

        /**
         * Filters the generated llms.txt content.
         *
         * @since 1.9.2
         * @param string $content Markdown content.
         */
        return (string) apply_filters('seopulse_llms_txt_content', $content);
    }

    /**
     * Returns the markdown list items for a post type.
     *
     * @return string[]
     */
    private function get_items(string $post_type, int $limit): array
    {
        $hierarchical = is_post_type_hierarchical($post_type);

        $posts = get_posts([
            'post_type'           => $post_type,
            'post_status'         => 'publish',
            'has_password'        => false,
            'posts_per_page'      => $limit,
            'orderby'             => $hierarchical
                ? ['menu_order' => 'ASC', 'title' => 'ASC']
                : ['date' => 'DESC'],
            'no_found_rows'       => true,
            // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- bounded by posts_per_page, result is cached.
            'meta_query'          => [
                'relation' => 'OR',
                [
                    'key'     => self::POST_META_KEY,
                    'compare' => 'NOT EXISTS',
                ],
                [
                    'key'     => self::POST_META_KEY,
                    'value'   => 'noindex',
                    'compare' => 'NOT LIKE',
                ],
            ],
        ]);

        $items = [];

        foreach ($posts as $post) {
            if (!$post instanceof \WP_Post) {
                continue;
            }

            /**
             * Filters whether a post is listed in llms.txt.
             *
             * @since 1.9.2
             * @param bool $include Whether to list the post.
             * @param \WP_Post $post The post.
             */
            if (!apply_filters('seopulse_llms_txt_include_post', true, $post)) {
                continue;
            }

            $url = get_permalink($post);
            if (!$url) {
                continue;
            }

            $title = $this->clean(get_the_title($post));
            if ($title === '') {
                $title = __('Untitled', 'seopulse');
            }
            $title = str_replace(['[', ']'], ['\\[', '\\]'], $title);
            $url   = str_replace(['(', ')'], ['%28', '%29'], esc_url_raw($url));

            $line = '- [' . $title . '](' . $url . ')';

            $note = $this->clean($post->post_excerpt);
            if ($note !== '') {
                $line .= ': ' . mb_strimwidth($note, 0, 160, '…', 'UTF-8');
            }

            $items[] = $line;
        }

        return $items;
    }

    /**
     * Post types to list (public ones only).
     *
     * @return string[]
     */
    private function get_post_types(): array
    {
        $types = self::get_settings()['llms_txt_post_types'] ?? [];

        if (!is_array($types) || $types === []) {
            $types = ['page', 'post'];
        }

        $types = array_map('sanitize_key', $types);

        return array_values(array_filter(
            $types,
            static fn (string $type): bool => post_type_exists($type) && is_post_type_viewable($type),
        ));
    }

    /**
     * Max number of links per post type.
     */
    private function get_limit(): int
    {
        $limit = (int) (self::get_settings()['llms_txt_limit'] ?? self::DEFAULT_LIMIT);

        return max(1, min($limit, self::MAX_LIMIT));
    }

    /**
     * Strips tags and entities and collapses whitespace to a single line.
     */
    private function clean(string $text): string
    {
        $text = html_entity_decode(wp_strip_all_tags($text), ENT_QUOTES, 'UTF-8');

        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    /**
     * Global Meta SEO settings.
     *
     * @return array<string, mixed>
     */
    private static function get_settings(): array
    {
        return (array) get_option(Options::META_SEO_GLOBAL, []);
    }
}
