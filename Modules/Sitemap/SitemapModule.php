<?php

/**
 * Sitemap Module for SEOPulse
 *
 * Handles XML sitemaps, robots.txt generation and technical SEO
 *
 * @package SEOPulse\Modules\Sitemap
 * @since 1.0.0
 */

declare(strict_types=1);

namespace SEOPulse\Modules\Sitemap;

if (!defined('ABSPATH')) {
    exit;
}

use SEOPulse\Core\Abstracts\Module;
use SEOPulse\Core\Attributes\AsModule;
use SEOPulse\Core\Contracts\ModuleInterface;
use WP_Post;

/**
 * SitemapModule class
 *
 * Main entry point of the Sitemap module
 */
#[AsModule(
    key: 'sitemap',
    label: 'Sitemap',
    description: 'XML Sitemap generation, robots.txt and Google News.',
    icon: 'dashicons-networking',
    pro: false,
    namespace: 'SEOPulse\\Modules\\Sitemap\\',
)]
class SitemapModule extends Module implements ModuleInterface
{
    /** Markers delimit the portion of robots.txt managed by SEOPulse. */
    private const ROBOTS_BEGIN_MARKER = '# BEGIN SEOPULSE MANAGED ROBOTS';
    private const ROBOTS_END_MARKER   = '# END SEOPULSE MANAGED ROBOTS';

    /**
     * Sitemap generator
     *
     * @var SitemapGenerator
     */
    private SitemapGenerator $generator;

    private SitemapIndexability $indexability;

    /**
     * Settings handler
     *
     * @var SitemapSettings
     */
    private SitemapSettings $settings;

    /**
     * Google News sitemap handler
     *
     * @var SitemapNews
     */
    private SitemapNews $news;

    /**
     * Bulk actions handler
     *
     * @var SitemapBulkActions
     */
    private SitemapBulkActions $bulk_actions;

    /**
     * HTML sitemap (shortcode and block)
     *
     * @var HtmlSitemap
     */
    private HtmlSitemap $html_sitemap;

    /**
     * Constructor
     */
    public function __construct()
    {
        $this->name   = 'sitemap';
        $this->weight = 0.10; // 10% of total score

        // Load dependencies
        require_once __DIR__ . '/SitemapMedia.php';
        require_once __DIR__ . '/SitemapIndexability.php';
        require_once __DIR__ . '/SitemapGenerator.php';
        require_once __DIR__ . '/SitemapSettings.php';
        require_once __DIR__ . '/SitemapNews.php';
        require_once __DIR__ . '/SitemapBulkActions.php';
        require_once __DIR__ . '/HtmlSitemap.php';

        $this->indexability = new SitemapIndexability();
        $this->generator    = new SitemapGenerator($this->indexability);
        $this->settings     = new SitemapSettings();
        $this->news         = new SitemapNews($this->indexability);
        $this->bulk_actions = new SitemapBulkActions();
        $this->html_sitemap = new HtmlSitemap($this->indexability);

        // Disable WordPress core sitemaps
        $options = get_option('seopulse_sitemap_settings', []);
        if (!empty($options['disable_wp_core_sitemaps'])) {
            add_filter('wp_sitemaps_enabled', '__return_false');
        }
    }

