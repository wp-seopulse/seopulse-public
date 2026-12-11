<?php

/**
 * MetaSEO module for SEOPulse
 *
 * Manages meta tags, Open Graph, Twitter Cards
 * and existing meta tags analysis
 *
 * @package SEOPulse\Modules\MetaSeo
 * @since 1.0.0
 */

declare(strict_types=1);

namespace SEOPulse\Modules\MetaSeo;

use SEOPulse\Core\Security\EditorAccess;

if (!defined('ABSPATH')) {
    exit;
}

use SEOPulse\Core\Abstracts\Module;
use SEOPulse\Core\Attributes\AsModule;
use SEOPulse\Core\Compat\ConflictGuard;
use SEOPulse\Core\Constants\Options;
use SEOPulse\Core\Contracts\ModuleInterface;
use SEOPulse\Services\ImageAltFiller;
use WP_Post;

/**
 * MetaSeoModule class
 */
#[AsModule(
    key: 'meta_seo',
    label: 'Meta SEO',
    description: 'Meta tags, Open Graph, Twitter Cards and tracking codes.',
    icon: 'dashicons-search',
    pro: false,
    namespace: 'SEOPulse\\Modules\\MetaSeo\\',
)]
class MetaSeoModule extends Module implements ModuleInterface
{
    /**
     * Renderer for HTML tags
     *
     * @var MetaSeoRenderer
     */
    private MetaSeoRenderer $renderer;

    /**
     * Constructor
     */
    public function __construct()
    {
        $this->name   = 'meta-seo';
        $this->weight = 0.20; // 20% of the total score

        $this->renderer = new MetaSeoRenderer();
    }

    /**
     * Registers WordPress hooks for the module
     *
     * @return void
     */
    public function hooks(): void
    {
        // Hooks frontend
        add_action('wp_head', [$this->renderer, 'render_all_tags'], 1);

        // Overrides WordPress
        add_filter('pre_get_document_title', [$this, 'override_title'], 10);
        add_filter('wp_robots', [$this, 'override_robots'], 10);

        // Remove WordPress' own canonical only when SEOPulse prints one (COMP-01).
        if (!ConflictGuard::defers('canonical')) {
            remove_action('wp_head', 'rel_canonical');
        }

        // Admin notice explaining which tags SEOPulse leaves to another SEO plugin.
        if (is_admin()) {
            ConflictGuard::registerAdminHooks();
        }

        // Head cleanup (generator, WLW, shortlink, emoji, RSS)
        add_action('init', [$this, 'apply_head_cleanup'], 99);

        // Schema (JSON-LD) injection
        $this->register_schema_hooks();

        // Cache invalidation for the meta engine
        add_action('save_post', [$this, 'invalidate_engine_cache_post'], 20, 1);

        // SEO-04: %category% in permalinks follows the primary category.
        add_filter('post_link_category', [PrimaryCategory::class, 'filterPermalinkCategory'], 10, 3);
        add_action('updated_option', [$this, 'invalidate_engine_cache_option'], 10, 1);

        // A changed or deleted image must not keep serving its old size / alt text in og:image tags.
        add_action('edit_attachment', [$this, 'flush_head_image_cache']);
        add_action('delete_attachment', [$this, 'flush_head_image_cache']);

        // Image ALT auto-fill on upload
        (new ImageAltFiller())->register_hooks();

        // Image SEO formats (alt / title) and auto rename
        (new ImageSeoRenderer())->hooks();

        // Virtual /llms.txt file (llmstxt.org)
        (new LlmsTxtRenderer())->hooks();

        // Register focus keyword meta for REST API (Gutenberg sidebar)
        add_action('init', [$this, 'register_focus_keyword_meta']);
        add_action('init', [$this, 'register_meta_seo_entity']);

        // Whoever writes the SEO meta (the editor with the post, the REST route, an import), the analysis and
        // the head cache must not keep serving the old values.
        add_action('added_post_meta', [$this, 'on_meta_seo_changed'], 10, 3);
        add_action('updated_post_meta', [$this, 'on_meta_seo_changed'], 10, 3);
        add_action('deleted_post_meta', [$this, 'on_meta_seo_changed'], 10, 3);

        // Admin
        if (is_admin()) {
            // SEO tags metabox — classic editor only (Gutenberg uses editor-sidebar).
            add_action('add_meta_boxes', [$this, 'register_meta_boxes'], 10, 2);
            add_action('save_post', [$this, 'save_meta_boxes'], 10, 1);
            add_action('admin_enqueue_scripts', [$this, 'enqueue_admin_assets']);

            // WooCommerce product SEO meta box — dedicated hook (`add_meta_boxes_product`)
            // so it only ever fires on the real product edit screen with a genuine
            // WP_Post (never on the HPOS order-edit screens).
            add_action('add_meta_boxes_product', [$this, 'register_product_meta_box']);

            // The same fields, sent again with the product form (safety net behind the REST saves).
            ProductMetaboxSaver::hooks();
        }
    }

