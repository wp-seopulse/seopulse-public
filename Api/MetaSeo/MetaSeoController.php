<?php

/**
 * REST API controller for the MetaSEO module
 *
 * @package SEOPulse\Api
 * @since 1.0.0
 */

declare(strict_types=1);

namespace SEOPulse\Api\MetaSeo;

use SEOPulse\Core\Abstracts\RestController;
use SEOPulse\Core\Constants\PostMeta;
use SEOPulse\Modules\MetaSeo\Engine\ContextBag;
use SEOPulse\Modules\MetaSeo\Engine\MetaEngine;
use SEOPulse\Modules\MetaSeo\Head\VerificationTags;
use SEOPulse\Modules\MetaSeo\MetaSeoDefaults;
use SEOPulse\Modules\MetaSeo\ProductPreviewData;
use SEOPulse\Core\Security\EditorAccess;
use SEOPulse\Modules\MetaSeo\PrimaryCategory;
use SEOPulse\Modules\MetaSeo\RenderedCheck\RenderedCheckService;
use SEOPulse\Modules\MetaSeo\RobotsDirectives;
use SEOPulse\Modules\Sitemap\PostSitemapSettings;
use SEOPulse\Modules\Redirections\PostRedirect;
use SEOPulse\Services\ImageSettings;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * MetaSeoController class
 */
class MetaSeoController extends RestController
{
    /**
     * Constructor
     */
    public function __construct()
    {
        $this->rest_base = 'meta-seo';
    }

    /** ADM-01: delegable with seopulse_manage_metaseo. */

    protected function capabilityArea(): string

    {

        return 'metaseo';

    }


    /**
     * Registers routes
     *
     * @return void
     */
    public function register_routes(): void
    {
        // GET /seopulse/v1/meta-seo/{post_id}
        register_rest_route(
            $this->namespace,
            '/' . $this->rest_base . '/(?P<post_id>\d+)',
            [
                [
                    'methods'             => 'GET',
                    'callback'            => [$this, 'get_meta_seo'],
                    'permission_callback' => [$this, 'check_edit_post_permission'],
                    'args'                => [
                        'post_id' => [
                            'required' => true,
                            'type'     => 'integer',
                        ],
                    ],
                ],
            ],
        );

        // POST /seopulse/v1/meta-seo/{post_id}
        register_rest_route(
            $this->namespace,
            '/' . $this->rest_base . '/(?P<post_id>\d+)',
            [
                [
                    'methods'             => 'POST',
                    'callback'            => [$this, 'update_meta_seo'],
                    'permission_callback' => [$this, 'check_edit_post_permission'],
                    'args'                => [
                        'post_id' => [
                            'required' => true,
                            'type'     => 'integer',
                        ],
                    ],
                ],
            ],
        );

        // GET|POST|DELETE /seopulse/v1/meta-seo/{post_id}/redirect : the redirection of one post.
        register_rest_route(
            $this->namespace,
            '/' . $this->rest_base . '/(?P<post_id>\d+)/redirect',
            [
                [
                    'methods'             => 'GET',
                    'callback'            => [$this, 'get_post_redirect'],
                    'permission_callback' => [$this, 'check_edit_post_permission'],
                ],
                [
                    'methods'             => 'POST',
                    'callback'            => [$this, 'save_post_redirect'],
                    'permission_callback' => [$this, 'check_post_redirect_permission'],
                ],
                [
                    'methods'             => 'DELETE',
                    'callback'            => [$this, 'delete_post_redirect'],
                    'permission_callback' => [$this, 'check_post_redirect_permission'],
                ],
            ],
        );

        // GET|POST /seopulse/v1/meta-seo/{post_id}/extras : primary category and sitemap exclusion.
        register_rest_route(
            $this->namespace,
            '/' . $this->rest_base . '/(?P<post_id>\d+)/extras',
            [
                [
                    'methods'             => 'GET',
                    'callback'            => [$this, 'get_post_extras'],
                    'permission_callback' => [$this, 'check_edit_post_permission'],
                ],
                [
                    'methods'             => 'POST',
                    'callback'            => [$this, 'save_post_extras'],
                    'permission_callback' => [$this, 'check_edit_post_permission'],
                ],
            ],
        );

        // POST /seopulse/v1/meta-seo/{post_id}/rendered-check : what the public page really prints.
        register_rest_route(
            $this->namespace,
            '/' . $this->rest_base . '/(?P<post_id>\d+)/rendered-check',
            [
                [
                    'methods'             => 'POST',
                    'callback'            => [$this, 'run_rendered_check'],
                    'permission_callback' => [$this, 'check_edit_post_permission'],
                ],
            ],
        );

        // GET /seopulse/v1/meta-seo/preview/{post_id}
        register_rest_route(
            $this->namespace,
            '/' . $this->rest_base . '/preview/(?P<post_id>\d+)',
            [
                [
                    'methods'             => 'GET',
                    'callback'            => [$this, 'get_preview_data'],
                    'permission_callback' => [$this, 'check_edit_post_permission'],
                    'args'                => [
                        'post_id' => [
                            'required' => true,
                            'type'     => 'integer',
                        ],
                    ],
                ],
            ],
        );

        // GET /seopulse/v1/meta-seo/global-settings
        register_rest_route(
            $this->namespace,
            '/' . $this->rest_base . '/global-settings',
            [
                [
                    'methods'             => 'GET',
                    'callback'            => [$this, 'get_global_settings'],
                    'permission_callback' => [$this, 'check_admin_permissions'],
                ],
            ],
        );

        // POST /seopulse/v1/meta-seo/global-settings
        register_rest_route(
            $this->namespace,
            '/' . $this->rest_base . '/global-settings',
            [
                [
                    'methods'             => 'POST',
                    'callback'            => [$this, 'save_global_settings'],
                    'permission_callback' => [$this, 'check_admin_permissions'],
                ],
            ],
        );

        // GET /seopulse/v1/meta-seo/schema-preview
        register_rest_route(
            $this->namespace,
            '/' . $this->rest_base . '/schema-preview',
            [
                [
                    'methods'             => 'GET',
                    'callback'            => [$this, 'get_schema_preview'],
                    'permission_callback' => [$this, 'check_admin_permissions'],
                ],
            ],
        );
    }

