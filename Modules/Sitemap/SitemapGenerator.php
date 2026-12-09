<?php

/**
 * Sitemap Generator
 *
 * Handles XML sitemaps and robots.txt generation
 *
 * @package SEOPulse\Modules\Sitemap
 * @since 1.0.0
 */

declare(strict_types=1);

namespace SEOPulse\Modules\Sitemap;

use SEOPulse\Core\Cache\ObjectCache;
use SEOPulse\Modules\I18n\LanguageDetector;
use SEOPulse\Modules\I18n\Multilingual;
use SEOPulse\Modules\MetaSeo\Headless\AlternatesProvider;

/**
 * SitemapGenerator class
 */
class SitemapGenerator
{
    /**
     * Cache key
     */
    private const CACHE_KEY = 'sitemap_cache';

    /**
     * Cache duration (24 hours)
     */
    private const CACHE_DURATION = 86400;
    private const POSTS_PER_SITEMAP = 500;
    private const TERMS_PER_SITEMAP = 500;
    private const IMAGE_POSTS_PER_SITEMAP = 500;
    private const MAX_SITEMAP_URLS = 50000;
    /** Keep a 1 MiB safety margin below the protocol's 50 MiB uncompressed XML ceiling. */
    private const MAX_SITEMAP_XML_BYTES = 49 * 1024 * 1024;
    private const MAX_SITEMAP_INDEX_ENTRIES = 50000;
    private const MAX_SITEMAP_INDEX_XML_BYTES = 49 * 1024 * 1024;

    /** Whether the sitemap index had to be truncated to the protocol limit. */
    private bool $sitemapIndexTruncated = false;

    /**
     * Static cache for options
     *
     * @var array|null
     */
    private static ?array $options = null;

    /**
     * Shared indexability policy used by all sitemap providers.
     */
    private SitemapIndexability $indexability;

    public function __construct(?SitemapIndexability $indexability = null)
    {
        $this->indexability = $indexability ?? new SitemapIndexability();
    }

    /**
     * Media extractor (images and videos)
     *
     * @var SitemapMedia|null
     */
    private ?SitemapMedia $media = null;

    /**
     * Returns the media extractor
     *
     * @return SitemapMedia
     */
    private ?SitemapAuthors $authors = null;

    private function authors(): SitemapAuthors
    {
        return $this->authors ??= new SitemapAuthors();
    }

    private function media(): SitemapMedia
    {
        return $this->media ??= new SitemapMedia();
    }

    /**
     * Language alternates provider
     *
     * @var AlternatesProvider|null
     */
    private ?AlternatesProvider $alternates = null;

    /**
     * Returns the language alternates provider
     *
     * @return AlternatesProvider
     */
    private function alternates(): AlternatesProvider
    {
        return $this->alternates ??= new AlternatesProvider();
    }

    /**
     * Returns the XSL stylesheet URL
     *
     * @return string
     */
    private function get_xsl_url(): string
    {
        return SEOPULSE_PLUGIN_URL . 'Modules/Sitemap/assets/xsl/sitemap-style.xsl';
    }

    /**
     * Returns the xml-stylesheet processing instruction
     *
     * @return string
     */
    private function get_xsl_processing_instruction(): string
    {
        return '<?xml-stylesheet type="text/xsl" href="' . esc_url($this->get_xsl_url()) . '"?>' . "\n";
    }

    /**
     * Adds rewrite rules
     *
     * @return void
     */
    public function add_rewrite_rules(): void
    {
        $options        = $this->get_options();
        $disable_native = !empty($options['disable_wp_core_sitemaps']);

        if ($disable_native) {
            add_rewrite_rule('^sitemap\.xml$', 'index.php?seopulse_sitemap=index', 'top');
            add_rewrite_rule('^sitemap-([^/]+?)-([0-9]+)\.xml$', 'index.php?seopulse_sitemap=$matches[1]&paged=$matches[2]', 'top');
            add_rewrite_tag('%seopulse_sitemap%', '([^&]+)');
            add_rewrite_tag('%paged%', '([0-9]+)');
        }

        // Robots.txt rule (always active)
        add_rewrite_rule('^robots\.txt$', 'index.php?seopulse_robots=1', 'top');
        add_rewrite_tag('%seopulse_robots%', '([0-9]+)');
    }