    /**
     * Register schema (JSON-LD) hooks
     *
     * @return void
     */
    private function register_schema_hooks(): void
    {
        // Register per-page providers (Article, WebPage, FAQ) → wp_footer
        $this->register_schema_providers();
        Engine\Providers\SchemaInjector::register_frontend_hooks();

        // Site-wide nodes (WebSite, Organization, SearchAction) join the single @graph printed in wp_head
        add_filter('seopulse_schema_head_nodes', [$this, 'add_website_nodes'], 10);
        Engine\Providers\SchemaInjector::register_head_graph();

        // Register REST endpoint
        add_action(
            'rest_api_init',
            [
                Engine\Providers\SchemaInjector::class,
                'register_rest_endpoint',
            ],
        );
    }

    /**
     * Adds the WebSite (+ Organization + SearchAction) nodes to the head @graph.
     *
     * Only contributes on the homepage (see WebSiteProvider::should_inject()).
     *
     * @param array<int, array<string, mixed>> $nodes Nodes collected so far.
     *
     * @return array<int, array<string, mixed>>
     */
    public function add_website_nodes(array $nodes): array
    {
        $provider = Engine\Providers\SchemaFactory::get('website');

        if (!$provider || !$provider->should_inject() || !$provider->validate()) {
            return $nodes;
        }

        $schema = $provider->build();

        if (empty($schema)) {
            return $nodes;
        }

        $website_nodes = isset($schema['@graph']) && is_array($schema['@graph']) ? $schema['@graph'] : [$schema];

        return array_merge($nodes, $website_nodes);
    }

    /**
     * Register all per-page schema providers
     *
     * @return void
     */
    private function register_schema_providers(): void
    {
        // Register Article/BlogPosting schema provider
        Engine\Providers\SchemaFactory::register(
            'article',
            new Engine\Providers\ArticleProvider(),
        );

        // Register WebPage schema provider
        Engine\Providers\SchemaFactory::register(
            'webpage',
            new Engine\Providers\WebPageProvider(),
        );

        // Register FAQ schema provider
        Engine\Providers\SchemaFactory::register(
            'faq',
            new Engine\Providers\FAQProvider(),
        );

        // Register WebSite + Organization schema provider (homepage)
        Engine\Providers\SchemaFactory::register(
            'website',
            new Engine\Providers\WebSiteProvider(),
        );

        // Register Organization schema provider (non-homepage pages)
        Engine\Providers\SchemaFactory::register(
            'organization',
            new Engine\Providers\OrgSchemaProvider(),
        );

        // Register HowTo schema provider (block-based)
        Engine\Providers\SchemaFactory::register(
            'howto',
            new Engine\Providers\BlockHowToProvider(),
        );

        // Register Product schema provider (WooCommerce)
        Engine\Providers\SchemaFactory::register(
            'product',
            new Engine\Providers\ProductProvider(),
        );

        // Register Event schema provider
        Engine\Providers\SchemaFactory::register(
            'event',
            new Engine\Providers\EventProvider(),
        );

        // Register HowTo fallback provider (heading-based detection)
        Engine\Providers\SchemaFactory::register(
            'howto-fallback',
            new Engine\Providers\HowToFallbackProvider(),
        );

        // Register editor-driven advanced schema provider (Recipe, Course, VideoObject, SoftwareApplication, ...)
        Engine\Providers\SchemaFactory::register(
            'advanced',
            new Engine\Providers\AdvancedSchemaProvider(),
        );
    }