    /**
     * Registers WordPress hooks for the module
     *
     * @return void
     */
    public function hooks(): void
    {
        // Frontend: Sitemap generation
        add_action('init', [$this->generator, 'add_rewrite_rules']);
        add_action('template_redirect', [$this->generator, 'handle_sitemap_request']);
        add_action('template_redirect', [$this->generator, 'handle_robots_request']);
        add_filter('robots_txt', [$this->generator, 'add_robots_entries'], 10, 2);

        // Core sitemaps (when not replaced): keep WooCommerce system pages out
        add_filter('wp_sitemaps_posts_query_args', [$this, 'exclude_woocommerce_pages'], 10, 2);

        // Cache management
        add_action('save_post', [$this, 'clear_sitemap_caches'], 10, 0);
        add_action('deleted_post', [$this, 'clear_sitemap_caches'], 10, 0);
        add_action('created_term', [$this, 'clear_sitemap_caches'], 10, 0);
        add_action('edited_term', [$this, 'clear_sitemap_caches'], 10, 0);
        add_action('delete_term', [$this, 'clear_sitemap_caches'], 10, 0);
        add_action('set_object_terms', [$this, 'clear_sitemap_caches'], 10, 0);
        add_action('deleted_term_relationships', [$this, 'clear_sitemap_caches'], 10, 0);
        add_action('added_post_meta', [$this, 'maybe_clear_cache_on_post_meta'], 10, 3);
        add_action('updated_post_meta', [$this, 'maybe_clear_cache_on_post_meta'], 10, 3);
        add_action('deleted_post_meta', [$this, 'maybe_clear_cache_on_post_meta'], 10, 3);
        add_action('added_term_meta', [$this, 'maybe_clear_cache_on_term_meta'], 10, 3);
        add_action('updated_term_meta', [$this, 'maybe_clear_cache_on_term_meta'], 10, 3);
        add_action('deleted_term_meta', [$this, 'maybe_clear_cache_on_term_meta'], 10, 3);
        add_action('updated_option', [$this, 'maybe_clear_cache_on_option'], 10, 1);
        add_action('added_option', [$this, 'maybe_clear_cache_on_option'], 10, 1);
        add_action('deleted_option', [$this, 'maybe_clear_cache_on_option'], 10, 1);
        add_action('update_option_seopulse_sitemap_settings', [$this, 'handle_settings_update'], 10, 3);

        // Regenerate physical robots.txt when archive settings change
        add_action('update_option_seopulse_archive_settings', [$this, 'maybeRefreshPhysicalRobots'], 10, 0);

        // Sitemap Google News
        $this->news->init();

        // HTML sitemap: shortcode, block and cache invalidation
        $this->html_sitemap->init();

        // Admin only
        if (is_admin()) {
            // Settings
            add_action('admin_init', [$this->settings, 'register_settings']);

            // Meta boxes
            add_action('add_meta_boxes', [$this->settings, 'register_meta_boxes']);
            add_action('save_post', [$this->settings, 'save_post_meta'], 10, 2);
            add_action('admin_enqueue_scripts', [$this->settings, 'enqueue_metabox_styles']);

            // Bulk actions
            $this->bulk_actions->init();

            // Admin actions
            add_action('admin_post_seopulse_clear_sitemap_cache', [$this, 'manual_clear_cache']);
            add_action('admin_post_seopulse_regenerate_sitemap', [$this, 'regenerate_sitemap']);
        }

    }

    /**
     * Removes WooCommerce cart/checkout/account pages from the core page sitemap
     *
     * @param array $args Query arguments
     * @param string $post_type Post type
     * @return array Query arguments
     */
    public function exclude_woocommerce_pages(array $args, string $post_type): array
    {
        if ($post_type === 'page') {
            $args['post__not_in'] = array_merge((array) ($args['post__not_in'] ?? []), \SEOPulse\Services\WooCommerceSystemPages::ids());
        }

        return $args;
    }