    /**
     * Retrieves global MetaSEO settings.
     *
     * @param WP_REST_Request $request Request
     * @return WP_REST_Response
     */
    public function get_global_settings(WP_REST_Request $request): WP_REST_Response
    {
        $settings = get_option('seopulse_meta_seo_global', []);

        return $this->success(['settings' => $settings]);
    }

    /**
     * Saves global MetaSEO settings via REST.
     *
     * @param WP_REST_Request $request Request
     * @return WP_REST_Response|WP_Error
     */
    public function save_global_settings(WP_REST_Request $request)
    {
        $json = $request->get_json_params();

        // The React SPA sends { settings: { ... } }
        $data = isset($json['settings']) && is_array($json['settings']) ? $json['settings'] : $json;

        // An empty array is valid: the option is empty until the wizard has run.
        if (!is_array($data)) {
            return $this->error(__('No settings provided.', 'seopulse'), 400);
        }

        $sanitized = [];

        // Text fields
        $text_fields = [
            'title', 'author', 'robots', 'theme_color',
            'geo_region', 'geo_placename', 'geo_position',
            'og_title', 'og_type', 'og_site_name', 'og_locale',
            'twitter_card', 'twitter_title', 'twitter_site', 'twitter_creator',
            'separator', 'schema_type', 'schema_name',
            'breadcrumb_separator', 'image_alt_format', 'image_title_format',
            'image_diagnostic_size_threshold', 'headless_webhook_secret',
            'llms_txt_summary',
        ];

        foreach ($text_fields as $field) {
            if (isset($data[ $field ])) {
                $sanitized[ $field ] = sanitize_text_field((string) $data[ $field ]);
            }
        }

        // Site-ownership verification codes (a pasted <meta> tag is reduced to its code)
        foreach (array_keys(VerificationTags::SERVICES) as $field) {
            if (isset($data[ $field ])) {
                $sanitized[ $field ] = VerificationTags::normalize((string) $data[ $field ]);
            }
        }

        // Textarea fields
        $textarea_fields = ['description', 'og_description', 'twitter_description', 'schema_description', 'llms_txt_details'];
        foreach ($textarea_fields as $field) {
            if (isset($data[ $field ])) {
                $sanitized[ $field ] = sanitize_textarea_field((string) $data[ $field ]);
            }
        }

        // URL fields
        $url_fields = ['canonical', 'og_url', 'og_image', 'twitter_image', 'schema_logo_url', 'headless_frontend_url', 'headless_webhook_url'];
        foreach ($url_fields as $field) {
            if (isset($data[ $field ])) {
                $sanitized[ $field ] = esc_url_raw((string) $data[ $field ]);
            }
        }

        // Boolean fields
        $bool_fields = [
            'remove_generator', 'remove_wlw_manifest', 'remove_shortlink',
            'remove_rsd_link', 'remove_emoji', 'remove_feed_links',
            'breadcrumbs_enabled', 'breadcrumbs_auto_insert',
            'enable_breadcrumbs', 'breadcrumb_show_home', 'breadcrumb_show_last',
            'schema_article_enabled', 'schema_faq_enabled', 'schema_website_enabled',
            'schema_product_enabled', 'schema_event_enabled',
            'enable_schema', 'enable_image_seo', 'image_auto_rename', 'image_alt_from_keyword',
            'enable_image_diagnostic', 'llms_txt_enabled',
            'headless_endpoint_enabled', 'headless_field_enabled', 'headless_not_found_head', 'headless_abilities_enabled',
        ];

        foreach ($bool_fields as $field) {
            if (isset($data[ $field ])) {
                $sanitized[ $field ] = (bool) $data[ $field ];
            }
        }

        // Breadcrumbs post types (array)
        if (isset($data['breadcrumbs_post_types']) && is_array($data['breadcrumbs_post_types'])) {
            $sanitized['breadcrumbs_post_types'] = array_map('sanitize_key', $data['breadcrumbs_post_types']);
        }

        // llms.txt post types (array of slugs)
        if (isset($data['llms_txt_post_types']) && is_array($data['llms_txt_post_types'])) {
            $sanitized['llms_txt_post_types'] = array_values(array_unique(array_filter(
                array_map('sanitize_key', $data['llms_txt_post_types']),
            )));
        }

        // llms.txt max links per post type (1-500, 0/empty = default 50). Stored as string like other numeric settings.
        if (isset($data['llms_txt_limit'])) {
            $limit = absint($data['llms_txt_limit']);
            $limit = $limit === 0 ? 50 : min($limit, 500);

            $sanitized['llms_txt_limit'] = (string) $limit;
        }

        // Image SEO settings have their own option now; older screens may still send them here.
        $image_keys = ImageSettings::legacy_display_keys();
        $image_data = array_intersect_key($sanitized, array_flip($image_keys));
        $sanitized  = array_diff_key($sanitized, $image_data);

        // Merge with existing to avoid losing fields not sent by the SPA
        $existing  = get_option('seopulse_meta_seo_global', []);
        $merged    = array_merge(is_array($existing) ? $existing : [], $sanitized);

        update_option('seopulse_meta_seo_global', $merged, false);

        if ($image_data !== []) {
            ImageSettings::save_flat($image_data);
            $merged = get_option('seopulse_meta_seo_global', $merged);
        }

        return $this->success([
            'message'  => __('Settings saved.', 'seopulse'),
            'settings' => $merged,
        ]);
    }