    /**
     * Handles sitemap requests
     *
     * @return void
     */
    public function handle_sitemap_request(): void
    {
        $options        = $this->get_options();
        $disable_native = !empty($options['disable_wp_core_sitemaps']);

        if (!$disable_native) {
            return;
        }

        $sitemap_type = get_query_var('seopulse_sitemap');

        if (empty($sitemap_type)) {
            return;
        }

        // Security: Validate sitemap type against whitelist
        $allowed_types   = $this->get_allowed_sitemap_types();
        $allowed_types[] = 'index';

        if (!in_array($this->split_language((string) $sitemap_type)[0], $allowed_types, true)) {
            return;
        }

        // Set appropriate headers
        status_header(200);
        header('Content-Type: application/xml; charset=utf-8');
        header('X-Robots-Tag: noindex, follow');

        if ($sitemap_type === 'index') {
            echo $this->generate_sitemap_index(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        } else {
            $paged = absint(get_query_var('paged', 1));
            echo $this->generate_sitemap($sitemap_type, $paged); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        }

        exit;
    }

    /**
     * Handles robots.txt requests
     *
     * @return void
     */
    public function handle_robots_request(): void
    {
        $robots = get_query_var('seopulse_robots');

        if (empty($robots)) {
            return;
        }

        status_header(200);
        header('Content-Type: text/plain; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        // text/plain body: HTML escaping would corrupt directives (&, <, >) and is not an XSS
        // protection here; nosniff prevents the browser from reinterpreting it as HTML.
        echo $this->get_robots_body(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- text/plain + nosniff.
        exit;
    }

    /**
     * Whether a physical robots.txt may be read or written.
     *
     * A multisite network shares one document root: the file would be served for every site with
     * the sitemap URL of whichever site wrote it last (ADM-02). Each site then uses its virtual
     * robots.txt. The filter lets a network with one domain per document root opt back in.
     */
    public static function physical_robots_allowed(): bool
    {
        return (bool) apply_filters('seopulse_physical_robots_allowed', !is_multisite());
    }

    /**
     * Raw robots.txt body: the physical file when readable, otherwise the generated one.
     *
     * Never HTML-escaped (BUG-01): the response is text/plain.
     *
     * @return string
     */
    public function get_robots_body(): string
    {
        $robots_file = ABSPATH . 'robots.txt';

        if (self::physical_robots_allowed() && is_file($robots_file) && is_readable($robots_file)) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
            $content = file_get_contents($robots_file);

            if (is_string($content)) {
                return $content;
            }
        }

        return $this->generate_robots_txt();
    }

    /**
     * Disable the native WordPress sitemap module if the option is enabled.
     *
     * Must execute before wp_sitemaps_get_server() runs
     * on 'init' (priority 10 by default), otherwise WP_Sitemaps::init() will still
     * redirect /sitemap.xml -> /wp-sitemap.xml on template_redirect.
     *
     * @return void
     */
    public function maybe_disable_core_sitemaps(): void
    {
        $options = $this->get_options();

        if (!empty($options['disable_wp_core_sitemaps'])) {
            add_filter('wp_sitemaps_enabled', '__return_false');
        }
    }

    /**
     * Generates the sitemap index
     *
     * @return string XML content
     */
    public function generate_sitemap_index(): string
    {
        $cache_key = self::CACHE_KEY . '_index';
        $cached    = ObjectCache::get($cache_key, 'sitemap');

        if (is_string($cached) && $cached !== '' && !$this->is_debug_mode()) {
            return $cached;
        }

        $xml  = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
        $xml .= $this->get_xsl_processing_instruction();
        $xml .= '<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";

        $sitemaps = $this->get_sitemap_list();

        $index_footer = '</sitemapindex>';
        foreach ($sitemaps as $sitemap) {
            $entry = '<sitemap>' . "\n";
            $entry .= '  <loc>' . esc_url($sitemap['loc']) . '</loc>' . "\n";
            if (isset($sitemap['lastmod'])) {
                $entry .= '  <lastmod>' . esc_xml($sitemap['lastmod']) . '</lastmod>' . "\n";
            }
            $entry .= '</sitemap>' . "\n";
            if (strlen($xml) + strlen($entry) + strlen($index_footer) > self::MAX_SITEMAP_INDEX_XML_BYTES) {
                $this->sitemapIndexTruncated = true;
                break;
            }
            $xml .= $entry;
        }

        $xml .= $index_footer;
        if ($this->sitemapIndexTruncated) {
            do_action('seopulse_sitemap_index_truncated', self::MAX_SITEMAP_INDEX_ENTRIES);
        }

        ObjectCache::set($cache_key, $xml, 'sitemap', self::CACHE_DURATION);

        return $xml;
    }

    /**
     * Generates an individual sitemap
     *
     * @param string $type Sitemap type
     * @param int $paged Page number
     * @return string XML content
     */
    public function generate_sitemap(string $type, int $paged = 1): string
    {
        $paged = max(1, $paged);
        $cache_key = self::CACHE_KEY . "_{$type}_{$paged}";
        $cached = ObjectCache::get($cache_key, 'sitemap');

        if (is_string($cached) && $cached !== '' && !$this->is_debug_mode()) {
            return $cached;
        }

        $urls = $this->get_packed_sitemap_page($type, $paged);
        $xml = $this->get_sitemap_xml_header($type);

        foreach ($urls as $url_data) {
            $xml .= $this->render_url_entry($url_data, $type);
        }

        $xml .= '</urlset>';

        // The packer accounts for the complete XML document, including its header/footer.
        if (strlen($xml) > self::MAX_SITEMAP_XML_BYTES) {
            do_action('seopulse_sitemap_size_limit_exceeded', $type, $paged, strlen($xml));
            // Fail closed rather than returning an invalid, over-limit sitemap.
            $xml = $this->get_sitemap_xml_header($type) . '</urlset>';
        }

        ObjectCache::set($cache_key, $xml, 'sitemap', self::CACHE_DURATION);

        return $xml;
    }

    /** Build the XML declaration and namespaces for a sitemap type. */
    private function get_sitemap_xml_header(string $type): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
        $xml .= $this->get_xsl_processing_instruction();
        $xml .= '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"';

        $options = $this->get_options();
        [$base_type] = $this->split_language($type);
        if (!empty($options['include_images']) || $base_type === 'images') {
            $xml .= "\n" . '        xmlns:image="http://www.google.com/schemas/sitemap-image/1.1"';
        }
        if ($base_type === 'videos') {
            $xml .= "\n" . '        xmlns:video="http://www.google.com/schemas/sitemap-video/1.1"';
        }
        if (Multilingual::is_active()) {
            $xml .= "\n" . '        xmlns:xhtml="http://www.w3.org/1999/xhtml"';
        }

        return $xml . '>' . "\n";
    }

    /** Render one URL node exactly as it is emitted in a sitemap. */
    private function render_url_entry(array $url_data, string $type): string
    {
        $xml = '<url>' . "\n";
        $xml .= '  <loc>' . esc_url($url_data['loc']) . '</loc>' . "\n";
        foreach (['lastmod', 'changefreq', 'priority'] as $field) {
            if (isset($url_data[$field])) {
                $xml .= '  <' . $field . '>' . esc_xml((string) $url_data[$field]) . '</' . $field . '>' . "\n";
            }
        }
        foreach ($url_data['alternates'] ?? [] as $alternate) {
            $xml .= '  <xhtml:link rel="alternate" hreflang="' . esc_attr($alternate['hreflang']) . '" href="' . esc_url($alternate['url']) . '" />' . "\n";
        }

        $options = $this->get_options();
        [$base_type] = $this->split_language($type);
        $include_images = !empty($options['include_images']) || $base_type === 'images';
        if ($include_images) {
            foreach ($url_data['images'] ?? [] as $image) {
                if (empty($image['loc'])) {
                    continue;
                }
                $xml .= '  <image:image>' . "\n";
                $xml .= '    <image:loc>' . esc_url($image['loc']) . '</image:loc>' . "\n";
                $xml .= '  </image:image>' . "\n";
            }
        }
        foreach ($url_data['videos'] ?? [] as $video) {
            $xml .= $this->render_video($video);
        }

        return $xml . '</url>' . "\n";
    }

    /** Return the maximum URL-node size after reserving the complete document wrapper. */
    private function get_max_url_entry_bytes(string $type): int
    {
        $wrapper_bytes = strlen($this->get_sitemap_xml_header($type)) + strlen('</urlset>');

        return max(0, self::MAX_SITEMAP_XML_BYTES - $wrapper_bytes);
    }

    /** Keep a single pathological URL node within the complete XML byte ceiling. */
    private function fit_url_data_to_size(array $url_data, string $type, ?int $max_entry_bytes = null): ?array
    {
        $max_entry_bytes ??= $this->get_max_url_entry_bytes($type);
        if (strlen($this->render_url_entry($url_data, $type)) <= $max_entry_bytes) {
            return $url_data;
        }

        // Optional enrichments can be removed, but the canonical URL itself must not be altered.
        unset($url_data['images'], $url_data['videos'], $url_data['alternates']);
        if (strlen($this->render_url_entry($url_data, $type)) > $max_entry_bytes) {
            $url_data = ['loc' => (string) ($url_data['loc'] ?? '')];
        }

        if (strlen($this->render_url_entry($url_data, $type)) > $max_entry_bytes) {
            // No valid representation can fit; make the omission observable rather than
            // allowing generate_sitemap() to replace the entire page with an empty urlset.
            do_action(
                'seopulse_sitemap_url_omitted_oversize',
                $type,
                $url_data['loc'] ?? '',
                strlen($this->render_url_entry($url_data, $type)),
            );

            return null;
        }

        do_action('seopulse_sitemap_url_metadata_trimmed', $type, $url_data['loc'] ?? '');

        return $url_data;
    }

    /**
     * Return a page of URL entries packed by their final serialized XML size.
     * Candidate batches are streamed one at a time; the complete URL set is never held in memory.
     *
     * @return array<int, array<string, mixed>>
     */
    private function get_packed_sitemap_page(string $type, int $requested_page): array
    {
        $packer = new SitemapXmlPacker(self::MAX_SITEMAP_XML_BYTES, self::MAX_SITEMAP_URLS);
        $header = $this->get_sitemap_xml_header($type);
        $footer = '</urlset>';

        return $packer->getPage(
            $this->iterate_packed_url_data($type),
            fn (array $url_data): string => $this->render_url_entry($url_data, $type),
            $header,
            $footer,
            $requested_page,
        );
    }

    /** Stream candidate URL data after applying the per-entry size safeguard. */
    private function iterate_packed_url_data(string $type): \Generator
    {
        $candidate_pages = $this->get_candidate_page_count($type);
        for ($candidate_page = 1; $candidate_page <= $candidate_pages; $candidate_page++) {
            foreach ($this->get_urls_by_type($type, $candidate_page) as $url_data) {
                $url_data = $this->fit_url_data_to_size($url_data, $type);
                if ($url_data !== null) {
                    yield $url_data;
                }
            }
        }
    }

    /** Count candidate batches for a route; filtering is applied while packing actual URL nodes. */
    private function get_candidate_page_count(string $type): int
    {
        $options = $this->get_options();
        [$base_type, $lang] = $this->split_language($type);
        $allowed_types = $this->get_allowed_sitemap_types();
        $post_types = $this->get_sitemap_post_types($options, $allowed_types);
        $taxonomies = $this->get_sitemap_taxonomies($options, $allowed_types, $post_types);

        if ($base_type === 'authors') {
            return $this->authors()->enabled($options) ? $this->authors()->pages($post_types) : 0;
        }
        if ($base_type === 'videos') {
            return (int) ceil($this->media()->countVideoPosts($post_types) / SitemapMedia::VIDEO_POSTS_PER_PAGE);
        }
        if ($base_type === 'images') {
            $count = 0;
            foreach ($post_types as $post_type) {
                $count += $this->get_published_post_count($post_type, $lang);
            }

            return (int) ceil($count / self::IMAGE_POSTS_PER_SITEMAP);
        }
        if ($base_type === 'categories' || $base_type === 'tags' || isset($taxonomies[$base_type])) {
            $taxonomy = $base_type === 'categories' ? 'category' : ($base_type === 'tags' ? 'post_tag' : $base_type);

            return isset($taxonomies[$taxonomy]) ? (int) ceil($this->get_public_term_count($taxonomy, $lang) / self::TERMS_PER_SITEMAP) : 0;
        }

        $post_type = $base_type === 'posts' ? 'post' : ($base_type === 'pages' ? 'page' : $base_type);

        return in_array($post_type, $post_types, true)
            ? (int) ceil($this->get_published_post_count($post_type, $lang) / self::POSTS_PER_SITEMAP)
            : 0;
    }

    /** Count the actual packed sitemap pages without retaining URL entries in memory. */
    private function get_packed_sitemap_page_count(string $type): int
    {
        $cache_key = self::CACHE_KEY . '_page_count_' . md5($type);
        $cached = ObjectCache::get($cache_key, 'sitemap');
        if (is_int($cached) && $cached >= 0 && !$this->is_debug_mode()) {
            return $cached;
        }

        $packer = new SitemapXmlPacker(self::MAX_SITEMAP_XML_BYTES, self::MAX_SITEMAP_URLS);
        $total_pages = $packer->countPages(
            $this->iterate_packed_url_data($type),
            fn (array $url_data): string => $this->render_url_entry($url_data, $type),
            $this->get_sitemap_xml_header($type),
            '</urlset>',
        );

        ObjectCache::set($cache_key, $total_pages, 'sitemap', self::CACHE_DURATION);

        return $total_pages;
    }

    /**
     * Generates the robots.txt content
     *
     * @return string robots.txt content
     */
    public function generate_robots_txt(): string
    {
        $options = $this->get_options();

        // If custom_robots is set, it holds the full robots.txt content — use it verbatim.
        if (!empty($options['custom_robots'])) {
            $content = trim($options['custom_robots']) . "\n";

            return apply_filters('seopulse_robots_txt', $content);
        }

        // No custom content: build the default auto-generated robots.txt.
        $content  = "User-agent: *\n";
        $content .= "Disallow: /wp-admin/\n";
        $content .= "Disallow: /wp-includes/\n";
        $content .= "Allow: /wp-admin/admin-ajax.php\n";
        $content .= "\n";
        $content .= 'Sitemap: ' . $this->get_sitemap_url() . "\n";

        return apply_filters('seopulse_robots_txt', $content);
    }

    /**
     * Adds entries to robots.txt
     *
     * @param string $output Current content
     * @param string $public Public flag
     * @return string Modified content
     */
    public function add_robots_entries(string $output, string $public): string
    {
        if ('1' !== $public) {
            return $output;
        }

        $output .= "\nSitemap: " . $this->get_sitemap_url() . "\n";

        $options = $this->get_options();
        if (!empty($options['custom_robots'])) {
            $output .= "\n" . $options['custom_robots'] . "\n";
        }

        return $output;
    }

    /**
     * Clears the cache
     *
     * @return void
     */
    public function clear_cache(): void
    {
        ObjectCache::flush_group('sitemap');

        // Reset static cache and notify other sitemap providers (e.g. News).
        self::$options = null;
        do_action('seopulse_sitemap_clear_cache');
    }

    /**
     * Retrieves options
     *
     * @return array Options
     */
    private function get_options(): array
    {
        if (self::$options === null) {
            self::$options = get_option('seopulse_sitemap_settings', []);
        }

        return self::$options;
    }

    /**
     * Retrieves the sitemap URL
     *
     * @return string Sitemap URL
     */
    private function get_sitemap_url(): string
    {
        $options        = $this->get_options();
        $disable_native = !empty($options['disable_wp_core_sitemaps']);

        return $disable_native ? home_url('/sitemap.xml') : home_url('/wp-sitemap.xml');
    }

    /**
     * Retrieves allowed sitemap types
     *
     * @return array Allowed types
     */
    private function get_allowed_sitemap_types(): array
    {
        $allowed = ['posts', 'pages', 'categories', 'tags', 'images', 'videos', 'authors'];

        // Add custom post types
        $post_types = get_post_types(
            [
                'public'   => true,
                '_builtin' => false,
            ],
        );
        foreach ($post_types as $pt) {
            $allowed[] = sanitize_key($pt);
        }

        $taxonomies = get_taxonomies(
            [
                'public'             => true,
                'publicly_queryable' => true,
            ],
            'names',
        );
        foreach ($taxonomies as $taxonomy) {
            if (in_array($taxonomy, ['category', 'post_tag'], true)) {
                continue;
            }

            $allowed[] = sanitize_key($taxonomy);
        }

        return apply_filters('seopulse_allowed_sitemap_types', array_values(array_unique($allowed)));
    }

    /**
     * Retrieves the sitemap list for the index
     *
     * @return array Sitemap list
     */
    private function get_sitemap_list(): array
    {
        $options = $this->get_options();
        $sitemaps = [];
        $this->sitemapIndexTruncated = false;
        $languages = Multilingual::is_active() ? array_keys(Multilingual::languages()) : [''];
        if ($languages === []) {
            $languages = [''];
        }

        $allowed_types = $this->get_allowed_sitemap_types();
        $post_types = $this->get_sitemap_post_types($options, $allowed_types);
        $enabled_taxonomies = $this->get_sitemap_taxonomies($options, $allowed_types, $post_types);

        foreach ($languages as $lang) {
            foreach ($post_types as $post_type) {
                $count = $this->get_published_post_count($post_type, (string) $lang);
                $slug = $post_type === 'post'
                    ? 'posts'
                    : ($post_type === 'page' ? 'pages' : sanitize_key($post_type));
                $route = $slug . ($lang !== '' ? '-' . sanitize_key((string) $lang) : '');
                $pages = $count > 0 ? $this->get_packed_sitemap_page_count($route) : 0;

                if ($pages > 0) {
                    $this->append_sitemap_pages($sitemaps, $slug, $pages, (string) $lang);
                }
            }

            // Count the entries that survive indexability and canonical filters.
            foreach ($enabled_taxonomies as $taxonomy => $slug) {
                $pages = $this->get_packed_sitemap_page_count($slug . ($lang !== '' ? '-' . sanitize_key((string) $lang) : ''));

                if ($pages > 0) {
                    $this->append_sitemap_pages($sitemaps, $slug, $pages, (string) $lang);
                }
            }

            // The image sitemap contains page URLs with nested image:image nodes.
            if ($this->is_enabled('images', $options) && in_array('images', $allowed_types, true)) {
                $pages = $this->get_packed_sitemap_page_count('images' . ($lang !== '' ? '-' . sanitize_key((string) $lang) : ''));

                if ($pages > 0) {
                    $this->append_sitemap_pages($sitemaps, 'images', $pages, (string) $lang);
                }
            }
        }

        // Author sitemap: global, only while author archives are worth indexing (SEO-05).
        if (in_array('authors', $allowed_types, true) && $this->authors()->enabled($options)) {
            $this->append_sitemap_pages($sitemaps, 'authors', $this->get_packed_sitemap_page_count('authors'));
        }

        // Video sitemaps are global (not split by language) and use their own batch size.
        if ($this->is_enabled('videos', $options) && in_array('videos', $allowed_types, true)) {
            $video_pages = $this->get_packed_sitemap_page_count('videos');
            $this->append_sitemap_pages($sitemaps, 'videos', $video_pages);
        }

        $sitemaps = apply_filters('seopulse_sitemap_list', $sitemaps);
        if (!is_array($sitemaps)) {
            return [];
        }

        $sitemaps = array_values(
            array_filter(
                $sitemaps,
                static fn ($sitemap): bool => is_array($sitemap)
                    && isset($sitemap['loc'])
                    && is_string($sitemap['loc'])
                    && $sitemap['loc'] !== '',
            ),
        );

        // A provider/filter may contribute a URL already generated by the core list.
        // Keep the first occurrence so the index references every child exactly once.
        $seen_locations = [];
        $sitemaps = array_values(
            array_filter(
                $sitemaps,
                static function (array $sitemap) use (&$seen_locations): bool {
                    $location = $sitemap['loc'];
                    if (isset($seen_locations[$location])) {
                        return false;
                    }
                    $seen_locations[$location] = true;

                    return true;
                },
            ),
        );

        if (count($sitemaps) > self::MAX_SITEMAP_INDEX_ENTRIES) {
            $this->sitemapIndexTruncated = true;
            $sitemaps = array_slice($sitemaps, 0, self::MAX_SITEMAP_INDEX_ENTRIES);
        }

        return $sitemaps;
    }

    /** Append numbered sitemap URLs, respecting the sitemap-index entry limit. */
    private function append_sitemap_pages(array &$sitemaps, string $slug, int $pages, string $lang = ''): void
    {
        $language_suffix = $lang !== '' ? '-' . sanitize_key($lang) : '';

        for ($page = 1; $page <= $pages; $page++) {
            if (count($sitemaps) >= self::MAX_SITEMAP_INDEX_ENTRIES) {
                $this->sitemapIndexTruncated = true;

                return;
            }

            $sitemaps[] = [
                'loc' => home_url('/sitemap-' . $slug . $language_suffix . '-' . $page . '.xml'),
            ];
        }
    }

    /** Count published, non-password posts for one post type and language. */
    private function get_published_post_count(string $post_type, string $lang = ''): int
    {
        $args = [
            'post_type'              => $post_type,
            'post_status'            => 'publish',
            'has_password'           => false,
            'posts_per_page'         => 1,
            'fields'                 => 'ids',
            'no_found_rows'          => false,
            'update_post_meta_cache' => false,
            'update_post_term_cache' => false,
        ];

        if ($lang !== '') {
            $args = array_merge($args, Multilingual::query_args($lang));
        }

        return Multilingual::with_language(
            $lang,
            static function () use ($args): int {
                $query = new \WP_Query($args);

                return max(0, (int) $query->found_posts);
            },
        );
    }

    /** Count non-empty public terms for one taxonomy and language. */
    private function get_public_term_count(string $taxonomy, string $lang = ''): int
    {
        $args = [
            'taxonomy'   => $taxonomy,
            'hide_empty' => true,
            'fields'     => 'count',
        ];

        if ($lang !== '') {
            $args = array_merge($args, Multilingual::query_args($lang));
        }

        $count = Multilingual::with_language($lang, static fn () => get_terms($args));

        return is_wp_error($count) ? 0 : max(0, (int) $count);
    }

    /**
     * Returns public taxonomies attached to at least one enabled sitemap post type.
     *
     * The built-in category and post_tag taxonomies keep their legacy URL slugs.
     * Other taxonomies use their registered taxonomy name as the sitemap slug.
     *
     * @param array $options Sitemap settings
     * @param array $allowed_types Allowed sitemap route slugs
     * @param array $enabled_post_types Enabled public post types
     * @return array<string, string> Taxonomy name => sitemap slug
     */
    private function get_sitemap_taxonomies(array $options, array $allowed_types, array $enabled_post_types): array
    {
        $taxonomies = get_taxonomies(
            [
                'public'             => true,
                'publicly_queryable' => true,
            ],
            'objects',
        );
        $enabled = [];

        foreach ($taxonomies as $taxonomy) {
            $name = (string) $taxonomy->name;
            $slug = match ($name) {
                'category' => 'categories',
                'post_tag' => 'tags',
                default    => sanitize_key($name),
            };

            if (!$this->is_enabled($name, $options) || !in_array($slug, $allowed_types, true)) {
                continue;
            }

            $object_types = array_intersect((array) $taxonomy->object_type, $enabled_post_types);
            if ($object_types === []) {
                continue;
            }

            $enabled[$name] = $slug;
        }

        return $enabled;
    }

    /**
     * Retrieves URLs by type
     *
     * @param string $type Content type
     * @param int $paged Page number
     * @return array URLs
     */
    private function get_urls_by_type(string $type, int $paged): array
    {
        $options = $this->get_options();

        [$type, $lang] = $this->split_language($type);
        $allowed_types = $this->get_allowed_sitemap_types();
        $enabled_post_types = $this->get_sitemap_post_types($options, $allowed_types);
        $enabled_taxonomies = $this->get_sitemap_taxonomies($options, $allowed_types, $enabled_post_types);

        switch ($type) {
            case 'posts':
                return in_array('post', $enabled_post_types, true)
                    ? $this->get_post_urls('post', $paged, $options, $lang)
                    : [];
            case 'pages':
                return in_array('page', $enabled_post_types, true)
                    ? $this->get_post_urls('page', $paged, $options, $lang)
                    : [];
            case 'categories':
                return isset($enabled_taxonomies['category'])
                    ? $this->get_taxonomy_urls('category', $paged, $options, $lang)
                    : [];
            case 'tags':
                return isset($enabled_taxonomies['post_tag'])
                    ? $this->get_taxonomy_urls('post_tag', $paged, $options, $lang)
                    : [];
            case 'images':
                return $this->is_enabled('images', $options) && in_array('images', $allowed_types, true)
                    ? $this->get_image_urls($paged, $options, $lang)
                    : [];
            case 'authors':
                return in_array('authors', $allowed_types, true) && $this->authors()->enabled($options)
                    ? $this->authors()->urls($enabled_post_types, $paged, $options)
                    : [];
            case 'videos':
                return $this->is_enabled('videos', $options) && in_array('videos', $allowed_types, true)
                    ? $this->get_video_urls($paged, $options)
                    : [];
            default:
                if (in_array($type, $enabled_post_types, true)) {
                    return $this->get_post_urls($type, $paged, $options, $lang);
                }

                if (isset($enabled_taxonomies[$type])) {
                    return $this->get_taxonomy_urls($type, $paged, $options, $lang);
                }

                return [];
        }
    }

    /**
     * Splits a sitemap type such as "posts-fr" into its base type and language.
     *
     * @param string $type Sitemap type
     * @return array{0: string, 1: string} Base type, then language slug (empty when none)
     */
    private function split_language(string $type): array
    {
        if (Multilingual::is_active()) {
            foreach (array_keys(Multilingual::languages()) as $slug) {
                $suffix = '-' . $slug;

                if (str_ends_with($type, $suffix)) {
                    return [substr($type, 0, -strlen($suffix)), (string) $slug];
                }
            }
        }

        return [$type, ''];
    }

    /**
     * Retrieves post URLs
     *
     * @param string $post_type Post type
     * @param int $paged Page number
     * @param array $options Settings
     * @param string $lang Language slug, empty for all
     * @return array URLs
     */
    private function get_post_urls(string $post_type, int $paged, array $options, string $lang = ''): array
    {
        return Multilingual::with_language($lang, fn (): array => $this->collect_post_urls($post_type, $paged, $options, $lang));
    }

    /**
     * Collects post URLs (runs with the sitemap language active)
     *
     * @param string $post_type Post type
     * @param int $paged Page number
     * @param array $options Settings
     * @param string $lang Language slug, empty for all
     * @return array URLs
     */
    private function collect_post_urls(string $post_type, int $paged, array $options, string $lang): array
    {
        $urls           = [];
        $posts_per_page = self::POSTS_PER_SITEMAP;

        $args = [
            'post_type'              => $post_type,
            'post_status'            => 'publish',
            'has_password'           => false,
            'posts_per_page'         => $posts_per_page,
            'paged'                  => $paged,
            'orderby'                => ['modified' => 'DESC', 'ID' => 'DESC'],
            'order'                  => 'DESC',
            'no_found_rows'          => true,
            'update_post_meta_cache' => true,
            'update_post_term_cache' => false,
            'post__not_in'           => \SEOPulse\Services\WooCommerceSystemPages::ids(),
        ];

        if ('' !== $lang) {
            $args = array_merge($args, Multilingual::query_args($lang));
        }

        $posts = get_posts($args);

        foreach ($posts as $post) {
            $language = LanguageDetector::for_post((int) $post->ID);
            $permalink = Multilingual::with_language(
                $language,
                function () use ($post): ?string {
                    if (!$this->indexability->isPostIndexable($post)) {
                        return null;
                    }

                    $url = get_permalink($post);

                    return is_string($url) && $url !== '' ? $url : null;
                },
            );

            // Skip non-indexable, canonicalized or explicitly excluded URLs.
            if ($permalink === null || $this->is_excluded($permalink, $options)) {
                continue;
            }

            // Get custom values or defaults
            $custom_priority   = get_post_meta($post->ID, '_seopulse_sitemap_priority', true);
            $custom_changefreq = get_post_meta($post->ID, '_seopulse_sitemap_changefreq', true);

            $priority   = $custom_priority ?: ($options[ "priority_{$post_type}" ] ?? '0.6');
            $changefreq = $custom_changefreq ?: ($options[ "changefreq_{$post_type}" ] ?? 'weekly');

            $url_data = [
                'loc'        => $permalink,
                'changefreq' => $changefreq,
                'priority'   => $priority,
            ];

            $lastmod = $this->get_post_lastmod($post);
            if ($lastmod !== null) {
                $url_data['lastmod'] = $lastmod;
            }

            // Add images if enabled
            if (!empty($options['include_images'])) {
                $images = $this->get_post_images($post->ID);
                if (!empty($images)) {
                    $url_data['images'] = $images;
                }
            }

            $alternates = $this->alternates()->for_post($post);
            if ([] !== $alternates) {
                $url_data['alternates'] = $alternates;
            }

            $urls[] = $url_data;
        }

        return $urls;
    }

    /**
     * Retrieves taxonomy URLs
     *
     * @param string $taxonomy Taxonomy name
     * @param int $paged Page number
     * @param array $options Settings
     * @param string $lang Language slug, empty for all
     * @return array URLs
     */
    private function get_taxonomy_urls(string $taxonomy, int $paged, array $options, string $lang = ''): array
    {
        return Multilingual::with_language($lang, fn (): array => $this->collect_taxonomy_urls($taxonomy, $paged, $options, $lang));
    }

    /**
     * Collects taxonomy URLs (runs with the sitemap language active)
     *
     * @param string $taxonomy Taxonomy name
     * @param int $paged Page number
     * @param array $options Settings
     * @param string $lang Language slug, empty for all
     * @return array URLs
     */
    private function collect_taxonomy_urls(string $taxonomy, int $paged, array $options, string $lang): array
    {
        $urls   = [];
        $number = self::TERMS_PER_SITEMAP;
        $offset = ($paged - 1) * $number;

        $terms = get_terms(
            array_merge(
                [
                    'taxonomy'   => $taxonomy,
                    'hide_empty' => true,
                    'orderby'    => 'name',
                    'order'      => 'ASC',
                    'number'     => $number,
                    'offset'     => $offset,
                ],
                '' !== $lang ? Multilingual::query_args($lang) : [],
            ),
        );

        if (is_wp_error($terms)) {
            return [];
        }

        $valid_priorities = ['0.1', '0.2', '0.3', '0.4', '0.5', '0.6', '0.7', '0.8', '0.9', '1.0'];
        $valid_frequencies = ['always', 'hourly', 'daily', 'weekly', 'monthly', 'yearly', 'never'];
        $priority = (string) ($options["priority_{$taxonomy}"] ?? '0.4');
        $changefreq = (string) ($options["changefreq_{$taxonomy}"] ?? 'weekly');

        foreach ($terms as $term) {
            if (!$this->indexability->isTermIndexable($term)) {
                continue;
            }

            $term_link = get_term_link($term);

            if (is_wp_error($term_link)) {
                continue;
            }

            if ('' !== $lang) {
                $term_link = Multilingual::localize_url($term_link, $lang);
            }

            if ($this->is_excluded($term_link, $options)) {
                continue;
            }

            $url_data = [
                'loc'        => $term_link,
                'changefreq' => in_array($changefreq, $valid_frequencies, true) ? $changefreq : 'weekly',
                'priority'   => in_array($priority, $valid_priorities, true) ? $priority : '0.4',
            ];

            $alternates = $this->alternates()->for_term($term);
            if ([] !== $alternates) {
                $url_data['alternates'] = $alternates;
            }

            $urls[] = $url_data;
        }

        return $urls;
    }

    /**
     * Retrieves page URLs and their images for the image sitemap
     *
     * @param int $paged Page number
     * @param array $options Settings
     * @return array URLs
     */
    private function get_image_urls(int $paged, array $options, string $lang = ''): array
    {
        return Multilingual::with_language(
            $lang,
            fn (): array => $this->collect_image_urls($paged, $options, $lang),
        );
    }

    /**
     * Collect page URLs and their nested images for a standards-compliant image sitemap.
     *
     * @param int $paged Page number
     * @param array $options Sitemap settings
     * @param string $lang Language slug
     * @return array Image sitemap URL entries
     */
    private function collect_image_urls(int $paged, array $options, string $lang): array
    {
        $post_types = $this->get_sitemap_post_types($options);
        if ($post_types === []) {
            return [];
        }

        $args = [
            'post_type'              => $post_types,
            'post_status'            => 'publish',
            'has_password'           => false,
            'posts_per_page'         => self::IMAGE_POSTS_PER_SITEMAP,
            'paged'                  => $paged,
            'orderby'                => ['modified' => 'DESC', 'ID' => 'DESC'],
            'order'                  => 'DESC',
            'no_found_rows'          => true,
            'update_post_meta_cache' => true,
            'update_post_term_cache' => false,
            'post__not_in'           => \SEOPulse\Services\WooCommerceSystemPages::ids(),
        ];

        if ($lang !== '') {
            $args = array_merge($args, Multilingual::query_args($lang));
        }

        $posts = get_posts($args);
        $urls = [];

        foreach ($posts as $post) {
            $language = LanguageDetector::for_post((int) $post->ID);
            $url_data = Multilingual::with_language(
                $language,
                function () use ($post, $options): ?array {
                    if (!$this->indexability->isPostIndexable($post)) {
                        return null;
                    }

                    $permalink = get_permalink($post);
                    if (!is_string($permalink) || $permalink === '' || $this->is_excluded($permalink, $options)) {
                        return null;
                    }

                    $images = $this->get_post_images((int) $post->ID);
                    if ($images === []) {
                        return null;
                    }

                    $data = [
                        'loc'    => $permalink,
                        'images' => $images,
                    ];

                    $lastmod = $this->get_post_lastmod($post);
                    if ($lastmod !== null) {
                        $data['lastmod'] = $lastmod;
                    }

                    $alternates = $this->alternates()->for_post($post);
                    if ($alternates !== []) {
                        $data['alternates'] = $alternates;
                    }

                    return $data;
                },
            );

            if (is_array($url_data)) {
                $urls[] = $url_data;
            }
        }

        return $urls;
    }

    /**
     * Public post types enabled for media sitemaps.
     *
     * @param array $options Settings
     * @return string[] Post types
     */
    private function get_sitemap_post_types(array $options, ?array $allowed_types = null): array
    {
        $allowed_types = $allowed_types ?? $this->get_allowed_sitemap_types();
        $types = get_post_types(['public' => true], 'names');
        unset($types['attachment']);

        return array_values(
            array_filter(
                $types,
                function (string $post_type) use ($options, $allowed_types): bool {
                    $slug = $post_type === 'post'
                        ? 'posts'
                        : ($post_type === 'page' ? 'pages' : sanitize_key($post_type));

                    return $this->is_enabled($post_type, $options)
                        && in_array($slug, $allowed_types, true);
                },
            ),
        );
    }

    /**
     * Retrieves URLs of posts embedding videos
     *
     * @param int $paged Page number
     * @param array $options Settings
     * @return array URLs
     */
    private function get_video_urls(int $paged, array $options): array
    {
        $types = $this->get_sitemap_post_types($options);
        $ids   = $this->media()->videoPostIds($types, $paged);

        if ($ids === []) {
            return [];
        }

        $posts = get_posts(
            [
                'post__in'       => $ids,
                'post_type'      => $types,
                'post_status'            => 'publish',
                'has_password'           => false,
                'orderby'                => 'post__in',
                'posts_per_page'         => count($ids),
                'no_found_rows'          => true,
                'update_post_meta_cache' => true,
            ],
        );

        $urls = [];

        foreach ($posts as $post) {
            $language = LanguageDetector::for_post((int) $post->ID);
            $permalink = Multilingual::with_language(
                $language,
                function () use ($post): ?string {
                    if (!$this->indexability->isPostIndexable($post)) {
                        return null;
                    }

                    $url = get_permalink($post);

                    return is_string($url) && $url !== '' ? $url : null;
                },
            );

            if ($permalink === null || $this->is_excluded($permalink, $options)) {
                continue;
            }

            $videos = $this->media()->videos($post);

            if ($videos !== []) {
                $url_data = [
                    'loc'    => $permalink,
                    'videos' => $videos,
                ];

                $lastmod = $this->get_post_lastmod($post);
                if ($lastmod !== null) {
                    $url_data['lastmod'] = $lastmod;
                }

                $urls[] = $url_data;
            }
        }

        return $urls;
    }

    /**
     * Renders a <video:video> block
     *
     * @param array $video Video data
     * @return string XML
     */
    private function render_video(array $video): string
    {
        $xml = '  <video:video>' . "\n";

        $xml .= '    <video:thumbnail_loc>' . esc_url($video['thumbnail_loc']) . '</video:thumbnail_loc>' . "\n";
        $xml .= '    <video:title>' . esc_xml($video['title']) . '</video:title>' . "\n";
        $xml .= '    <video:description>' . esc_xml($video['description']) . '</video:description>' . "\n";

        if (!empty($video['content_loc'])) {
            $xml .= '    <video:content_loc>' . esc_url($video['content_loc']) . '</video:content_loc>' . "\n";
        }

        if (!empty($video['player_loc'])) {
            $xml .= '    <video:player_loc>' . esc_url($video['player_loc']) . '</video:player_loc>' . "\n";
        }

        if (!empty($video['duration'])) {
            $xml .= '    <video:duration>' . (int) $video['duration'] . '</video:duration>' . "\n";
        }

        if (!empty($video['publication_date'])) {
            $xml .= '    <video:publication_date>' . esc_xml($video['publication_date']) . '</video:publication_date>' . "\n";
        }

        return $xml . '  </video:video>' . "\n";
    }

    /**
     * Retrieves images from a post
     *
     * @param int $post_id Post ID
     * @return array Images
     */
    private function get_post_images(int $post_id): array
    {
        $post = get_post($post_id);

        if (!$post) {
            return [];
        }

        $options = $this->get_options();

        return array_values(
            array_filter(
                $this->media()->images($post),
                fn (array $image): bool => !$this->is_excluded($image['loc'], $options),
            ),
        );
    }

    /**
     * Checks if a type is enabled
     *
     * @param string $type Content type
     * @param array $options Settings
     * @return bool
     */
    private function is_enabled(string $type, array $options): bool
    {
        $key = "enable_{$type}";

        if (array_key_exists($key, $options)) {
            return (bool) $options[$key];
        }

        if (taxonomy_exists($type)) {
            return in_array($type, ['category', 'post_tag', 'product_cat', 'product_tag'], true);
        }

        return true;
    }

    /**
     * Checks if a URL is excluded
     *
     * @param string $url URL to check
     * @param array $options Settings
     * @return bool
     */
    private function is_excluded(string $url, array $options): bool
    {
        if (empty($options['excluded_urls'])) {
            return false;
        }

        $excluded = explode("\n", $options['excluded_urls']);

        foreach ($excluded as $pattern) {
            $pattern = trim($pattern);
            if (empty($pattern)) {
                continue;
            }

            if (false !== strpos($url, $pattern)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Returns a trustworthy GMT modification timestamp for a post.
     *
     * Invalid or missing WordPress dates are omitted rather than replaced with
     * the current time, which would falsely signal a fresh content update.
     */
    private function get_post_lastmod(\WP_Post $post): ?string
    {
        $modified_gmt = trim((string) $post->post_modified_gmt);

        if ($modified_gmt === '' || $modified_gmt === '0000-00-00 00:00:00') {
            return null;
        }

        $date = \DateTimeImmutable::createFromFormat(
            '!Y-m-d H:i:s',
            $modified_gmt,
            new \DateTimeZone('UTC'),
        );

        if (!$date instanceof \DateTimeImmutable) {
            return null;
        }

        $errors = \DateTimeImmutable::getLastErrors();
        if (is_array($errors) && ($errors['warning_count'] > 0 || $errors['error_count'] > 0)) {
            return null;
        }

        return $date->format('c');
    }

    /**
     * Checks if debug mode is active
     *
     * @return bool
     */
    private function is_debug_mode(): bool
    {
        if (!defined('WP_DEBUG') || !WP_DEBUG) {
            return false;
        }

        if (!\SEOPulse\Core\Security\Capabilities::can('sitemap') || !is_admin()) {
            return false;
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        if (!isset($_GET['debug_sitemap'])) {
            return false;
        }

        // Validate debug parameter
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $debug = sanitize_text_field(wp_unslash($_GET['debug_sitemap']));

        return '1' === $debug;
    }

    /**
     * Retrieves sitemap statistics
     *
     * @return array Statistics
     */
    public function get_sitemap_stats(): array
    {
        $stats = [
            'posts'      => 0,
            'pages'      => 0,
            'images'     => 0,
            'total_urls' => 0,
        ];

        // Posts
        $post_count     = wp_count_posts('post');
        $stats['posts'] = isset($post_count->publish) ? $post_count->publish : 0;

        // Pages
        $page_count     = wp_count_posts('page');
        $stats['pages'] = isset($page_count->publish) ? $page_count->publish : 0;

        // Images
        $image_count     = wp_count_posts('attachment');
        $stats['images'] = isset($image_count->inherit) ? $image_count->inherit : 0;

        $stats['total_urls'] = $stats['posts'] + $stats['pages'] + 1; // +1 for homepage

        // Custom post types
        $post_types = get_post_types(
            [
                'public'   => true,
                '_builtin' => false,
            ],
        );
        foreach ($post_types as $pt) {
            $count = wp_count_posts($pt);
            if (isset($count->publish)) {
                $stats['total_urls'] += $count->publish;
            }
        }

        // Taxonomies
        $options = $this->get_options();

        if ($this->is_enabled('category', $options)) {
            $cat_count            = wp_count_terms(
                [
                    'taxonomy'   => 'category',
                    'hide_empty' => true,
                ],
            );
            $stats['total_urls'] += is_numeric($cat_count) ? $cat_count : 0;
        }

        if ($this->is_enabled('post_tag', $options)) {
            $tag_count            = wp_count_terms(
                [
                    'taxonomy'   => 'post_tag',
                    'hide_empty' => true,
                ],
            );
            $stats['total_urls'] += is_numeric($tag_count) ? $tag_count : 0;
        }

        return $stats;
    }
}