    /**
     * Enqueues admin assets (CSS and JS)
     *
     * @return void
     */
    public function enqueue_admin_assets(): void
    {
        $screen = get_current_screen();
        if (!$screen || !in_array($screen->post_type, ['post', 'page', 'product'], true)) {
            return;
        }

        // Metabox CSS and jQuery variable-picker removed — all meta tag editing
        // is now handled by the React sidebar (VariablePickerButton, SocialEditModal)
        // or, for WooCommerce products, the dedicated product metabox bundle.
        // Keep media library for the image uploaders (OG image, etc.).
        wp_enqueue_media();
    }

    /**
     * Analyzes the meta tags of a post
     *
     * @param WP_Post $post WordPress post
     * @return array{score: int, issues: array, recommendations: array, data: array}
     */
    public function analyze(WP_Post $post): array
    {
        $analyzer = new MetaSeoAnalyzer();

        return $analyzer->analyze($post);
    }

    /**
     * Overrides the site title using the Meta Engine.
     *
     * The engine resolves templates with variables (e.g. %%post.title%% %%sep%% %%site.name%%)
     * through the four-level priority system.
     *
     * @param string $title Default title
     * @return string Modified title
     */
    public function override_title(string $title): string
    {
        if (ConflictGuard::defers('title')) {
            return $title;
        }

        $resolved = $this->renderer->getResolvedTitle();

        if ($resolved !== '') {
            return esc_html($resolved);
        }

        return $title;
    }

    /**
     * Overrides robots directives using the Meta Engine.
     *
     * The engine resolves robots through the four-level priority system:
     * Post Meta > CPT Template > Global Template > Fallback.
     *
     * @param array $robots Default robots directives
     * @return array Modified directives
     */
    public function override_robots(array $robots): array
    {
        if (ConflictGuard::defers('robots')) {
            return $robots;
        }

        try {
            $robots_string = $this->renderer->getResolvedRobots();

            if (empty($robots_string)) {
                return $robots;
            }

            return $this->parse_robots_string($robots_string, $robots);
        } catch (\Throwable $e) {
            // Fallback to WP defaults if template resolution fails
            return $robots;
        }
    }

    /**
     * Parses a robots string into an array
     *
     * @param string $robots_string Robots string (e.g., "index,follow")
     * @param array $default Default array
     * @return array Parsed robots array
     */
    private function parse_robots_string(string $robots_string, array $default): array
    {
        $directives = array_map('trim', explode(',', $robots_string));
        $robots     = $default;

        foreach ($directives as $directive) {
            if ($directive === '') {
                continue;
            }

            // Handle index/noindex and follow/nofollow toggles (mutually exclusive)
            if ($directive === 'index') {
                unset($robots['noindex']);
                $robots['index'] = true;
            } elseif ($directive === 'noindex') {
                unset($robots['index']);
                $robots['noindex'] = true;
            } elseif ($directive === 'follow') {
                unset($robots['nofollow']);
                $robots['follow'] = true;
            } elseif ($directive === 'nofollow') {
                unset($robots['follow']);
                $robots['nofollow'] = true;
            } elseif (str_contains($directive, ':')) {
                // Key:value directives (max-snippet:-1, max-image-preview:large, etc.)
                [$key, $value]          = explode(':', $directive, 2);
                $robots[ trim($key) ] = is_numeric($value) ? (int) $value : trim($value);
            } else {
                // Simple directives (noarchive, nosnippet, noimageindex, etc.)
                $robots[ $directive ] = true;
            }
        }

        return $robots;
    }

    /**
     * Applies head cleanup actions based on global settings.
     *
     * Runs on `init` so all remove_action calls fire before `wp_head`.
     *
     * @return void
     */
    public function apply_head_cleanup(): void
    {
        $settings = get_option('seopulse_meta_seo_global', []);

        // Generator meta tag
        if (!empty($settings['remove_generator'])) {
            remove_action('wp_head', 'wp_generator');
            add_filter('the_generator', '__return_empty_string');
        }

        // Windows Live Writer manifest
        if (!empty($settings['remove_wlw_manifest'])) {
            remove_action('wp_head', 'wlwmanifest_link');
        }

        // Shortlink
        if (!empty($settings['remove_shortlink'])) {
            remove_action('wp_head', 'wp_shortlink_wp_head', 10);
            remove_action('template_redirect', 'wp_shortlink_header', 11);
        }

        // RSD / EditURI link
        if (!empty($settings['remove_rsd_link'])) {
            remove_action('wp_head', 'rsd_link');
        }

        // Emoji scripts and styles
        if (!empty($settings['remove_emoji'])) {
            remove_action('wp_head', 'print_emoji_detection_script', 7);
            remove_action('wp_print_styles', 'print_emoji_styles');
            remove_action('admin_print_scripts', 'print_emoji_detection_script');
            remove_action('admin_print_styles', 'print_emoji_styles');
            add_filter('emoji_svg_url', '__return_false');
        }

        // RSS feed links
        if (!empty($settings['remove_feed_links'])) {
            remove_action('wp_head', 'feed_links', 2);
            remove_action('wp_head', 'feed_links_extra', 3);
        }
    }