    /**
     * Returns a JSON-LD schema preview.
     *
     * @param WP_REST_Request $request Request
     * @return WP_REST_Response
     */
    public function get_schema_preview(WP_REST_Request $request): WP_REST_Response
    {
        $settings = get_option('seopulse_meta_seo_global', []);

        $schema = [
            '@context'    => 'https://schema.org',
            '@type'       => $settings['schema_type'] ?? 'Organization',
            'name'        => $settings['schema_name'] ?? get_bloginfo('name'),
            'description' => $settings['schema_description'] ?? get_bloginfo('description'),
            'url'         => home_url('/'),
        ];

        if (!empty($settings['schema_logo_url'])) {
            $schema['logo'] = $settings['schema_logo_url'];
        }

        return $this->success(['schema' => $schema]);
    }
    /**
     * Every post route of the box needs the right to edit the post and a role that is not blocked from the box.
     *
     * @param WP_REST_Request $request Request
     * @return bool|\WP_Error
     */
    public function check_edit_post_permission(WP_REST_Request $request)
    {
        $allowed = parent::check_edit_post_permission($request);

        if (true !== $allowed) {
            return $allowed;
        }

        if (!EditorAccess::can(EditorAccess::METABOX)) {
            return new \WP_Error('rest_forbidden', __('Your role cannot edit the SEO of contents.', 'seopulse'), ['status' => 403]);
        }

        return true;
    }

