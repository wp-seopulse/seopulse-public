<?php

/**
 * Organization JSON-LD schema provider
 *
 * Generates Organization schema for the site homepage.
 * Separate from OrgProvider (which resolves org.* template variables).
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
 * OrgSchemaProvider — generates standalone Organization JSON-LD schema
 *
 * Single source of the Organization node: WebSiteProvider uses build() for the
 * homepage @graph, and the provider can also be injected standalone on inner
 * pages via SchemaFactory.
 */
final class OrgSchemaProvider implements SchemaProvider
{
    /**
     * Store error message
     *
     * @var string|null
     */
    private ?string $error = null;

    /**
     * Reference to the page's Organization node, or null when none is printed.
     *
     * @return array{'@id': string}|null
     */
    public static function reference(): ?array
    {
        $ref = ['@id' => home_url('/') . '#organization'];

        if (\SEOPulse\Modules\LocalSeo\LocalSeoRenderer::is_output_active()) {
            return $ref;
        }

        $provider = SchemaFactory::get('organization');

        if ($provider instanceof self && $provider->should_inject() && !empty($provider->build())) {
            return $ref;
        }

        return null;
    }

    /**
     * Get the schema type
     *
     * @return string
     */
    public function get_type(): string
    {
        return 'Organization';
    }

    /**
     * Should inject only when WebSiteProvider is NOT active (non-homepage pages).
     * On the homepage, Organization is already included in WebSiteProvider's @graph.
     *
     * @return bool
     */
    public function should_inject(): bool
    {
        // Same admin toggle as the WebSite schema (default: enabled)
        $global = get_option(Options::META_SEO_GLOBAL, []);
        if (is_array($global) && isset($global['schema_website_enabled']) && !$global['schema_website_enabled']) {
            return false;
        }

        // Organization is already embedded in WebSiteProvider on the homepage
        if (is_front_page()) {
            return false;
        }

        // Local SEO already prints the Organization/LocalBusiness node in the head @graph
        if (\SEOPulse\Modules\LocalSeo\LocalSeoRenderer::is_output_active()) {
            return false;
        }

        // Only inject on singular pages and archives (not 404s, search, etc.)
        return is_singular() || is_archive() || is_home();
    }

    /**
     * Build Organization schema from Local SEO settings or site defaults
     *
     * @return array<string, mixed>
     */
    public function build(): array
    {
        $settings = $this->get_org_settings();
        $name     = $this->str($settings['name'] ?? get_bloginfo('name'));

        if ($name === '') {
            return [];
        }

        $site_url = home_url('/');

        $org = [
            '@context' => 'https://schema.org',
            '@type'    => $this->entity_type(),
            '@id'      => $site_url . '#organization',
            'name'     => $name,
            'url'      => $site_url,
        ];

        // Logo (esc_url_raw: esc_url() would turn "&" into "&#038;" inside JSON)
        $logo = $this->str($settings['logo'] ?? $this->get_site_logo());
        if ($logo !== '') {
            $org['logo'] = [
                '@type' => 'ImageObject',
                'url'   => esc_url_raw($logo),
            ];
        }

        // Contact info
        $email = $this->str($settings['email'] ?? '');
        if ($email !== '') {
            $org['email'] = sanitize_email($email);
        }

        $phone = $this->str($settings['telephone'] ?? '');
        if ($phone !== '') {
            $org['telephone'] = $phone;
        }

        // Identity details already sanitized by LocalSeoValidator
        foreach (['description', 'alternateName'] as $key) {
            $value = $this->str($settings[ $key ] ?? '');
            if ($value !== '') {
                $org[ $key ] = $value;
            }
        }

        if (!empty($settings['address']) && is_array($settings['address'])) {
            $org['address'] = $settings['address'];
        }

        if (!empty($settings['sameAs']) && is_array($settings['sameAs'])) {
            $same_as = array_values(array_filter($settings['sameAs'], 'is_string'));
            if (!empty($same_as)) {
                $org['sameAs'] = $same_as;
            }
        }

        return $org;
    }

    /**
     * Validate the schema
     *
     * @return bool
     */
    public function validate(): bool
    {
        if (empty($this->build())) {
            $this->error = 'Organization requires name';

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
     * Schema type of the site owner: Organization (default) or Person, chosen in the setup wizard.
     * The @id stays "#organization" so the other nodes keep pointing at it.
     */
    private function entity_type(): string
    {
        $general = get_option(Options::GENERAL, []);

        return is_array($general) && 'Person' === ($general['entity_type'] ?? '') ? 'Person' : 'Organization';
    }

    /**
     * Get organization settings from Local SEO option
     *
     * @return array<string, mixed>
     */
    private function get_org_settings(): array
    {
        $settings = get_option(Options::LOCAL_SEO, []);

        return is_array($settings) ? $settings : [];
    }

    /**
     * Get site logo URL
     *
     * @return string
     */
    private function get_site_logo(): string
    {
        if (has_custom_logo()) {
            $logo_id  = (int) get_theme_mod('custom_logo');
            $logo_url = wp_get_attachment_image_url($logo_id, 'full');
            if ($logo_url) {
                return $logo_url;
            }
        }

        return '';
    }

    /**
     * Safely cast a value to string (handles arrays from settings).
     *
     * @param mixed $value Value.
     * @return string
     */
    private function str(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }
}