    /**
     * Invalidates Meta Engine cache when a post is saved.
     *
     * @param int $post_id Post ID
     * @return void
     */
    public function invalidate_engine_cache_post(int $post_id): void
    {
        try {
            $engine = Engine\MetaEngine::shared();
            $engine->invalidatePost($post_id);
        } catch (\Throwable $e) {
            // Silently ignore — cache invalidation is non-critical
        }
    }

    /**
     * Invalidates Meta Engine cache when relevant options are updated.
     *
     * @param string $option Option name
     * @return void
     */
    public function invalidate_engine_cache_option(string $option): void
    {
        $watchedOptions = [
            Options::META_SEO_GLOBAL,
            Options::META_TEMPLATES,
            Options::LOCAL_SEO,
        ];

        if (!in_array($option, $watchedOptions, true)) {
            return;
        }

        try {
            $engine = Engine\MetaEngine::shared();
            $engine->flushCache();
        } catch (\Throwable $e) {
            // Silently ignore
        }
    }

    /**
     * Registers the focus keyword post meta for REST API / Block Editor.
     *
     * @return void
     */
    public function register_focus_keyword_meta(): void
    {
        $post_types = get_post_types(['public' => true], 'names');
        unset($post_types['attachment']);

        foreach ($post_types as $post_type) {
            register_post_meta(
                $post_type,
                \SEOPulse\Core\Constants\PostMeta::FOCUS_KEYWORD,
                [
                    'single'            => true,
                    'type'              => 'string',
                    'default'           => '',
                    'show_in_rest'      => true,
                    'auth_callback'     => static function (bool $allowed, string $meta_key, int $post_id): bool {
                        return current_user_can('edit_post', $post_id);
                    },
                    'sanitize_callback' => 'sanitize_text_field',
                ],
            );
        }
    }

    /**
     * Registers the per-post SEO meta for the block editor (2.0.0).
     *
     * Once registered with `show_in_rest`, the editor holds the SEO fields in the `meta` of the post it is
     * editing: they follow its undo history and are saved by the same "Update" as the content, instead of
     * by a request of their own. The meta is only shown by the REST API in the `edit` context (the head of
     * the page is where the public sees it), and a role blocked from the SEO box cannot write it.
     *
     * Not registered when the filter `seopulse_entity_meta_save` returns false: the sidebar then finds no
     * such meta in the editor and goes on with its own requests, as before.
     *
     * @return void
     */
    public function register_meta_seo_entity(): void
    {
        if (!apply_filters('seopulse_entity_meta_save', true)) {
            return;
        }

        $post_types = get_post_types(['public' => true], 'names');
        unset($post_types['attachment']);

        foreach ($post_types as $post_type) {
            register_post_meta(
                $post_type,
                \SEOPulse\Core\Constants\PostMeta::META_SEO,
                [
                    'single'            => true,
                    'type'              => 'object',
                    'default'           => [],
                    'show_in_rest'      => ['schema' => MetaSeoFields::schema()],
                    'auth_callback'     => static function ($allowed, $meta_key, $post_id): bool {
                        return current_user_can('edit_post', (int) $post_id) && EditorAccess::can(EditorAccess::METABOX);
                    },
                    'sanitize_callback' => [MetaSeoFields::class, 'sanitize_stored'],
                ],
            );

            add_filter(
                'rest_prepare_' . $post_type,
                static function ($response, $post, $request) {
                    if ($response instanceof \WP_REST_Response && 'edit' !== $request->get_param('context')) {
                        $data = $response->get_data();

                        if (is_array($data) && isset($data['meta']) && is_array($data['meta'])) {
                            unset($data['meta'][\SEOPulse\Core\Constants\PostMeta::META_SEO]);
                            $response->set_data($data);
                        }
                    }

                    return $response;
                },
                10,
                3,
            );
        }
    }