    /**
     * A redirection changes what visitors and search engines get for an address: it asks for the right to
     * publish that kind of content, not only to edit it (a contributor can write a draft, not redirect a page).
     *
     * @param WP_REST_Request $request Request
     * @return bool|\WP_Error
     */
    public function check_post_redirect_permission(WP_REST_Request $request)
    {
        $allowed = $this->check_edit_post_permission($request);

        if (true !== $allowed) {
            return $allowed;
        }

        $post = get_post((int) $request->get_param('post_id'));
        $cap  = 'publish_posts';

        if ($post instanceof \WP_Post) {
            $type = get_post_type_object($post->post_type);
            $cap  = $type && isset($type->cap->publish_posts) ? (string) $type->cap->publish_posts : 'publish_posts';
        }

        /**
         * Filters the capability needed to set a redirection from a post editor.
         *
         * @param string $cap Capability (default: publish capability of the post type).
         * @param \WP_Post|null $post The post.
         */
        $cap = (string) apply_filters('seopulse_post_redirect_capability', $cap, $post instanceof \WP_Post ? $post : null);

        if (!current_user_can($cap)) {
            return new \WP_Error('rest_forbidden', __('You do not have permission to perform this action.', 'seopulse'), ['status' => 403]);
        }

        return true;
    }

    /**
     * Redirection of the post.
     *
     * @param WP_REST_Request $request Request
     * @return WP_REST_Response|\WP_Error
     */
    public function get_post_redirect(WP_REST_Request $request)
    {
        $post = get_post((int) $request->get_param('post_id'));

        if (!$post) {
            return $this->error(__('Post not found.', 'seopulse'), 404);
        }

        $state            = (new PostRedirect())->get($post);
        $state['can_edit'] = $this->check_post_redirect_permission($request) === true;

        return $this->success($state);
    }

    /**
     * Creates or updates the redirection of the post.
     *
     * @param WP_REST_Request $request Request
     * @return WP_REST_Response|\WP_Error
     */
    public function save_post_redirect(WP_REST_Request $request)
    {
        $post = get_post((int) $request->get_param('post_id'));

        if (!$post) {
            return $this->error(__('Post not found.', 'seopulse'), 404);
        }

        $result = (new PostRedirect())->save(
            $post,
            rest_sanitize_boolean($request->get_param('enabled')),
            (string) $request->get_param('target_url'),
            (int) $request->get_param('redirect_type'),
        );

        if (is_wp_error($result)) {
            return $result;
        }

        return $this->success($result);
    }

    /**
     * Removes the redirection of the post.
     *
     * @param WP_REST_Request $request Request
     * @return WP_REST_Response|\WP_Error
     */
    public function delete_post_redirect(WP_REST_Request $request)
    {
        $post = get_post((int) $request->get_param('post_id'));

        if (!$post) {
            return $this->error(__('Post not found.', 'seopulse'), 404);
        }

        $service = new PostRedirect();
        $service->remove((int) $post->ID);

        return $this->success($service->get($post));
    }

    /**
     * Primary category and sitemap exclusion of the post (the "Advanced" section of the editor).
     *
     * @param WP_REST_Request $request Request
     * @return WP_REST_Response|\WP_Error
     */
    public function get_post_extras(WP_REST_Request $request)
    {
        $post = get_post((int) $request->get_param('post_id'));

        if (!$post) {
            return $this->error(__('Post not found.', 'seopulse'), 404);
        }

        return $this->success($this->post_extras($post));
    }

    /**
     * Saves the keys present in the request: `primary_category` (term ID, 0 = automatic) and `exclude_sitemap`.
     *
     * @param WP_REST_Request $request Request
     * @return WP_REST_Response|\WP_Error
     */
    public function save_post_extras(WP_REST_Request $request)
    {
        $post = get_post((int) $request->get_param('post_id'));

        if (!$post) {
            return $this->error(__('Post not found.', 'seopulse'), 404);
        }

        $data = $request->get_json_params();
        $data = is_array($data) ? $data : [];

        if (array_key_exists('primary_category', $data)) {
            if (!is_object_in_taxonomy($post->post_type, 'category')) {
                return $this->error(__('This content type has no categories.', 'seopulse'), 400);
            }

            if (!PrimaryCategory::choose((int) $post->ID, absint($data['primary_category']))) {
                return $this->error(__('This category does not exist.', 'seopulse'), 400);
            }
        }

        $sitemap = [];
        foreach (['exclude' => 'exclude_sitemap', 'priority' => 'sitemap_priority', 'changefreq' => 'sitemap_changefreq'] as $field => $key) {
            if (array_key_exists($key, $data)) {
                $sitemap[ $field ] = $data[ $key ];
            }
        }

        if ([] !== $sitemap && !PostSitemapSettings::save((int) $post->ID, $sitemap)) {
            return $this->error(__('This sitemap priority or frequency is not valid.', 'seopulse'), 400);
        }

        return $this->success($this->post_extras($post));
    }

