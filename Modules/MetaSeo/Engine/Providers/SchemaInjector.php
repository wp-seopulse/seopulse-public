<?php

/**
 * JSON-LD schema injector for frontend and API
 *
 * @package SEOPulse\Modules\MetaSeo\Engine\Providers
 * @since 1.0.0
 */

declare(strict_types=1);

namespace SEOPulse\Modules\MetaSeo\Engine\Providers;

if (!defined('ABSPATH')) {
    exit();
}

use SEOPulse\Modules\MetaSeo\Headless\HeadSettings;

/**
 * SchemaInjector — handles injection of JSON-LD schemas
 */
class SchemaInjector
{
    /**
     * Check if LD+JSON block already exists (to avoid conflicts with other plugins)
     *
     * @return bool
     */
    public static function has_existing_schema(): bool
    {
        return self::detected_plugin() !== null && !self::takes_over();
    }

    /**
     * SEOPulse steps aside while another SEO plugin is active (default).
     *
     * @since 2.2.0
     */
    public const MODE_STEP_ASIDE = 'step_aside';

    /**
     * SEOPulse prints its schemas and turns off the JSON-LD of the other SEO plugin.
     *
     * @since 2.2.0
     */
    public const MODE_REPLACE = 'replace';

    /**
     * Plugins whose JSON-LD output can be turned off by a documented filter. SEOPress has no global switch
     * (only one filter per schema type), so it always keeps the step-aside behaviour.
     *
     * @var string[]
     */
    private const TAKEOVER_SLUGS = ['yoast', 'rank-math', 'aioseo', 'seo-framework'];

    /**
     * What to do when another SEO plugin is active: 'step_aside' (default) or 'replace'.
     *
     * Stored in the Meta SEO global settings (`schema_cohabitation`). Anything else is read as 'step_aside'.
     *
     * @since 2.2.0
     */
    public static function cohabitation_mode(): string
    {
        $global = get_option(\SEOPulse\Core\Constants\Options::META_SEO_GLOBAL, []);
        $mode =
            is_array($global) && isset($global['schema_cohabitation'])
                ? (string) $global['schema_cohabitation']
                : self::MODE_STEP_ASIDE;

        /**
         * Filters the cohabitation mode.
         *
         * @since 2.2.0
         * @param string $mode 'step_aside' or 'replace'.
         */
        $mode = apply_filters('seopulse_schema_cohabitation_mode', $mode);

        return $mode === self::MODE_REPLACE ? self::MODE_REPLACE : self::MODE_STEP_ASIDE;
    }

    /**
     * Whether the detected plugin's JSON-LD can be turned off by SEOPulse.
     *
     * @since 2.2.0
     */
    public static function can_take_over(): bool
    {
        $plugin = self::detected_plugin();

        return $plugin !== null && in_array($plugin['slug'], self::TAKEOVER_SLUGS, true);
    }

    /**
     * Whether SEOPulse prints the schemas and turns off the other plugin's JSON-LD (mode 'replace' and a plugin
     * that can be turned off).
     *
     * @since 2.2.0
     */
    public static function takes_over(): bool
    {
        return self::can_take_over() && self::cohabitation_mode() === self::MODE_REPLACE;
    }

    /**
     * Turns off the JSON-LD of the detected plugin (only when takes_over()). Safe to call several times.
     *
     * Documented switches: Yoast `wpseo_json_ld_output`, Rank Math `rank_math/json_ld`, All in One SEO
     * `aioseo_schema_disable`, The SEO Framework `the_seo_framework_json_*_output`.
     *
     * @since 2.2.0
     */
    public static function register_takeover(): void
    {
        if (!self::takes_over()) {
            return;
        }

        $plugin = self::detected_plugin();

        switch ($plugin['slug'] ?? '') {
            case 'yoast':
                add_filter('wpseo_json_ld_output', '__return_false', PHP_INT_MAX);
                break;
            case 'rank-math':
                add_filter('rank_math/json_ld', '__return_empty_array', PHP_INT_MAX);
                break;
            case 'aioseo':
                add_filter('aioseo_schema_disable', '__return_true', PHP_INT_MAX);
                break;
            case 'seo-framework':
                foreach (['breadcrumb', 'search', 'knowledge'] as $kind) {
                    add_filter('the_seo_framework_json_' . $kind . '_output', '__return_false', PHP_INT_MAX);
                }
                break;
        }
    }