    /**
     * Analyzes a post (required by the Module interface)
     *
     * @param WP_Post $post Post to analyze
     * @return array Analysis result
     */
    public function analyze(WP_Post $post): array
    {
        $score           = 100;
        $issues          = [];
        $recommendations = [];

        // Check if sitemap is enabled
        $options = get_option('seopulse_sitemap_settings', []);

        if (empty($options)) {
            $score             = 50;
            $issues[]          = [
                'type'     => 'sitemap_not_configured',
                'severity' => 'high',
                'message'  => __('Sitemap is not configured.', 'seopulse'),
            ];
            $recommendations[] = [
                'type'     => 'configure_sitemap',
                'priority' => 'high',
                'message'  => __('Configure sitemap settings for better SEO.', 'seopulse'),
                'action'   => __('Go to SEOPulse > Sitemap settings to configure your sitemap.', 'seopulse'),
            ];
        }

        // Check if the post is excluded from the sitemap
        $excluded = get_post_meta($post->ID, '_seopulse_exclude_sitemap', true);

        if ($excluded) {
            $score             = 70;
            $issues[]          = [
                'type'     => 'sitemap_excluded',
                'severity' => 'low',
                'message'  => __('This post is excluded from sitemap.', 'seopulse'),
            ];
            $recommendations[] = [
                'type'     => 'include_in_sitemap',
                'priority' => 'low',
                'message'  => __('Consider including this post in the sitemap if you want it indexed.', 'seopulse'),
                'action'   => __('Uncheck "Exclude from sitemap" option in the Sitemap Settings meta box.', 'seopulse'),
            ];
        }

        // Check if the post type is enabled in the sitemap
        $post_type    = $post->post_type;
        $type_enabled = isset($options[ "enable_{$post_type}" ]) ? (bool) $options[ "enable_{$post_type}" ] : true;

        if (!$type_enabled && !$excluded) {
            $score             = 60;
            $issues[]          = [
                'type'     => 'post_type_disabled',
                'severity' => 'medium',
                'message'  => sprintf(
                    /* translators: %s: post type name */
                    __('Post type "%s" is not enabled in sitemap.', 'seopulse'),
                    $post_type,
                ),
            ];
            $recommendations[] = [
                'type'     => 'enable_post_type',
                'priority' => 'medium',
                'message'  => sprintf(
                    /* translators: %s: post type name */
                    __('Enable "%s" post type in sitemap settings.', 'seopulse'),
                    $post_type,
                ),
                'action'   => __('Go to SEOPulse > Sitemap settings to enable this post type.', 'seopulse'),
            ];
        }

        // Check if images are present (for the image sitemap)
        $has_images = has_post_thumbnail($post->ID);
        if (!$has_images && !empty($post->post_content)) {
            preg_match_all('/<img[^>]+>/i', $post->post_content, $matches);
            $has_images = !empty($matches[0]);
        }

        if (!$has_images && !empty($options['include_images'])) {
            $recommendations[] = [
                'type'     => 'add_images',
                'priority' => 'low',
                'message'  => __('Consider adding images to improve sitemap richness.', 'seopulse'),
                'action'   => __('Add a featured image or include images in your content.', 'seopulse'),
            ];
        }

        return [
            'score'           => $score,
            'issues'          => $issues,
            'recommendations' => $recommendations,
            'data'            => [
                'excluded'          => (bool) $excluded,
                'post_type_enabled' => $type_enabled,
                'has_images'        => $has_images,
                'priority'          => get_post_meta($post->ID, '_seopulse_sitemap_priority', true) ?: 'default',
                'changefreq'        => get_post_meta($post->ID, '_seopulse_sitemap_changefreq', true) ?: 'default',
            ],
        ];
    }

    /** Clear XML, News and HTML sitemap caches plus request-local decisions. */
    public function clear_sitemap_caches(): void
    {
        $this->indexability->clear();
        $this->generator->clear_cache();
        $this->html_sitemap->invalidate();
    }

    /** Invalidate sitemap output when post-level SEO directives change. */
    public function maybe_clear_cache_on_post_meta($meta_id, $object_id, $meta_key): void
    {
        $keys = [
            '_seopulse_meta_seo',
            '_seopulse_exclude_sitemap',
            '_seopulse_sitemap_priority',
            '_seopulse_sitemap_changefreq',
            '_thumbnail_id',
            '_product_image_gallery',
            '_wp_attached_file',
            '_wp_attachment_metadata',
            '_wp_attachment_image_alt',
        ];

        if (in_array((string) $meta_key, $keys, true)) {
            $this->clear_sitemap_caches();
        }
    }

