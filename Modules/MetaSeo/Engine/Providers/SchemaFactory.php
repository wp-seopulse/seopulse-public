<?php

/**
 * JSON-LD schema factory with registry
 *
 * @package SEOPulse\Modules\MetaSeo\Engine\Providers
 * @since 1.0.0
 */

declare(strict_types=1);

namespace SEOPulse\Modules\MetaSeo\Engine\Providers;

if (!defined('ABSPATH')) {
    exit;
}

use SEOPulse\Core\Constants\Options;

/**
 * SchemaFactory — central registry and factory for schema providers
 */
class SchemaFactory
{
    /**
     * Registered schema providers
     *
     * @var array<string, SchemaProvider>
     */
    private static array $providers = [];

    /**
     * Validator instance
     *
     * @var SchemaValidator
     */
    private static SchemaValidator $validator;

    /**
     * Initialize the factory
     *
     * @return void
     */
    public static function init(): void
    {
        if (!isset(self::$validator)) {
            self::$validator = new SchemaValidator();
        }
    }

    /**
     * Register a schema provider
     *
     * @param string $key Unique identifier for the provider
     * @param SchemaProvider $provider Provider instance
     *
     * @return void
     */
    public static function register(string $key, SchemaProvider $provider): void
    {
        self::init();
        self::$providers[ $key ] = $provider;
    }

    /**
     * Get a registered provider
     *
     * @param string $key Provider key
     *
     * @return SchemaProvider|null
     */
    public static function get(string $key): ?SchemaProvider
    {
        return self::$providers[ $key ] ?? null;
    }

    /**
     * Check if a provider is registered
     *
     * @param string $key Provider key
     *
     * @return bool
     */
    public static function has(string $key): bool
    {
        return isset(self::$providers[ $key ]);
    }

    /**
     * Get all registered providers
     *
     * @return array<string, SchemaProvider>
     */
    public static function get_all(): array
    {
        return self::$providers;
    }

    /**
     * Unregister a provider
     *
     * @param string $key Provider key
     *
     * @return void
     */
    public static function unregister(string $key): void
    {
        unset(self::$providers[ $key ]);
    }

    /**
     * Build all schemas that should inject (valid ones)
     *
     * @return array<int, array<string, mixed>>
     */
    public static function build_all(): array
    {
        self::init();
        $schemas = [];

        foreach (self::$providers as $key => $provider) {
            // Skip website provider — injected separately via wp_head
            if ($key === 'website') {
                continue;
            }

            // Only process providers that should inject on this request
            if (!$provider->should_inject()) {
                continue;
            }

            // A provider that holds several schemas (the editor panel) returns them all through build_nodes()
            $nodes = method_exists($provider, 'build_nodes') ? $provider->build_nodes() : [$provider->build()];

            foreach ($nodes as $schema) {
                // Nothing to print (e.g. missing data): not an error, no log noise
                if (empty($schema)) {
                    continue;
                }

                // Validate
                if (!self::$validator->validate($schema)) {
                    // Log validation error but don't inject
                    if (defined('WP_DEBUG') && WP_DEBUG) {
                        $logger = \SEOPulse\seopulse_get_service('Logger');
                        if ($logger instanceof \SEOPulse\Core\Logger) {
                            $logger->warning(
                                'Schema validation error',
                                [
                                    'provider' => $provider->get_type(),
                                    'error'    => self::$validator->get_error(),
                                ],
                            );
                        }
                    }
                    continue;
                }

                $schemas[] = $schema;
            }
        }

        return $schemas;
    }

    /**
     * Build a single provider's schema
     *
     * @param string $key Provider key
     *
     * @return array<string, mixed>|null
     */
    public static function build(string $key): ?array
    {
        $provider = self::get($key);

        if (!$provider) {
            return null;
        }

        $schema = $provider->build();

        self::init();
        if (!self::$validator->validate($schema)) {
            return null;
        }

        return $schema;
    }

    /**
     * Get the validator instance
     *
     * @return SchemaValidator
     */
    public static function get_validator(): SchemaValidator
    {
        self::init();

        return self::$validator;
    }

    /**
     * Build all schemas for admin preview (bypasses should_inject, uses sample content).
     *
     * Site-level providers (website, organization) and the Local SEO node build directly.
     * Post-dependent providers (article, webpage, product) use the most recent published
     * post/page/product. FAQ is skipped (requires actual FAQ data on a specific post).
     *
     * @return array<int, array<string, mixed>>
     */
    public static function build_all_preview(): array
    {
        self::init();
        $schemas  = [];
        $settings = get_option(Options::META_SEO_GLOBAL, []);
        $settings = is_array($settings) ? $settings : [];

        $enabled = static fn (string $toggle): bool => (bool) ($settings[ $toggle ] ?? true);

        // The Local SEO node replaces the standalone Organization when it prints one
        $local = \SEOPulse\Modules\LocalSeo\LocalSeoRenderer::get_node();
        if ($local !== null && self::$validator->validate($local)) {
            $schemas[] = $local;
        }

        // Site-level providers (no post context needed)
        foreach (['website', 'organization'] as $key) {
            if (!isset(self::$providers[ $key ]) || !$enabled('schema_website_enabled')) {
                continue;
            }

            if ($key === 'organization' && $local !== null) {
                continue;
            }

            $schema = self::$providers[ $key ]->build();
            if (!empty($schema) && self::$validator->validate($schema)) {
                $schemas[] = $schema;
            }
        }

        // Post-dependent providers: provider key => [sample post type, settings toggle]
        $samples = [
            'article' => ['post', 'schema_article_enabled'],
            'webpage' => ['page', 'schema_article_enabled'],
            'product' => ['product', 'schema_product_enabled'],
        ];

        foreach ($samples as $key => [$post_type, $toggle]) {
            if (!isset(self::$providers[ $key ]) || !$enabled($toggle)) {
                continue;
            }

            if ($key === 'product' && !function_exists('wc_get_product')) {
                continue;
            }

            $schema = self::build_with_sample_post($key, $post_type);
            if (!empty($schema) && self::$validator->validate($schema)) {
                $schemas[] = $schema;
            }
        }

        return $schemas;
    }

    /**
     * Builds a provider's schema with the latest published post of a type as global $post.
     *
     * @param string $key Provider key.
     * @param string $post_type Sample post type.
     *
     * @return array<string, mixed>
     */
    private static function build_with_sample_post(string $key, string $post_type): array
    {
        $sample = get_posts(
            [
                'post_type'   => $post_type,
                'post_status' => 'publish',
                'numberposts' => 1,
                'orderby'     => 'date',
                'order'       => 'DESC',
            ],
        );

        if (empty($sample)) {
            return [];
        }

        global $post;
        $original = $post;
        $post     = $sample[0]; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
        setup_postdata($post);

        $schema = self::$providers[ $key ]->build();

        wp_reset_postdata();
        $post = $original; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

        return $schema;
    }

    /**
     * Clear all providers (useful for testing)
     *
     * @return void
     */
    public static function clear(): void
    {
        self::$providers = [];
    }
}