    /**
     * The other SEO plugin that prints structured data, when there is one.
     *
     * While it is active SEOPulse prints no schema of its own (no @graph, no editor panel schema), so that a
     * page never carries two. Version constants are the reliable signal; the function/class checks are kept as
     * a fallback. The first match wins, in this order: Yoast SEO, Rank Math, All in One SEO, SEOPress,
     * The SEO Framework. Names are brand names, they are not translated.
     *
     * @return array{slug: string, name: string}|null
     * @since 2.2.0
     */
    public static function detected_plugin(): ?array
    {
        if (defined('WPSEO_VERSION') || function_exists('yoast_json_ld')) {
            return ['slug' => 'yoast', 'name' => 'Yoast SEO'];
        }

        if (defined('RANK_MATH_VERSION') || function_exists('rank_math_the_schema')) {
            return ['slug' => 'rank-math', 'name' => 'Rank Math SEO'];
        }

        if (defined('AIOSEO_VERSION') || class_exists('AIOSEO\\Core\\Schema\\Schema')) {
            return ['slug' => 'aioseo', 'name' => 'All in One SEO'];
        }

        if (defined('SEOPRESS_VERSION')) {
            return ['slug' => 'seopress', 'name' => 'SEOPress'];
        }

        if (defined('THE_SEO_FRAMEWORK_VERSION')) {
            return ['slug' => 'seo-framework', 'name' => 'The SEO Framework'];
        }

        return null;
    }

    /**
     * What a screen needs to tell the person that SEOPulse prints no schema (and why).
     *
     * `active` is true while SEOPulse steps aside; `takeover` is true when it prints and turns the other plugin's
     * JSON-LD off instead; `can_take_over` tells whether the plugin allows it.
     *
     * @return array{active: bool, takeover: bool, can_take_over: bool, slug: string, name: string, help_url: string}
     * @since 2.2.0
     */
    public static function conflict_state(): array
    {
        $plugin = self::detected_plugin();

        /**
         * Filters the address of the help page shown with the notice "schemas are not printed while another SEO
         * plugin is active".
         *
         * @since 2.2.0
         * @param string $url Help page.
         */
        $url = apply_filters('seopulse_schema_conflict_help_url', 'https://wordpress.org/plugins/seopulse/#faq');

        return [
            'active' => $plugin !== null && !self::takes_over(),
            'takeover' => self::takes_over(),
            'can_take_over' => self::can_take_over(),
            'slug' => $plugin['slug'] ?? '',
            'name' => $plugin['name'] ?? '',
            'help_url' => is_string($url) ? esc_url_raw($url) : '',
        ];
    }

    /**
     * Prints the page's schemas as one @graph (see build_graph()).
     *
     * Kept for callers written when the page schemas were printed in the footer on their own.
     *
     * @return void
     */
    public static function inject_frontend(): void
    {
        self::print_head_graph();
    }