    /** Invalidate sitemap output when taxonomy SEO directives change. */
    public function maybe_clear_cache_on_term_meta($meta_id, $object_id, $meta_key): void
    {
        if ((string) $meta_key === '_seopulse_term_meta_seo') {
            $this->clear_sitemap_caches();
        }
    }

    /** Invalidate sitemap output when global SEO or visibility settings change. */
    public function maybe_clear_cache_on_option($option_name): void
    {
        $option_name = (string) $option_name;
        $relevant_options = [
            'seopulse_meta_seo_global',
            'seopulse_taxonomy_settings',
            'seopulse_archive_settings',
            'seopulse_sitemap_settings',
            'woocommerce_shop_page_id',
            'woocommerce_cart_page_id',
            'woocommerce_checkout_page_id',
            'woocommerce_myaccount_page_id',
            'woocommerce_terms_page_id',
        ];

        if (
            in_array($option_name, $relevant_options, true)
            || str_starts_with($option_name, 'seopulse_meta_templates')
        ) {
            $this->clear_sitemap_caches();
        }
    }

    /**
     * Handles settings update
     *
     * @param mixed $old_value Old value
     * @param mixed $value New value
     * @param string $option Option name
     * @return void
     */
    public function handle_settings_update($old_value, $value, string $option): void
    {
        // Clear all sitemap representations after settings changes.
        $this->clear_sitemap_caches();

        // Check if disable_wp_core_sitemaps changed
        $old_disable = isset($old_value['disable_wp_core_sitemaps']) ? $old_value['disable_wp_core_sitemaps'] : 0;
        $new_disable = isset($value['disable_wp_core_sitemaps']) ? $value['disable_wp_core_sitemaps'] : 0;

        if ($old_disable !== $new_disable) {
            $this->generator->add_rewrite_rules();
            flush_rewrite_rules();
        }

        // Handle physical robots.txt file
        $this->handle_physical_robots_update($old_value, $value);
    }

    /**
     * Handles physical robots.txt file
     *
     * @param array $old_value Old options
     * @param array $value New options
     * @return void
     */
    private function handle_physical_robots_update(array $old_value, array $value): void
    {
        if (!SitemapGenerator::physical_robots_allowed()) {
            return;
        }

        $old_physical = !empty($old_value['create_physical_robots']);
        $new_physical = !empty($value['create_physical_robots']);
        $file         = ABSPATH . 'robots.txt';

        if ($new_physical) {
            $this->write_physical_robots($file);

            return;
        }

        if ($old_physical) {
            $this->remove_managed_robots($file);
        }
    }

    /**
     * Writes or refreshes only the SEOPulse-managed block in robots.txt.
     * Existing files without our explicit markers are never overwritten.
     *
     * @param string $file Absolute file path.
     * @return void
     */
    private function write_physical_robots(string $file): void
    {
        $filesystem = $this->get_filesystem();
        if (!$filesystem) {
            return;
        }

        $generated = trim($this->generator->generate_robots_txt());
        $block     = self::ROBOTS_BEGIN_MARKER . "\n" . $generated . "\n" . self::ROBOTS_END_MARKER;
        $existing  = '';

        if ($filesystem->exists($file)) {
            $existing = $filesystem->get_contents($file);
            if (!is_string($existing)) {
                return;
            }

            $begin = strpos($existing, self::ROBOTS_BEGIN_MARKER);
            $end   = strpos($existing, self::ROBOTS_END_MARKER);

            // Never replace a robots.txt file that SEOPulse cannot identify as managed.
            if ($begin === false || $end === false || $end < $begin) {
                return;
            }

            $end += strlen(self::ROBOTS_END_MARKER);
            $content = substr($existing, 0, $begin) . $block . substr($existing, $end);
        } else {
            $content = $block . "\n";
        }

        $filesystem->put_contents($file, $content, FS_CHMOD_FILE);
    }

