<?php

/**
 * WebSite + SearchAction + Organization schema provider for JSON-LD
 *
 * Injects site-wide schemas on the homepage only.
 *
 * @package SEOPulse\Modules\MetaSeo\Engine\Providers
 * @since 1.0.0
 */

declare(strict_types=1);

namespace SEOPulse\Modules\MetaSeo\Engine\Providers;

if (!defined('ABSPATH')) {
    exit();
}

use SEOPulse\Core\Constants\Options;

/**
 * WebSiteProvider — generates WebSite + SearchAction + Organization schemas
 * for the homepage only, as nodes of the head @graph.
 */
final class WebSiteProvider implements SchemaProvider
{
    /**
     * Store error message
     *
     * @var string|null
     */
    private ?string $error = null;

    /**
     * Get the schema type
     *
     * @return string
     */
    public function get_type(): string
    {
        return 'WebSite';
    }

    /**
     * Check if this provider should inject on the current request
     *
     * Only inject on the homepage to avoid duplication.
     *
     * @return bool
     */
    public function should_inject(): bool
    {
        // Check admin toggle (default: enabled)
        $settings = get_option(Options::META_SEO_GLOBAL, []);
        if (is_array($settings) && isset($settings['schema_website_enabled']) && !$settings['schema_website_enabled']) {
            return false;
        }

        return is_front_page();
    }

    /**
     * Build the WebSite schema with SearchAction and Organization
     *
     * Returns an @graph array containing WebSite + Organization.
     *
     * @return array<string, mixed>
     */
    public function build(): array
    {
        $site_url = home_url('/');
        $site_name = get_bloginfo('name');
        $site_desc = get_bloginfo('description');

        // WebSite schema
        $website = [
            '@type' => 'WebSite',
            '@id' => $site_url . '#website',
            'url' => $site_url,
            'name' => $site_name,
        ];

        // The sitelinks search box is no longer displayed by Google: the markup is optional.
        if ($this->is_search_action_enabled()) {
            $website['potentialAction'] = $this->build_search_action($site_url);
        }

        if (!empty($site_desc)) {
            $website['description'] = $site_desc;
        }

        // Single source of the Organization node (same one used on inner pages)
        $org = (new OrgSchemaProvider())->build();
        unset($org['@context']);

        if (!empty($org)) {
            $website['publisher'] = ['@id' => $site_url . '#organization'];
        }

        $graph = [$website];

        // Local SEO prints its own Organization/LocalBusiness node (same @id) in the same @graph
        if (!empty($org) && !\SEOPulse\Modules\LocalSeo\LocalSeoRenderer::is_output_active()) {
            $graph[] = $org;
        }

        return [
            '@context' => 'https://schema.org',
            '@graph' => $graph,
        ];
    }

    /**
     * Validate the schema
     *
     * @return bool
     */
    public function validate(): bool
    {
        $site_name = get_bloginfo('name');

        if (empty($site_name)) {
            $this->error = 'WebSite requires site name';

            return false;
        }

        $this->error = null;

        return true;
    }

    /**
     * Get error message if validation failed
     *
     * @return string|null
     */
    public function get_error(): ?string
    {
        return $this->error;
    }

    /**
     * Whether the SearchAction is output (setting `schema_search_action_enabled`, default: enabled).
     *
     * @return bool
     */
    private function is_search_action_enabled(): bool
    {
        $settings = get_option(Options::META_SEO_GLOBAL, []);

        return !is_array($settings) ||
            !isset($settings['schema_search_action_enabled']) ||
            (bool) $settings['schema_search_action_enabled'];
    }

    /**
     * Build the SearchAction schema for WordPress native search
     *
     * @param string $site_url Site URL.
     *
     * @return array<string, mixed>
     */
    private function build_search_action(string $site_url): array
    {
        $search_url = $site_url . '?s={search_term_string}';

        return [
            '@type' => 'SearchAction',
            'target' => [
                '@type' => 'EntryPoint',
                'urlTemplate' => $search_url,
            ],
            'query-input' => 'required name=search_term_string',
        ];
    }
}
