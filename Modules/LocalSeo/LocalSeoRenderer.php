<?php

/**
 * Builds the JSON-LD node of the Local SEO module
 *
 * @package SEOPulse\Modules\LocalSeo
 * @since 1.0.0
 */

declare(strict_types=1);

namespace SEOPulse\Modules\LocalSeo;

use SEOPulse\Core\Constants\Options;
use SEOPulse\Core\Module\ModuleManager;
use SEOPulse\Modules\MetaSeo\Engine\Providers\SchemaInjector;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * LocalSeoRenderer class
 *
 * The node is not printed here: LocalSeoModule hands it to the single @graph that
 * SchemaInjector prints in wp_head (see the `seopulse_schema_head_nodes` filter).
 */
class LocalSeoRenderer
{
    /**
     * Whether the Local SEO JSON-LD is (or will be) printed on the frontend.
     *
     * Other providers use it to avoid emitting a second Organization node. It mirrors
     * what is really printed: no name, or a business type without address, means no node
     * (SchemaValidator would reject it), and therefore no claim on the #organization @id.
     *
     * @return bool
     */
    public static function is_output_active(): bool
    {
        return self::stored_settings() !== null;
    }

    /**
     * The Local SEO JSON-LD node, with the @id other schemas use to reference the Organization.
     *
     * @return array<string, mixed>|null Null when nothing should be printed.
     */
    public static function get_node(): ?array
    {
        $settings = self::stored_settings();

        return $settings === null ? null : self::build_node($settings);
    }

    /**
     * Turns (sanitized) settings into the final node.
     *
     * Also used by the admin preview, so what is previewed is exactly what is printed.
     *
     * @param array<string, mixed> $settings Sanitized settings.
     * @return array<string, mixed>
     */
    public static function build_node(array $settings): array
    {
        $site = home_url('/');
        $node = $settings;

        $node['@context'] = 'https://schema.org';

        if (empty($node['@id'])) {
            $node['@id'] = $site . '#organization';
        }

        if (empty($node['url'])) {
            $node['url'] = $site;
        }

        if (!empty($node['logo']) && is_string($node['logo'])) {
            $node['logo'] = [
                '@type'      => 'ImageObject',
                '@id'        => $site . '#logo',
                'url'        => $node['logo'],
                'contentUrl' => $node['logo'],
            ];
        }

        if (!empty($node['founder']) && is_string($node['founder'])) {
            $node['founder'] = [
                '@type' => 'Person',
                'name'  => $node['founder'],
            ];
        }

        /**
         * Filters the Local SEO JSON-LD node.
         *
         * @since 1.9.0
         * @param array<string, mixed> $node Node.
         */
        $filtered = apply_filters('seopulse_local_seo_node', $node);

        return is_array($filtered) ? $filtered : $node;
    }

    /**
     * Prints the node as a standalone script.
     *
     * @deprecated 1.9.0 The node is printed by the shared @graph (SchemaInjector::print_head_graph()).
     *
     * @return void
     */
    public function inject_jsonld(): void
    {
        $node = self::get_node();

        if ($node === null) {
            return;
        }

        SchemaInjector::render_jsonld_public($node);
    }

    /**
     * Stored settings when they should produce a node, null otherwise.
     *
     * @return array<string, mixed>|null
     */
    private static function stored_settings(): ?array
    {
        if (!ModuleManager::instance()->isModuleEnabled('local_seo') || SchemaInjector::has_existing_schema()) {
            return null;
        }

        $settings = get_option(Options::LOCAL_SEO, []);

        if (!is_array($settings) || empty($settings['@context']) || empty($settings['name'])) {
            return null;
        }

        $types       = (array) ($settings['@type'] ?? []);
        $is_business = !empty(array_intersect($types, LocalSeoValidator::local_business_types()));

        // Google requires an address for local businesses.
        if ($is_business && empty($settings['address'])) {
            return null;
        }

        return $settings;
    }
}
