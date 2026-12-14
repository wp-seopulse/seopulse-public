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
    exit;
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
        // Check for common schema plugins
        // Version constants are the reliable signal; the function/class checks are kept as a fallback.
        return (
            defined('WPSEO_VERSION') ||
            defined('RANK_MATH_VERSION') ||
            defined('AIOSEO_VERSION') ||
            function_exists('yoast_json_ld') ||
            function_exists('rank_math_the_schema') ||
            class_exists('AIOSEO\\Core\\Schema\\Schema') ||
            defined('SEOPRESS_VERSION') ||
            defined('THE_SEO_FRAMEWORK_VERSION')
        );
    }

    /**
     * Inject schemas in the frontend (wp_head or wp_footer)
     *
     * @return void
     */
    public static function inject_frontend(): void
    {
        $schemas = SchemaFactory::build_all();

        if (empty($schemas)) {
            return;
        }

        // If there are multiple schemas, strip individual @context and wrap in @graph
        if (count($schemas) > 1) {
            $graph = array_map(
                static function (array $schema): array {
                    unset($schema['@context']);

                    return $schema;
                },
                $schemas,
            );

            $output = [
                '@context' => 'https://schema.org',
                '@graph'   => $graph,
            ];
        } else {
            $output = reset($schemas);
        }

        self::render_jsonld($output);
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
     * Priority 20 — injected in footer, after all content is rendered.
     * WebSite/Organization schemas inject via wp_head separately.
     *
     * @return void
     */
    public static function register_frontend_hooks(): void
    {
        // Only inject if no conflicting plugins are doing it
        if (!self::has_existing_schema()) {
            add_action('wp_footer', [__CLASS__, 'inject_frontend'], 20);
        }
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

        add_action('wp_head', [__CLASS__, 'print_head_graph'], 5);
    }

    /**
     * Prints the head @graph: one script, no duplicated @id, only valid nodes.
     *
     * @return void
     */
    public static function print_head_graph(): void
    {
        /**
         * Filters the nodes of the head @graph.
         *
         * @since 1.9.0
         * @param array<int, array<string, mixed>> $nodes Schema nodes (a leading @context is stripped).
         */
        $nodes = apply_filters('seopulse_schema_head_nodes', []);

        if (!is_array($nodes) || empty($nodes)) {
            return;
        }

        $validator = SchemaFactory::get_validator();
        $seen      = [];
        $graph     = [];

        foreach ($nodes as $node) {
            if (!is_array($node) || empty($node['@type'])) {
                continue;
            }

            unset($node['@context']);

            // The first node holding an @id wins (Local SEO registers first).
            $id = $node['@id'] ?? null;
            if (is_string($id)) {
                if (isset($seen[ $id ])) {
                    continue;
                }
                $seen[ $id ] = true;
            }

            // Never print a node that would fail its own validation (e.g. LocalBusiness without address).
            if (!$validator->validate(['@context' => 'https://schema.org'] + $node)) {
                continue;
            }

            $graph[] = $node;
        }

        if (empty($graph)) {
            return;
        }

        self::render_jsonld(
            [
                '@context' => 'https://schema.org',
                '@graph'   => $graph,
            ],
        );
    }

    /**
     * REST API endpoint for fetching current page's schemas
     *
     * @return array<string, mixed>
     */
    public static function get_schemas_rest(): array
    {
        $schemas = SchemaFactory::build_all();

        if (empty($schemas)) {
            return [];
        }

        // If multiple schemas, strip individual @context and wrap in @graph
        if (count($schemas) > 1) {
            $graph = array_map(
                static function (array $schema): array {
                    unset($schema['@context']);

                    return $schema;
                },
                $schemas,
            );

            return [
                '@context' => 'https://schema.org',
                '@graph'   => $graph,
            ];
        }

        return reset($schemas);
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
        register_rest_route(
            'seopulse/v1',
            '/schema',
            [
                'methods'             => 'GET',
                'callback'            => [__CLASS__, 'rest_get_schemas'],
                'permission_callback' => [__CLASS__, 'rest_permission'],
                'args'                => [
                    'preview' => [
                        'type'              => 'string',
                        'sanitize_callback' => 'sanitize_text_field',
                        'default'           => '',
                    ],
                ],
            ],
        );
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

            return new \WP_Error(
                'rest_forbidden',
                'Unauthorized',
                ['status' => rest_authorization_required_code()],
            );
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
                return rest_ensure_response(
                    [
                        '_preview' => true,
                        '_note'    => 'No schemas available. Check that providers are enabled and content exists.',
                    ],
                );
            }

            $graph = array_map(
                static function (array $schema): array {
                    unset($schema['@context']);

                    return $schema;
                },
                $schemas,
            );

            return rest_ensure_response(
                [
                    '@context' => 'https://schema.org',
                    '@graph'   => $graph,
                    '_preview' => true,
                    '_note'    => 'Preview using sample content. Actual schemas depend on page context.',
                ],
            );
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
            'yoast'     => defined('WPSEO_VERSION') || function_exists('yoast_json_ld'),
            'rank_math' => defined('RANK_MATH_VERSION') || function_exists('rank_math_the_schema'),
            'aioseo'    => defined('AIOSEO_VERSION') || class_exists('AIOSEO\\Core\\Schema\\Schema'),
            'seopress'  => defined('SEOPRESS_VERSION'),
            'tsf'       => defined('THE_SEO_FRAMEWORK_VERSION'),
        ];
    }
}