    /**
     * The SEO meta of a post changed: drops its cached analysis and head.
     *
     * @param mixed $meta_id  Meta ID (a list of them when deleted).
     * @param int   $post_id  Post ID.
     * @param string $meta_key Meta key.
     * @return void
     */
    public function on_meta_seo_changed($meta_id, $post_id, $meta_key): void
    {
        if (\SEOPulse\Core\Constants\PostMeta::META_SEO !== $meta_key) {
            return;
        }

        try {
            \SEOPulse\seopulse()->cache()->delete_analysis((int) $post_id);
        } catch (\Throwable $e) {
            // Non-critical.
        }

        $this->invalidate_engine_cache_post((int) $post_id);
    }

    /**
     * Registers meta boxes (classic editor only)
     *
     * In the block editor, the Gutenberg sidebar (editor-sidebar) handles
     * all meta editing, so the metabox is intentionally skipped.
     *
     * Note: this hook (`add_meta_boxes`) is also fired by WooCommerce on its
     * HPOS order-edit screens, but with an
     * Automattic\WooCommerce\Admin\Overrides\Order object instead of a
     * WP_Post — hence the loosened type and the instanceof guard below.
     *
     * @param string $post_type Current post type (or WC screen id).
     * @param mixed $post Current post object (WP_Post expected; may be
     *                    a non-WP_Post object on non-post admin screens).
     * @return void
     */
    public function register_meta_boxes(string $post_type, $post): void
    {
        // Bail out on any screen that isn't a real WP_Post (e.g. WooCommerce
        // HPOS order edit screens, which pass an Order object here).
        if (!$post instanceof WP_Post) {
            return;
        }

        // Skip in block editor — the Gutenberg sidebar handles meta editing.
        if (function_exists('use_block_editor_for_post') && use_block_editor_for_post($post)) {
            return;
        }

        // A role blocked from the SEO box does not see it.
        if (!EditorAccess::can(EditorAccess::METABOX)) {
            return;
        }

        // SEO-03: every public post type that has the editor, not only posts and pages.
        $post_types = apply_filters('seopulse_meta_seo_post_types', self::meta_box_post_types());

        if (!in_array($post_type, $post_types, true)) {
            return;
        }

        // 2.0.0: the same React box as the WooCommerce product box, when its script is built.
        if (self::use_react_box($post)) {
            add_meta_box(
                'seopulse-meta-seo',
                __('SEOPulse SEO', 'seopulse'),
                [$this, 'render_react_meta_box'],
                $post_type,
                'normal',
                'high',
            );

            return;
        }

        add_meta_box(
            'seopulse-meta-seo',
            __('SEOPulse Meta Tags', 'seopulse'),
            [$this, 'render_meta_box_seo_tags'],
            $post_type,
            'normal',
            'high',
        );
    }

    /**
     * Whether the classic editor shows the React box (the one the WooCommerce product screen already uses)
     * instead of the PHP box. Needs the built script: without it the PHP box stays.
     *
     * @param WP_Post $post Post being edited.
     */
    public static function use_react_box(WP_Post $post): bool
    {
        $built = defined('SEOPULSE_PLUGIN_DIR') && is_readable(SEOPULSE_PLUGIN_DIR . 'assets/build/product-metabox.js');

        /**
         * Filters whether the classic editor shows the React SEO box instead of the PHP box.
         *
         * @since 2.0.0
         * @param bool    $use_react Default: true when the script is built.
         * @param WP_Post $post      Post being edited.
         */
        return (bool) apply_filters('seopulse_classic_react_metabox', $built, $post);
    }

    /**
     * Mount point of the React box in the classic editor. The nonce and the hidden field are the safety net
     * that saves the box again with the form (see ProductMetaboxSaver).
     *
     * @param WP_Post $post Current post.
     */
    public function render_react_meta_box(WP_Post $post): void
    {
        ProductMetaboxSaver::render_fields();
        include __DIR__ . '/metabox/metabox-product-seo.php';
    }

