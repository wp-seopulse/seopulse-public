<?php

/**
 * Local SEO module for SEOPulse
 *
 * @package SEOPulse\Modules\LocalSeo
 * @since 1.0.0
 */

declare(strict_types=1);

namespace SEOPulse\Modules\LocalSeo;

if (!defined('ABSPATH')) {
    exit();
}

use SEOPulse\Core\Abstracts\Module;
use SEOPulse\Core\Attributes\AsModule;
use SEOPulse\Core\Constants\Options;
use SEOPulse\Core\Contracts\ModuleInterface;
use SEOPulse\Modules\MetaSeo\Engine\Providers\SchemaInjector;
use WP_Post;

/**
 * LocalSeoModule class
 *
 * Manages geographic tags and JSON-LD Schema.org
 * for local SEO
 */
#[
    AsModule(
        key: 'local_seo',
        label: 'Local SEO',
        description: 'Geographic meta tags and JSON-LD Schema.org for local search.',
        icon: 'dashicons-location-alt',
        pro: false,
        namespace: 'SEOPulse\\Modules\\LocalSeo\\',
    ),
]
class LocalSeoModule extends Module implements ModuleInterface
{
    /**
     * Constructor
     */
    public function __construct()
    {
        $this->name = 'local-seo';
        $this->weight = 0.15; // 15% of total score

        // Load dependencies
        require_once __DIR__ . '/LocalSeoRenderer.php';
        require_once __DIR__ . '/LocalSeoDefaults.php';
        require_once __DIR__ . '/LocalSeoValidator.php';
    }

    /**
     * Registers the module's WordPress hooks
     *
     * The node joins the single @graph printed in wp_head (skipped when another SEO
     * plugin prints schema: SchemaInjector::register_head_graph() handles that).
     *
     * @return void
     */
    public function hooks(): void
    {
        SchemaInjector::register_head_graph();

        // Priority 5: on a duplicated @id, the Local SEO node is the one that is kept.
        add_filter('seopulse_schema_head_nodes', [$this, 'add_head_node'], 5);
    }

    /**
     * Adds the Local SEO node to the head @graph.
     *
     * @param array<int, array<string, mixed>> $nodes Nodes collected so far.
     * @return array<int, array<string, mixed>>
     */
    public function add_head_node(array $nodes): array
    {
        $node = LocalSeoRenderer::get_node();

        if ($node !== null) {
            $nodes[] = $node;
        }

        return $nodes;
    }

    /**
     * Analyzes a post (required by Module interface)
     *
     * The Local SEO configuration is site-wide: the result does not depend on the post.
     *
     * @param WP_Post $post Post to analyze
     * @return array Analysis result
     */
    public function analyze(WP_Post $post): array
    {
        $settings = get_option(Options::LOCAL_SEO, []);
        $settings = is_array($settings) ? $settings : [];

        $score = 0;
        $issues = [];
        $recommendations = [];

        if (empty($settings['name'])) {
            $issues[] = [
                'type' => 'local_seo_missing',
                'severity' => 'medium',
                'message' => __('No geographic metadata configured.', 'seopulse'),
            ];
            $recommendations[] = [
                'type' => 'local_seo_setup',
                'priority' => 'medium',
                'message' => __('Configure your business location and details.', 'seopulse'),
                'action' => __('Go to SEOPulse > Local SEO to set up local business information.', 'seopulse'),
            ];
        } else {
            // Business name: 40 points, then 30 for the address and 10 each for phone, GPS and hours.
            $score = 40;
            $types = (array) ($settings['@type'] ?? []);
            $is_business = !empty(array_intersect($types, LocalSeoValidator::local_business_types()));

            if (!empty($settings['address'])) {
                $score += 30;
            } elseif ($is_business) {
                $issues[] = [
                    'type' => 'local_seo_address_missing',
                    'severity' => 'high',
                    'message' => __(
                        'Local businesses need an address: the Local SEO JSON-LD is not printed without it.',
                        'seopulse',
                    ),
                ];
            }

            $optional = [
                'telephone' => 10,
                'geo' => 10,
                'openingHoursSpecification' => 10,
            ];

            $missing_optional = 0;
            foreach ($optional as $field => $points) {
                if (!empty($settings[$field])) {
                    $score += $points;
                } else {
                    ++$missing_optional;
                }
            }

            if ($missing_optional > 0 || ($is_business && empty($settings['address']))) {
                $recommendations[] = [
                    'type' => 'local_seo_enhance',
                    'priority' => 'low',
                    'message' => __('Add more details to your local business schema.', 'seopulse'),
                    'action' => __('Include address, phone, GPS coordinates and opening hours.', 'seopulse'),
                ];
            }

            if (!LocalSeoRenderer::is_output_active() && SchemaInjector::has_existing_schema()) {
                $issues[] = [
                    'type' => 'local_seo_output_blocked',
                    'severity' => 'low',
                    'message' => __(
                        'Another SEO plugin prints schema: the SEOPulse Local SEO JSON-LD is not output.',
                        'seopulse',
                    ),
                ];
            }
        }

        return [
            'score' => $score,
            'issues' => $issues,
            'recommendations' => $recommendations,
            'data' => [
                'settings_configured' => !empty($settings['name']),
                'jsonld_valid' => LocalSeoRenderer::is_output_active(),
                'business_type' => $settings['@type'] ?? null,
            ],
        ];
    }

    /**
     * {@inheritDoc}
     */
    public function getKey(): string
    {
        return 'local_seo';
    }

    /**
     * {@inheritDoc}
     */
    public function onActivate(): void
    {
        // No initial setup needed
    }

    /**
     * {@inheritDoc}
     */
    public function onDeactivate(): void
    {
        // No cleanup needed
    }
}