    /**
     * Render a JSON-LD script tag with proper encoding
     *
     * @param array<string, mixed> $data Schema data to encode
     *
     * @return void
     */
    private static function render_jsonld(array $data): void
    {
        // JSON_HEX_TAG | JSON_HEX_AMP are passed explicitly (wp_json_encode does not add them):
        // they prevent </script> injection in JSON-LD context.
        $json = wp_json_encode($data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        if (!is_string($json)) {
            return;
        }

        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the JSON is encoded with JSON_HEX_TAG|JSON_HEX_AMP; esc_html would break JSON-LD.
        echo '<script type="application/ld+json">' . $json . "</script>\n";
    }

    /**
     * Public wrapper for rendering JSON-LD from outside this class.
     *
     * @param array<string, mixed> $data Schema data to encode
     *
     * @return void
     */
    public static function render_jsonld_public(array $data): void
    {
        self::render_jsonld($data);
    }

    /**
     * Register hooks for frontend injection
     *
     * The page's schemas now join the single @graph printed in wp_head (register_head_graph()), so there is
     * nothing left to print in the footer: this keeps the call of the modules working.
     *
     * @return void
     */
    public static function register_frontend_hooks(): void
    {
        self::register_head_graph();
    }

    /**
     * Register hooks for head injection (WebSite, Organization, SearchAction)
     *
     * @deprecated 1.9.0 Contribute nodes through register_head_graph() and the
     *             `seopulse_schema_head_nodes` filter instead.
     *
     * Priority 5 to output after meta tags.
     *
     * @param callable $callback
     *
     * @return void
     */
    public static function register_head_hooks(callable $callback): void
    {
        if (!self::has_existing_schema()) {
            add_action('wp_head', $callback, 5);
        }
    }

    /**
     * Whether the head @graph hook has already been registered (it must be registered once).
     *
     * @var bool
     */
    private static bool $head_graph_registered = false;

    /**
     * Registers the single @graph printed in wp_head.
     *
     * Modules contribute nodes through the `seopulse_schema_head_nodes` filter
     * (WebSite/Organization from Meta SEO, LocalBusiness from Local SEO), so that
     * `@id` references (publisher, isPartOf…) always resolve inside the same script.
     * Safe to call from several modules.
     *
     * @return void
     */
    public static function register_head_graph(): void
    {
        if (self::$head_graph_registered || self::has_existing_schema()) {
            return;
        }

        self::$head_graph_registered = true;

        self::register_takeover();

        add_action('wp_head', [__CLASS__, 'print_head_graph'], 5);
    }

    /**
     * Prints the page's single @graph in wp_head: one script, no duplicated @id, only valid nodes.
     *
     * @return void
     */
    public static function print_head_graph(): void
    {
        $graph = self::build_graph();

        if (empty($graph)) {
            return;
        }

        self::render_jsonld([
            '@context' => 'https://schema.org',
            '@graph' => $graph,
        ]);
    }

    /**
     * Builds the nodes of the page's @graph, linked by @id.
     *
     * Sources, in order: the site-wide nodes of the modules (WebSite, Organization, LocalBusiness: filter
     * `seopulse_schema_head_nodes`), the schemas of the page providers (WebPage, Article, the editor panel's
     * schemas...), the BreadcrumbList and the nodes of add-ons (filter `seopulse_schema_graph_nodes`).
     *
     * @return array<int, array<string, mixed>> Nodes without @context.
     */
    public static function build_graph(): array
    {
        /**
         * Filters the site-wide nodes of the @graph.
         *
         * @since 1.9.0
         * @param array<int, array<string, mixed>> $nodes Schema nodes (a leading @context is stripped).
         */
        $head = apply_filters('seopulse_schema_head_nodes', []);
        $head = is_array($head) ? $head : [];

        $validator = SchemaFactory::get_validator();
        $nodes = [];

        foreach ($head as $node) {
            if (!is_array($node) || empty($node['@type'])) {
                continue;
            }

            // Never print a node that would fail its own validation (e.g. LocalBusiness without address).
            if ($validator->validate(['@context' => 'https://schema.org'] + array_diff_key($node, ['@context' => 1]))) {
                $nodes[] = $node;
            }
        }

        foreach (SchemaFactory::build_all() as $schema) {
            foreach (isset($schema['@graph']) && is_array($schema['@graph']) ? $schema['@graph'] : [$schema] as $node) {
                $nodes[] = $node;
            }
        }

        $breadcrumb = \SEOPulse\Modules\MetaSeo\BreadcrumbRenderer::is_enabled()
            ? (new \SEOPulse\Modules\MetaSeo\BreadcrumbRenderer())->build_json_ld()
            : [];

        if ($breadcrumb !== []) {
            $nodes[] = $breadcrumb;
        }

        /**
         * Lets an add-on add nodes to the page's @graph (they are linked to the WebPage like the others).
         *
         * @since 2.2.0
         * @param array<int, array<string, mixed>> $nodes Nodes to add (a leading @context is stripped).
         */
        $extra = apply_filters('seopulse_schema_graph_nodes', []);

        foreach (is_array($extra) ? $extra : [] as $node) {
            if (is_array($node) && !empty($node['@type'])) {
                $nodes[] = $node;
            }
        }

        return self::link_graph($nodes);
    }

    /**
     * Gives every node of a @graph a stable @id and links them: WebPage → WebSite, WebPage → BreadcrumbList,
     * the page's main nodes → WebPage.
     *
     * - First node of an @id wins (Local SEO registers first); a node of the same type without an @id gets
     *   `{page}#{type}` and `-2`, `-3`... when there are several.
     * - The WebSite node is added on every page (the home page already carries the full one).
     * - A reference to a node of this site that is not in the graph is dropped, so nothing points nowhere.
     *
     * @param array<int, array<string, mixed>> $nodes Nodes, with or without @context.
     *
     * @return array<int, array<string, mixed>>
     * @since 2.2.0
     */
    public static function link_graph(array $nodes): array
    {
        $site = home_url('/');
        $page = self::page_url();
        $out = [];
        $ids = [];

        foreach ($nodes as $node) {
            if (!is_array($node) || empty($node['@type'])) {
                continue;
            }

            unset($node['@context']);
            $type = self::main_type($node);

            if (!isset($node['@id']) || !is_string($node['@id']) || $node['@id'] === '') {
                $base = match (true) {
                    $type === 'WebSite' => $site . '#website',
                    $type === 'BreadcrumbList' => $page . '#breadcrumb',
                    $type === 'WebPage' => $page . '#webpage',
                    default => $page . '#' . strtolower(preg_replace('/[^A-Za-z0-9]+/', '', $type) ?? $type),
                };

                $id = $base;
                for ($n = 2; isset($ids[$id]); $n++) {
                    $id = $base . '-' . $n;
                }
                $node['@id'] = $id;
            } elseif (isset($ids[$node['@id']])) {
                continue;
            }

            $ids[$node['@id']] = $type;
            $out[] = $node;
        }

        $by_type = static function (array $types) use ($out): ?string {
            foreach ($out as $node) {
                if (in_array(self::main_type($node), $types, true)) {
                    return $node['@id'];
                }
            }

            return null;
        };

        $org = $by_type(['Organization', 'LocalBusiness', 'Corporation', 'NGO', 'OnlineStore', 'Store', 'Restaurant']);
        $site_id = $by_type(['WebSite']);

        // The WebSite node on every page (the home page prints the full one with its search action).
        if ($site_id === null && self::website_enabled() && $out !== []) {
            $website = [
                '@type' => 'WebSite',
                '@id' => $site . '#website',
                'url' => $site,
                'name' => html_entity_decode((string) get_bloginfo('name'), ENT_QUOTES, 'UTF-8'),
            ];

            if ($org !== null) {
                $website['publisher'] = ['@id' => $org];
            }

            array_unshift($out, $website);
            $site_id = $website['@id'];
        }

        $web_page = $by_type(['WebPage', 'CollectionPage', 'ItemPage', 'ProfilePage', 'AboutPage', 'ContactPage']);
        $breadcrumb = $by_type(['BreadcrumbList']);

        // A post has no WebPage node of its own: the one the page's entities point at is added.
        if ($web_page === null && is_singular() && $out !== []) {
            $post = get_queried_object();
            $web_node = ['@type' => 'WebPage', '@id' => $page . '#webpage', 'url' => $page];

            if ($post instanceof \WP_Post) {
                $web_node['name'] = html_entity_decode(get_the_title($post), ENT_QUOTES, 'UTF-8');
                $web_node['datePublished'] = get_the_date('c', $post);
                $web_node['dateModified'] = get_the_modified_date('c', $post);
            }

            $language = get_bloginfo('language');
            if (is_string($language) && $language !== '') {
                $web_node['inLanguage'] = $language;
            }

            $out[] = $web_node;
            $web_page = $web_node['@id'];
            $ids[$web_page] = 'WebPage';
        }

        foreach ($out as $i => $node) {
            $type = self::main_type($node);

            if ($web_page !== null && $node['@id'] === $web_page && $type === 'WebPage') {
                if ($site_id !== null && !isset($node['isPartOf'])) {
                    $node['isPartOf'] = ['@id' => $site_id];
                }
                if ($breadcrumb !== null && !isset($node['breadcrumb'])) {
                    $node['breadcrumb'] = ['@id' => $breadcrumb];
                }
            } elseif ($web_page !== null && self::is_main_entity($type)) {
                // A page's own entity points at the page, however the provider wrote the link.
                $main = $node['mainEntityOfPage'] ?? null;
                $url = is_array($main) && isset($main['@id']) && is_string($main['@id']) ? $main['@id'] : null;

                if (
                    $main === null ||
                    ($url !== null && (!isset($ids[$url]) || $ids[$url] === 'WebPage') && $url !== $web_page)
                ) {
                    $node['mainEntityOfPage'] = ['@id' => $web_page];
                }
                if (
                    in_array(
                        $type,
                        ['Article', 'BlogPosting', 'NewsArticle', 'TechArticle', 'SocialMediaPosting'],
                        true,
                    ) &&
                    !isset($node['isPartOf'])
                ) {
                    $node['isPartOf'] = ['@id' => $web_page];
                }
            }

            $out[$i] = self::drop_dangling(
                $node,
                $ids + [$site . '#website' => 'WebSite'] + ($site_id !== null ? [$site_id => 'WebSite'] : []),
                $site,
            );
        }

        return array_values($out);
    }

    /**
     * Type of a node (the first one when it has several).
     *
     * @param array<string, mixed> $node
     */
    private static function main_type(array $node): string
    {
        $type = $node['@type'] ?? '';

        return is_array($type) ? (string) ($type[0] ?? '') : (string) $type;
    }

    /**
     * Whether a type is the main entity of a page (it gets `mainEntityOfPage`).
     */
    private static function is_main_entity(string $type): bool
    {
        return in_array(
            $type,
            [
                'Article',
                'BlogPosting',
                'NewsArticle',
                'TechArticle',
                'SocialMediaPosting',
                'Product',
                'Recipe',
                'Event',
                'Course',
                'VideoObject',
                'SoftwareApplication',
                'JobPosting',
                'Service',
                'Review',
                'FAQPage',
                'QAPage',
                'DiscussionForumPosting',
                'Dataset',
                'Book',
                'Movie',
            ],
            true,
        );
    }

    /**
     * Address of the page the graph describes (without query string).
     */
    private static function page_url(): string
    {
        if (is_singular()) {
            $url = get_permalink(get_queried_object_id());

            if (is_string($url) && $url !== '') {
                return $url;
            }
        }

        $object = get_queried_object();

        if ($object instanceof \WP_Term) {
            $link = get_term_link($object);

            if (is_string($link)) {
                return $link;
            }
        }

        if (is_author() && $object instanceof \WP_User) {
            return get_author_posts_url($object->ID);
        }

        // Plain permalinks carry the page in the query string; pretty ones only in the path.
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
        $uri = isset($_SERVER['REQUEST_URI']) ? esc_url_raw(wp_unslash((string) $_SERVER['REQUEST_URI'])) : '';
        $path = (string) wp_parse_url($uri, PHP_URL_PATH);
        $query = get_option('permalink_structure') ? '' : (string) wp_parse_url($uri, PHP_URL_QUERY);

        return home_url($path === '' ? '/' : $path) . ($query !== '' ? '?' . $query : '');
    }

    /**
     * Whether the WebSite node is on (same switch as the home page's).
     */
    private static function website_enabled(): bool
    {
        $global = get_option(\SEOPulse\Core\Constants\Options::META_SEO_GLOBAL, []);

        return !is_array($global) ||
            !isset($global['schema_website_enabled']) ||
            (bool) $global['schema_website_enabled'];
    }

    /**
     * Removes the references to a node of this site that the graph does not hold.
     *
     * @param array<string, mixed> $node Node.
     * @param array<string, string> $ids Ids of the graph.
     * @param string $site Home URL.
     *
     * @return array<string, mixed>
     */
    private static function drop_dangling(array $node, array $ids, string $site): array
    {
        foreach ($node as $key => $value) {
            if (!is_array($value) || $key === '@type') {
                continue;
            }

            $keys = array_keys($value);

            // A reference: {"@id": "..."} and nothing else.
            if ($keys === ['@id'] && is_string($value['@id'])) {
                if (
                    str_starts_with($value['@id'], $site) &&
                    str_contains($value['@id'], '#') &&
                    !isset($ids[$value['@id']])
                ) {
                    unset($node[$key]);
                }
                continue;
            }

            if ($key !== '@id') {
                $clean = self::drop_dangling($value, $ids, $site);
                $node[$key] = array_is_list($value) ? array_values($clean) : $clean;
            }
        }

        return $node;
    }

    /**
     * REST API endpoint for fetching current page's schemas
     *
     * @return array<string, mixed>
     */
    public static function get_schemas_rest(): array
    {
        $graph = self::build_graph();

        if (empty($graph)) {
            return [];
        }

        return [
            '@context' => 'https://schema.org',
            '@graph' => $graph,
        ];
    }

    /**
     * Register REST endpoint for schemas
     *
     * @return void
     */
    public static function register_rest_endpoint(): void
    {
        // The public variant returns the same JSON-LD that is already printed in the
        // <head> of every page, but it is a public route a classic site has no use
        // for: it follows the same switch as the headless "head" routes (off by default,
        // on when a front-end URL is set). The ?preview=1 variant is for administrators
        // only and is checked in permission_callback() and again in the callback.
        register_rest_route('seopulse/v1', '/schema', [
            'methods' => 'GET',
            'callback' => [__CLASS__, 'rest_get_schemas'],
            'permission_callback' => [__CLASS__, 'rest_permission'],
            'args' => [
                'preview' => [
                    'type' => 'string',
                    'sanitize_callback' => 'sanitize_text_field',
                    'default' => '',
                ],
            ],
        ]);
    }

    /**
     * Permission check of the schema route.
     *
     * - ?preview=1: administrators only (manage_options).
     * - otherwise: public, but only while the headless endpoints are enabled
     *   (HeadSettings::endpoint_enabled()); when they are off the route answers 404
     *   like a route that does not exist.
     *
     * @param \WP_REST_Request $request REST request.
     *
     * @return bool|\WP_Error
     */
    public static function rest_permission(\WP_REST_Request $request)
    {
        if ($request->get_param('preview') === '1') {
            if (current_user_can('manage_options')) {
                return true;
            }

            return new \WP_Error('rest_forbidden', 'Unauthorized', ['status' => rest_authorization_required_code()]);
        }

        if (!HeadSettings::endpoint_enabled()) {
            return new \WP_Error(
                'rest_no_route',
                __('No route was found matching the URL and request method.', 'seopulse'),
                ['status' => 404],
            );
        }

        return true;
    }

    /**
     * REST callback to get schemas
     *
     * @param \WP_REST_Request $request REST request.
     *
     * @return \WP_REST_Response
     */
    public static function rest_get_schemas(\WP_REST_Request $request): \WP_REST_Response
    {
        // Admin preview mode — bypasses should_inject, uses sample content
        if ($request->get_param('preview') === '1') {
            if (!current_user_can('manage_options')) {
                return new \WP_REST_Response(['error' => 'Unauthorized'], 403);
            }

            $schemas = SchemaFactory::build_all_preview();

            if (empty($schemas)) {
                return rest_ensure_response([
                    '_preview' => true,
                    '_note' => 'No schemas available. Check that providers are enabled and content exists.',
                ]);
            }

            $graph = array_map(static function (array $schema): array {
                unset($schema['@context']);

                return $schema;
            }, $schemas);

            return rest_ensure_response([
                '@context' => 'https://schema.org',
                '@graph' => $graph,
                '_preview' => true,
                '_note' => 'Preview using sample content. Actual schemas depend on page context.',
            ]);
        }

        return rest_ensure_response(self::get_schemas_rest());
    }

    /**
     * Detect and respect existing schema plugins
     *
     * Returns info about conflicting schema plugins
     *
     * @return array<string, bool>
     */
    public static function get_schema_conflicts(): array
    {
        return [
            'yoast' => defined('WPSEO_VERSION') || function_exists('yoast_json_ld'),
            'rank_math' => defined('RANK_MATH_VERSION') || function_exists('rank_math_the_schema'),
            'aioseo' => defined('AIOSEO_VERSION') || class_exists('AIOSEO\\Core\\Schema\\Schema'),
            'seopress' => defined('SEOPRESS_VERSION'),
            'tsf' => defined('THE_SEO_FRAMEWORK_VERSION'),
        ];
    }
}