    /**
     * Removes only the SEOPulse-managed block, preserving all other directives.
     *
     * @param string $file Absolute file path.
     * @return void
     */
    private function remove_managed_robots(string $file): void
    {
        $filesystem = $this->get_filesystem();
        if (!$filesystem || !$filesystem->exists($file)) {
            return;
        }

        $existing = $filesystem->get_contents($file);
        if (!is_string($existing)) {
            return;
        }

        $begin = strpos($existing, self::ROBOTS_BEGIN_MARKER);
        $end   = strpos($existing, self::ROBOTS_END_MARKER);

        if ($begin === false || $end === false || $end < $begin) {
            return;
        }

        $end     += strlen(self::ROBOTS_END_MARKER);
        $content  = substr($existing, 0, $begin) . substr($existing, $end);
        $content  = trim($content);

        if ($content === '') {
            $filesystem->delete($file);

            return;
        }

        $filesystem->put_contents($file, $content . "\n", FS_CHMOD_FILE);
    }

    /**
     * Initializes and returns the WordPress filesystem.
     *
     * @return object|null
     */
    private function get_filesystem(): ?object
    {
        if (!function_exists('WP_Filesystem')) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
        }

        global $wp_filesystem;

        if (!WP_Filesystem() || !is_object($wp_filesystem)) {
            return null;
        }

        return $wp_filesystem;
    }

    /**
     * Refresh the physical robots.txt when the feature is enabled.
     *
     * Called when archive settings change so that block_robots_txt
     * rules are reflected in the SEOPulse-managed block.
     *
     * @return void
     */
    public function maybeRefreshPhysicalRobots(): void
    {
        $options = get_option('seopulse_sitemap_settings', []);
        if (empty($options['create_physical_robots']) || !SitemapGenerator::physical_robots_allowed()) {
            return;
        }

        $file = ABSPATH . 'robots.txt';
        $this->write_physical_robots($file);
    }

    /**
     * Manual cache clearing (admin action)
     *
     * @return void
     */
    public function manual_clear_cache(): void
    {
        check_admin_referer('seopulse_clear_cache');

        $this->clear_sitemap_caches();

        \SEOPulse\Admin\Notifications\AdminNotification::success(
            __('Sitemap cache cleared successfully!', 'seopulse'),
        );

        wp_safe_redirect(admin_url('admin.php?page=seopulse-sitemap'));
        exit;
    }

    /**
     * Sitemap regeneration (admin action)
     *
     * @return void
     */
    public function regenerate_sitemap(): void
    {
        check_admin_referer('seopulse_regenerate_sitemap');

        $this->clear_sitemap_caches();

        // Force regeneration
        $this->generator->generate_sitemap_index();

        \SEOPulse\Admin\Notifications\AdminNotification::success(
            __('Sitemap regenerated successfully!', 'seopulse'),
        );

        wp_safe_redirect(admin_url('admin.php?page=seopulse-sitemap'));
        exit;
    }

    /**
     * Retrieves the sitemap generator
     *
     * @return SitemapGenerator
     */
    public function get_generator(): SitemapGenerator
    {
        return $this->generator;
    }

    /**
     * Retrieves the settings handler
     *
     * @return SitemapSettings
     */
    public function get_settings(): SitemapSettings
    {
        return $this->settings;
    }

    /**
     * {@inheritDoc}
     */
    public function getKey(): string
    {
        return 'sitemap';
    }

    /**
     * {@inheritDoc}
     */
    public function onActivate(): void
    {
        // Flush rewrite rules for sitemap URLs
        flush_rewrite_rules();
    }

    /**
     * {@inheritDoc}
     */
    public function onDeactivate(): void
    {
        flush_rewrite_rules();
    }
}