    /**
     * @return array<string,mixed>
     */
    private function post_extras(\WP_Post $post): array
    {
        $sitemap = PostSitemapSettings::get((int) $post->ID);

        return [
            'sitemap_priority'          => $sitemap['priority'],
            'sitemap_changefreq'        => $sitemap['changefreq'],
            'sitemap_news'              => $sitemap['news_enabled'],
            'primary_category'          => (int) get_post_meta($post->ID, PrimaryCategory::META, true),
            'supports_primary_category' => is_object_in_taxonomy($post->post_type, 'category'),
            'exclude_sitemap'           => $sitemap['exclude'],
            'sitemap_available'         => \SEOPulse\Core\Module\ModuleManager::instance()->isModuleEnabled('sitemap'),
        ];
    }

    /**
     * Fetches the public page of the post and compares its head with what SEOPulse builds.
     *
     * @param WP_REST_Request $request Request
     * @return WP_REST_Response|\WP_Error
     */
    public function run_rendered_check(WP_REST_Request $request)
    {
        $post = get_post((int) $request->get_param('post_id'));

        if (!$post) {
            return $this->error(__('Post not found.', 'seopulse'), 404);
        }

        $result = (new RenderedCheckService())->check($post);

        if (is_wp_error($result)) {
            return $result;
        }

        return $this->success($result);
    }

    public function get_meta_seo(WP_REST_Request $request)
    {
        $post_id = $request->get_param('post_id');

        $post = get_post($post_id);
        if (!$post) {
            return $this->error(__('Post not found.', 'seopulse'), 404);
        }

        $meta = get_post_meta($post_id, '_seopulse_meta_seo', true);
        if (!is_array($meta)) {
            $meta = [];
        }

        // Return focus_keywords array from dedicated post meta (v3.0+)
        $focus_keywords = get_post_meta($post_id, PostMeta::FOCUS_KEYWORDS, true);
        if (!is_array($focus_keywords)) {
            // Fallback: migrate legacy single keyword on read
            $legacy         = get_post_meta($post_id, PostMeta::FOCUS_KEYWORD, true);
            $focus_keywords = !empty($legacy) ? [sanitize_text_field($legacy)] : [];
        }

        $defaults = MetaSeoDefaults::get_post_defaults($post, $meta);

        // Resolve template variables in meta fields for preview
        $resolved       = [];
        $templateFields = ['title', 'description', 'og_title', 'og_description', 'twitter_title', 'twitter_description'];

        $hasTemplates = false;
        foreach ($templateFields as $field) {
            if (isset($meta[ $field ]) && str_contains((string) $meta[ $field ], '%%')) {
                $hasTemplates = true;
                break;
            }
        }

        if ($hasTemplates) {
            $engine  = MetaEngine::shared();
            $context = ContextBag::fromArray(
                [
                    'post_id' => $post_id,
                    'type'    => 'singular',
                ],
            );

            foreach ($templateFields as $field) {
                if (isset($meta[ $field ]) && str_contains((string) $meta[ $field ], '%%')) {
                    try {
                        $resolved[ $field ] = $engine->resolve((string) $meta[ $field ], $context, 'html');
                    } catch (\Throwable $e) {
                        $resolved[ $field ] = '';
                    }
                }
            }
        }

        $data = [
            'post_id'        => $post_id,
            'meta'           => $meta,
            'resolved'       => $resolved,
            'focus_keywords' => array_values($focus_keywords),
            'defaults'       => $defaults,
            'options'        => [
                'robots'       => MetaSeoDefaults::get_robots_options(),
                'robots_directives' => MetaSeoDefaults::get_robots_directive_options(),
                'og_type'      => MetaSeoDefaults::get_og_type_options(),
                'twitter_card' => MetaSeoDefaults::get_twitter_card_options(),
            ],
        ];

        // Price, availability and rating of a WooCommerce product, for the enriched preview (1.9.6).
        $product = ProductPreviewData::forPost($post);
        if (null !== $product) {
            $data['product'] = $product;
        }

        return $this->success($data);
    }