    /**
     * Post types that get the classic SEO box: public, with the editor, and not served by a dedicated box.
     *
     * @return list<string>
     */
    public static function meta_box_post_types(): array
    {
        $types = [];

        foreach (get_post_types(['public' => true], 'names') as $type) {
            // Attachments have no content editor; products have their own box (see register_product_meta_box()).
            if ('attachment' === $type || ('product' === $type && function_exists('wc_get_product'))) {
                continue;
            }

            if (post_type_supports($type, 'editor')) {
                $types[] = (string) $type;
            }
        }

        return $types;
    }

    /**
     * Forgets the cached size and alternative text of Open Graph images.
     *
     * @return void
     */
    public function flush_head_image_cache(): void
    {
        \SEOPulse\Core\Cache\ObjectCache::flush_group('images');
    }

    /**
     * Registers the WooCommerce product SEO meta box.
     *
     * Fires on `add_meta_boxes_product`, a post-type-specific hook that only
     * triggers on the real product edit screen (never on HPOS order-edit
     * screens), always with a genuine WP_Post — no instanceof guard needed.
     *
     * @param WP_Post $post Current product
     * @return void
     */
    public function register_product_meta_box(WP_Post $post): void
    {
        // WooCommerce must be active.
        if (!function_exists('wc_get_product')) {
            return;
        }

        if (!EditorAccess::can(EditorAccess::METABOX)) {
            return;
        }

        // Skip if the product is edited with a block-based UI (e.g. a future
        // WooCommerce block product editor) — mirrors the guard used for
        // post/page above.
        if (function_exists('use_block_editor_for_post') && use_block_editor_for_post($post)) {
            return;
        }

        if (!ProductMetaboxConfig::is_enabled($post)) {
            return;
        }

        add_meta_box(
            'seopulse-product-seo',
            __('SEOPulse SEO', 'seopulse'),
            [$this, 'render_product_meta_box'],
            'product',
            'normal',
            'high',
        );
    }

    /**
     * Displays the WooCommerce product SEO meta box.
     *
     * Renders a mount point for the dedicated `product-metabox` React bundle
     * (see Core\Assets::enqueue_product_metabox_assets()).
     *
     * @param WP_Post $post Current product
     * @return void
     */
    public function render_product_meta_box(WP_Post $post): void
    {
        // The box saves through the REST API as the person types (cookie + X-WP-Nonce, then `edit_post`).
        // The fields below carry the same values with the product form, as a safety net: see ProductMetaboxSaver.
        ProductMetaboxSaver::render_fields();
        include __DIR__ . '/metabox/metabox-product-seo.php';
    }

    /**
     * Displays the SEO Tags meta box
     *
     * @param WP_Post $post Current post
     * @return void
     */
    public function render_meta_box_seo_tags(WP_Post $post): void
    {
        wp_nonce_field('seopulse_meta_seo_nonce', 'seopulse_meta_seo_nonce');

        $meta          = get_post_meta($post->ID, '_seopulse_meta_seo', true);
        $meta          = is_array($meta) ? $meta : [];
        $defaults      = MetaSeoDefaults::get_post_defaults($post, $meta);
        $focus_keyword = (string) get_post_meta($post->ID, \SEOPulse\Core\Constants\PostMeta::FOCUS_KEYWORD, true);

        // Include the meta box view
        include __DIR__ . '/metabox/metabox-seotags.php';
    }