    /**
     * Updates SEO metadata for a post
     *
     * @param WP_REST_Request $request Request
     * @return WP_REST_Response|WP_Error
     */
    public function update_meta_seo(WP_REST_Request $request)
    {
        $post_id = $request->get_param('post_id');
        $data    = $request->get_json_params();

        // An empty, malformed or non-object JSON body is a client error, not a PHP TypeError.
        if (!is_array($data)) {
            return $this->error(__('Invalid request body.', 'seopulse'), 400);
        }

        $post = get_post($post_id);
        if (!$post) {
            return $this->error(__('Post not found.', 'seopulse'), 404);
        }

        if (!current_user_can('edit_post', $post_id)) {
            return $this->error(__('Permission denied.', 'seopulse'), 403);
        }

        // Handle focus_keywords separately (v3.0+ multi-keyword support).
        // The key being present, not its value, decides: an explicit empty list means "remove them all".
        $has_focus_keywords = array_key_exists('focus_keywords', $data) && is_array($data['focus_keywords']);
        $focus_keywords     = $has_focus_keywords ? $data['focus_keywords'] : [];

        if ($has_focus_keywords) {
            // Sanitize keywords
            $focus_keywords = array_filter(array_map('sanitize_text_field', $focus_keywords));

            // Validate keyword format (min 2 chars, max 50 chars)
            foreach ($focus_keywords as $kw) {
                $len = mb_strlen($kw);
                if ($len < 2 || $len > 50) {
                    return $this->error(
                        __('Each focus keyword must be between 2 and 50 characters.', 'seopulse'),
                        400,
                    );
                }
            }

            // Remove duplicates (case-insensitive)
            $seen   = [];
            $unique = [];
            foreach ($focus_keywords as $kw) {
                $lower = mb_strtolower($kw);
                if (!isset($seen[ $lower ])) {
                    $seen[ $lower ] = true;
                    $unique[]       = $kw;
                }
            }
            $focus_keywords = $unique;

            // Save focus keywords, or remove them (and the legacy single keyword the reader falls back on)
            if (!empty($focus_keywords)) {
                update_post_meta($post_id, PostMeta::FOCUS_KEYWORDS, array_values($focus_keywords));
            } else {
                delete_post_meta($post_id, PostMeta::FOCUS_KEYWORDS);
                delete_post_meta($post_id, PostMeta::FOCUS_KEYWORD);
            }

            // Remove focus_keywords from data to avoid including it in meta_seo
            unset($data['focus_keywords']);
        }

        // Sanitize meta_seo data
        $sanitized = $this->sanitize_meta_data($data);

        // Merge with existing meta to avoid losing untouched fields
        $existing = get_post_meta($post_id, '_seopulse_meta_seo', true);
        if (!is_array($existing)) {
            $existing = [];
        }
        $merged = array_merge($existing, $sanitized);

        // No directive chosen: the post follows the template of its type again.
        if (array_key_exists('robots', $merged) && '' === $merged['robots']) {
            unset($merged['robots']);
        }

        // Save
        update_post_meta($post_id, '_seopulse_meta_seo', $merged);

        // Invalidate cache
        $cache = \SEOPulse\seopulse()->cache();
        $cache->delete_analysis($post_id);

        return $this->success(
            [
                'message' => __('Meta SEO updated successfully.', 'seopulse'),
                'meta'    => $sanitized,
            ],
        );
    }

    /**
     * Retrieves preview data
     *
     * @param WP_REST_Request $request Request
     * @return WP_REST_Response|WP_Error
     */
    public function get_preview_data(WP_REST_Request $request)
    {
        $post_id = $request->get_param('post_id');

        $post = get_post($post_id);
        if (!$post) {
            return $this->error(__('Post not found.', 'seopulse'), 404);
        }

        $meta = get_post_meta($post_id, '_seopulse_meta_seo', true);
        if (!is_array($meta)) {
            $meta = [];
        }

        $defaults = MetaSeoDefaults::get_post_defaults($post, $meta);

        return $this->success(
            [
                'google'   => [
                    'title'       => $defaults['title'],
                    'description' => $defaults['description'],
                    'url'         => get_permalink($post_id),
                ],
                'facebook' => [
                    'title'       => $defaults['og_title'],
                    'description' => $defaults['og_description'],
                    'image'       => $defaults['og_image'],
                ],
                'twitter'  => [
                    'title'       => $defaults['twitter_title'],
                    'description' => $defaults['twitter_description'],
                    'image'       => $defaults['twitter_image'],
                ],
            ],
        );
    }

    /**
     * Sanitizes meta data
     *
     * @param array $data Raw data
     * @return array Sanitized data
     */
    private function sanitize_meta_data(array $data): array
    {
        return \SEOPulse\Modules\MetaSeo\MetaSeoFields::sanitize($data);
    }
}