    /**
     * Saves meta box data
     *
     * @param int $post_id Post ID
     * @return void
     */
    public function save_meta_boxes(int $post_id): void
    {
        if (
            !isset($_POST['seopulse_meta_seo_nonce']) ||
            !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['seopulse_meta_seo_nonce'])), 'seopulse_meta_seo_nonce')
        ) {
            return;
        }

        // Whatever a blocked role posts is ignored, the box was not shown to it.
        if (!EditorAccess::can(EditorAccess::METABOX)) {
            return;
        }

        // An autosave or a revision carries the form of the moment: it must not write the final values.
        if ((defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) || wp_is_post_autosave($post_id) || wp_is_post_revision($post_id)) {
            return;
        }

        if (!current_user_can('edit_post', $post_id)) {
            return;
        }

        if (isset($_POST['seopulse_meta_seo'])) {
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized field-by-field in sanitize_meta_data().
            $meta = $this->sanitize_meta_data(wp_unslash($_POST['seopulse_meta_seo']));

            // Robots switches (the classic box sends one checkbox per directive, not a text value).
            if (isset($_POST['seopulse_robots_switches']) && is_array($_POST['seopulse_robots_switches'])) {
                $stored  = get_post_meta($post_id, '_seopulse_meta_seo', true);
                $current = is_array($stored) ? (string) ($stored['robots'] ?? '') : '';
                $posted  = array_map('boolval', wp_unslash($_POST['seopulse_robots_switches'])); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Only truthiness is used.
                $robots  = RobotsDirectives::apply($current, array_intersect_key($posted, array_flip(RobotsDirectives::MANAGED)));

                if ('' !== $robots) {
                    $meta['robots'] = $robots;
                } else {
                    unset($meta['robots']);
                }
            }

            update_post_meta($post_id, '_seopulse_meta_seo', $meta);

            // Invalidate the analysis cache
            $cache = \SEOPulse\seopulse()->cache();
            $cache->delete_analysis($post_id);
        }

        // Primary category (SEO-04); the field is absent for posts without a choice to make.
        if (isset($_POST['seopulse_primary_category'])) {
            PrimaryCategory::save($post_id, absint(wp_unslash($_POST['seopulse_primary_category'])));
        }

        // Redirection of this post (a rule of the Redirections module, not a post meta).
        if (isset($_POST['seopulse_post_redirect']) && is_array($_POST['seopulse_post_redirect'])) {
            $redirect_post = get_post($post_id);

            if ($redirect_post instanceof \WP_Post) {
                // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Validated by PostRedirect::save().
                (new \SEOPulse\Modules\Redirections\PostRedirect())->saveFromClassicForm($redirect_post, wp_unslash($_POST['seopulse_post_redirect']));
            }
        }

        // Sitemap settings of this post (exclusion, priority, change frequency).
        if (isset($_POST['seopulse_sitemap_box'])) {
            \SEOPulse\Modules\Sitemap\PostSitemapSettings::save($post_id, [
                'exclude'    => isset($_POST['seopulse_exclude_sitemap']),
                'priority'   => isset($_POST['seopulse_sitemap_priority']) ? sanitize_text_field(wp_unslash($_POST['seopulse_sitemap_priority'])) : '',
                'changefreq' => isset($_POST['seopulse_sitemap_changefreq']) ? sanitize_text_field(wp_unslash($_POST['seopulse_sitemap_changefreq'])) : '',
            ]);
        }

        // Save focus keyword (separate post meta)
        if (isset($_POST['seopulse_focus_keyword'])) {
            $focus_kw = sanitize_text_field(wp_unslash($_POST['seopulse_focus_keyword']));
            update_post_meta($post_id, \SEOPulse\Core\Constants\PostMeta::FOCUS_KEYWORD, $focus_kw);
        }
    }

    /**
     * Sanitizes meta data
     *
     * @param array $data Raw data
     * @return array Sanitized data
     */
    private function sanitize_meta_data(array $data): array
    {
        $sanitized = [];

        $text_fields = [
            'title',
            'og_title',
            'og_type',
            'og_site_name',
            'twitter_card',
            'twitter_title',
            'twitter_site',
            'twitter_creator',
        ];

        $textarea_fields = ['description', 'og_description', 'twitter_description'];

        $url_fields = ['og_url', 'og_image', 'twitter_image', 'canonical'];

        foreach ($text_fields as $field) {
            if (isset($data[ $field ])) {
                $sanitized[ $field ] = sanitize_text_field($data[ $field ]);
            }
        }

        // Robots: only known directives are stored, whatever the form sent.
        if (isset($data['robots']) && is_scalar($data['robots'])) {
            $sanitized['robots'] = RobotsDirectives::normalize((string) $data['robots']);
        }

        foreach ($textarea_fields as $field) {
            if (isset($data[ $field ])) {
                $sanitized[ $field ] = sanitize_textarea_field($data[ $field ]);
            }
        }

        foreach ($url_fields as $field) {
            if (isset($data[ $field ])) {
                $sanitized[ $field ] = esc_url_raw($data[ $field ]);
            }
        }

        return $sanitized;
    }

    /**
     * {@inheritDoc}
     */
    public function getKey(): string
    {
        return 'meta_seo';
    }

    /**
     * {@inheritDoc}
     */
    public function onActivate(): void
    {
        // Default meta templates are set by the Installer
    }

    /**
     * {@inheritDoc}
     */
    public function onDeactivate(): void
    {
        // No cleanup needed
    }
}
