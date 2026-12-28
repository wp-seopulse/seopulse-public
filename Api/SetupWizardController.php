<?php

/**
 * REST API Controller for the Setup Wizard
 *
 * Provides endpoints to read/write MetaSEO settings,
 * collect a site profile, and mark the wizard as completed.
 *
 * @package SEOPulse\Api
 * @since 1.0.0
 */

declare(strict_types=1);

namespace SEOPulse\Api;

if (!defined('ABSPATH')) {
    exit;
}

use SEOPulse\Admin\SetupWizard\FirstAudit;
use SEOPulse\Admin\SetupWizard\HealthCheck;
use SEOPulse\Admin\SetupWizard\ImportBackup;
use SEOPulse\Admin\SetupWizard\ImportPreview;
use SEOPulse\Admin\SetupWizard\SeoPluginDeactivation;
use SEOPulse\Admin\SetupWizard\WizardMetrics;
use SEOPulse\Admin\SetupWizard\WizardSettings;
use SEOPulse\Core\Abstracts\RestController;
use SEOPulse\Core\Constants\Options;
use SEOPulse\Core\AnalyticsSettingsGuard;
use SEOPulse\Core\Settings\ConfigImportSanitizer;
use SEOPulse\Core\Traits\ExportableConfigTrait;
use SEOPulse\Modules\Analytics\ConsentManager;
use SEOPulse\Modules\LocalSeo\LocalSeoDefaults;
use SEOPulse\Modules\LocalSeo\LocalSeoValidator;
use WP_REST_Request;
use WP_REST_Response;

class SetupWizardController extends RestController
{
    use ExportableConfigTrait;

    /**
     * Version of the wizard flow, stored in the profile once it is completed.
     */
    public const WIZARD_VERSION = '2.1.0';

    /**
     * Allowed values for the site profile fields.
     */
    private const SITE_TYPES = [
        'blog',
        'ecommerce',
        'service',
        'portfolio',
        'corporate',
        'media',
        'other',
    ];

    private const ACTIVITY_TYPES = [
        'content_creator',
        'agency',
        'freelancer',
        'brand',
        'nonprofit',
        'other',
    ];

    private const SEO_PRESETS = [
        'default',
        'blog',
        'local_business',
        'ecommerce',
        'portfolio',
    ];

    public function __construct()
    {
        $this->rest_base = 'setup-wizard';
    }

    public function register_routes(): void
    {
        // GET all wizard data (MetaSEO + Local SEO + profile + status)
        register_rest_route(
            $this->namespace,
            '/' . $this->rest_base,
            [
                [
                    'methods'             => 'GET',
                    'callback'            => [$this, 'get_wizard_data'],
                    'permission_callback' => [$this, 'check_admin_permissions'],
                    'args'                => [],
                ],
            ],
        );

        // POST save site profile step
        register_rest_route(
            $this->namespace,
            '/' . $this->rest_base . '/profile',
            [
                [
                    'methods'             => 'POST',
                    'callback'            => [$this, 'save_profile'],
                    'permission_callback' => [$this, 'check_admin_permissions'],
                    'args'                => $this->args_for('profile'),
                ],
            ],
        );

        // POST save MetaSEO step
        register_rest_route(
            $this->namespace,
            '/' . $this->rest_base . '/meta-seo',
            [
                [
                    'methods'             => 'POST',
                    'callback'            => [$this, 'save_meta_seo'],
                    'permission_callback' => [$this, 'check_admin_permissions'],
                    'args'                => $this->args_for('meta-seo'),
                ],
            ],
        );

        // POST save Local SEO step
        register_rest_route(
            $this->namespace,
            '/' . $this->rest_base . '/local-seo',
            [
                [
                    'methods'             => 'POST',
                    'callback'            => [$this, 'save_local_seo'],
                    'permission_callback' => [$this, 'check_admin_permissions'],
                    'args'                => $this->args_for('local-seo'),
                ],
            ],
        );

        // POST remember "Skip for now"
        register_rest_route(
            $this->namespace,
            '/' . $this->rest_base . '/dismiss',
            [
                [
                    'methods'             => 'POST',
                    'callback'            => [$this, 'dismiss_wizard'],
                    'permission_callback' => [$this, 'check_admin_permissions'],
                    'args'                => [],
                ],
            ],
        );

        // POST mark wizard as complete
        register_rest_route(
            $this->namespace,
            '/' . $this->rest_base . '/complete',
            [
                [
                    'methods'             => 'POST',
                    'callback'            => [$this, 'complete_wizard'],
                    'permission_callback' => [$this, 'check_admin_permissions'],
                    'args'                => [],
                ],
            ],
        );

        // GET environment detection (other SEO plugins, WooCommerce, etc.)
        register_rest_route(
            $this->namespace,
            '/' . $this->rest_base . '/environment',
            [
                [
                    'methods'             => 'GET',
                    'callback'            => [$this, 'get_environment'],
                    'permission_callback' => [$this, 'check_admin_permissions'],
                    'args'                => [],
                ],
            ],
        );

        // GET import preview (read-only): what an import would pick up, and what it would meet
        register_rest_route(
            $this->namespace,
            '/' . $this->rest_base . '/import/preview',
            [
                [
                    'methods'             => 'GET',
                    'callback'            => [$this, 'preview_import'],
                    'permission_callback' => [$this, 'check_admin_permissions'],
                    'args'                => array_map(
                        static fn (array $arg): array => $arg + ['required' => true],
                        $this->args_for('import'),
                    ),
                ],
            ],
        );

        // GET: is there a backup taken before the import that can be put back?
        register_rest_route(
            $this->namespace,
            '/' . $this->rest_base . '/import/backup',
            [
                [
                    'methods'             => 'GET',
                    'callback'            => [$this, 'get_import_backup'],
                    'permission_callback' => [$this, 'check_admin_permissions'],
                    'args'                => [],
                ],
            ],
        );

        // POST: put back the settings saved before the import (post meta is not touched)
        register_rest_route(
            $this->namespace,
            '/' . $this->rest_base . '/import/restore',
            [
                [
                    'methods'             => 'POST',
                    'callback'            => [$this, 'restore_import_backup'],
                    'permission_callback' => [$this, 'check_admin_permissions'],
                    'args'                => [],
                ],
            ],
        );

        // POST: deactivate the SEO plugin that was just imported from (nothing is deleted)
        register_rest_route(
            $this->namespace,
            '/' . $this->rest_base . '/import/deactivate',
            [
                [
                    'methods'             => 'POST',
                    'callback'            => [$this, 'deactivate_seo_plugin'],
                    'permission_callback' => [$this, 'check_admin_permissions'],
                    'args'                => array_map(
                        static fn (array $arg): array => $arg + ['required' => true],
                        $this->args_for('import'),
                    ),
                ],
            ],
        );

        // GET site health check (read-only), shown on the last screen
        register_rest_route(
            $this->namespace,
            '/' . $this->rest_base . '/health',
            [
                [
                    'methods'             => 'GET',
                    'callback'            => [$this, 'get_health'],
                    'permission_callback' => [$this, 'check_admin_permissions'],
                    'args'                => [],
                ],
            ],
        );

        // POST first audit: scores the home page and the latest content
        register_rest_route(
            $this->namespace,
            '/' . $this->rest_base . '/audit',
            [
                [
                    'methods'             => 'POST',
                    'callback'            => [$this, 'run_audit'],
                    'permission_callback' => [$this, 'check_admin_permissions'],
                    'args'                => $this->args_for('audit'),
                ],
            ],
        );

        // POST — indexing, identity and advanced options (one route per step)
        foreach (['indexing' => 'save_indexing', 'identity' => 'save_identity', 'advanced' => 'save_advanced'] as $path => $callback) {
            register_rest_route(
                $this->namespace,
                '/' . $this->rest_base . '/' . $path,
                [
                    [
                        'methods'             => 'POST',
                        'callback'            => [$this, $callback],
                        'permission_callback' => [$this, 'check_admin_permissions'],
                        'args'                => $this->args_for($path),
                    ],
                ],
            );
        }

        // POST one anonymous counter of where a wizard run is (see WizardMetrics)
        register_rest_route(
            $this->namespace,
            '/' . $this->rest_base . '/metrics',
            [
                [
                    'methods'             => 'POST',
                    'callback'            => [$this, 'record_metric'],
                    'permission_callback' => [$this, 'check_admin_permissions'],
                    'args'                => $this->args_for('metrics'),
                ],
            ],
        );

        // POST import settings from another SEO plugin
        register_rest_route(
            $this->namespace,
            '/' . $this->rest_base . '/import',
            [
                [
                    'methods'             => 'POST',
                    'callback'            => [$this, 'import_from_plugin'],
                    'permission_callback' => [$this, 'check_admin_permissions'],
                    'args'                => $this->args_for('import'),
                ],
            ],
        );
    }

    /**
     * REST `args` of a route: type, allowed values and shape of what the wizard sends.
     *
     * WordPress validates these before the callback runs, so a wrong type or an unknown
     * value is a 400 `rest_invalid_param`, never a half-saved step. Sanitizing stays with
     * the code that stores the value (WizardSettings, LocalSeoValidator, the sanitize_*
     * methods below), which also protects callers that do not go through REST. Local SEO
     * fields are checked by LocalSeoValidator, so only the provenance metadata is declared here.
     *
     * @return array<string, array<string, mixed>>
     */
    public function args_for(string $route): array
    {
        $text   = static fn (int $max = 500): array => ['type' => 'string', 'maxLength' => $max];
        $flag   = ['type' => 'boolean'];
        $flags  = ['type' => 'object', 'additionalProperties' => ['type' => 'boolean']];
        $recmeta = ['type' => 'object'];

        switch ($route) {
            case 'metrics':
                return [
                    'run'     => ['type' => 'string', 'pattern' => '^[a-z0-9]{8,32}$', 'required' => true],
                    'event'   => ['type' => 'string', 'enum' => WizardMetrics::EVENTS, 'required' => true],
                    'step'    => ['type' => 'string', 'pattern' => '^[a-z0-9-]{1,40}$', 'required' => true],
                    'seconds' => ['type' => 'integer', 'minimum' => 0, 'maximum' => WizardMetrics::MAX_SECONDS],
                ];

            case 'profile':
                return [
                    'site_type'       => ['type' => 'string', 'enum' => self::SITE_TYPES],
                    'activity_type'   => ['type' => 'string', 'enum' => self::ACTIVITY_TYPES],
                    'seo_preset'      => ['type' => 'string', 'enum' => self::SEO_PRESETS],
                    'wants_analytics' => $flag,
                    'wants_local_seo' => $flag,
                ];

            case 'meta-seo':
                $args = [
                    'separator'            => ['type' => 'string', 'enum' => WizardSettings::SEPARATORS],
                    'title_template'       => $text(300),
                    'description_template' => $text(300),
                    'recommendationMeta'   => $recmeta,
                    'gtm_enabled'          => $flag,
                    'ga4_enabled'          => $flag,
                    'consent_manager'      => ['type' => 'string', 'enum' => array_merge([''], AnalyticsSettingsGuard::MODES)],
                    'remove_generator'     => $flag,
                ];
                foreach (['title', 'author', 'robots', 'theme_color', 'geo_region', 'geo_placename', 'geo_position', 'og_title', 'og_type', 'og_site_name', 'twitter_card', 'twitter_title', 'twitter_site', 'twitter_creator', 'gtm_id', 'ga4_id'] as $field) {
                    $args[ $field ] = $text();
                }
                foreach (['description', 'og_description', 'twitter_description'] as $field) {
                    $args[ $field ] = $text(1000);
                }
                foreach (['canonical', 'og_url', 'og_image', 'twitter_image'] as $field) {
                    $args[ $field ] = $text(2000);
                }

                return $args;

            case 'local-seo':
                return ['recommendationMeta' => $recmeta];

            case 'indexing':
                return [
                    'postTypes'  => $flags,
                    'taxonomies' => $flags,
                    'archives'   => $flags,
                    'verification' => [
                        'type'                 => 'object',
                        'properties'           => ['google' => $text(500), 'bing' => $text(500)],
                        'additionalProperties' => false,
                    ],
                ];

            case 'identity':
                return [
                    'entityType' => ['type' => 'string', 'enum' => ['Organization', 'Person']],
                    'name'       => $text(200),
                    'logo'       => $text(2000),
                    'twitter'    => $text(100),
                    'defaultImage' => $text(2000),
                    'social'     => ['type' => 'object', 'additionalProperties' => $text(2000)],
                    'extraUrls'  => ['type' => 'array', 'maxItems' => 50, 'items' => $text(2000)],
                ];

            case 'advanced':
                return [
                    'redirectAttachments' => $flag,
                    'autoAlt'             => $flag,
                    'stripCategoryBase'   => $flag,
                    'stripProductBase'    => $flag,
                ];

            case 'audit':
                return [
                    'refresh' => $flag,
                ];

            case 'import':
                return [
                    'plugin' => ['type' => 'string', 'enum' => ['yoast', 'rankmath', 'seopress', 'aioseo']],
                ];
        }

        return [];
    }

    /**
     * GET — Returns all wizard data (profile + modules + wizard status)
     */
    public function get_wizard_data(WP_REST_Request $request): WP_REST_Response
    {
        $meta_seo       = (array) get_option(Options::META_SEO_GLOBAL, []);
        $local_seo      = (array) get_option(Options::LOCAL_SEO, LocalSeoDefaults::get_default_settings());
        $analytics      = (array) get_option(Options::ANALYTICS, []);
        $profile        = (array) get_option(Options::WIZARD_PROFILE, []);
        $setup_complete = (bool) get_option(Options::SETUP_COMPLETE, false);

        // Merge tracking data from analytics settings into metaSeo for the wizard
        $tracking = [
            'gtm_enabled' => !empty($analytics['gtm_enabled']),
            'gtm_id'      => $analytics['gtm_id'] ?? '',
            'ga4_enabled' => !empty($analytics['ga4_enabled']),
            'ga4_id'      => $analytics['ga4_id'] ?? '',
            'consent_manager' => AnalyticsSettingsGuard::consentMode($analytics),
        ];

        return $this->success(
            [
                'profile'             => $this->get_profile_with_defaults($profile),
                'metaSeo'             => array_merge($meta_seo, $tracking),
                'localSeo'            => $local_seo,
                'separator'           => WizardSettings::separator(),
                'templates'           => WizardSettings::global_templates(),
                'indexing'            => WizardSettings::indexing_state(),
                'identity'            => WizardSettings::identity_state(),
            'multilingual'        => WizardSettings::multilingual_state(),
                'advanced'            => WizardSettings::advanced_state(),
                'recommendationState' => [
                    'metaSeo'  => (array) get_option(Options::WIZARD_META_SEO_RECOMMENDATIONS, []),
                    'localSeo' => (array) get_option(Options::WIZARD_LOCAL_SEO_RECOMMENDATIONS, []),
                ],
                'setupComplete'       => $setup_complete,
                'dismissed'           => (bool) get_option(Options::WIZARD_DISMISSED, false),
                'siteInfo'            => [
                    'name'        => get_bloginfo('name'),
                    'description' => get_bloginfo('description'),
                    'url'         => home_url(),
                ],
            ],
        );
    }

    /**
     * POST — Save site profile step
     */
    public function save_profile(WP_REST_Request $request): WP_REST_Response
    {
        // Only the declared fields, as validated by the route's args.
        $data = array_intersect_key((array) $request->get_json_params(), $this->args_for('profile'));

        if (empty($data) || !is_array($data)) {
            return new WP_REST_Response($this->error_response('Invalid data.'), 400);
        }

        $sanitized = $this->sanitize_profile($data);

        // Merge with existing profile to keep any previously saved fields
        $existing = (array) get_option(Options::WIZARD_PROFILE, []);
        $merged   = array_merge($existing, $sanitized);
        update_option(Options::WIZARD_PROFILE, $merged);

        return $this->success(
            [
                'message' => __('Site profile saved successfully.', 'seopulse'),
                'data'    => $merged,
            ],
        );
    }

    /**
     * POST — Save MetaSEO settings
     */
    public function save_meta_seo(WP_REST_Request $request): WP_REST_Response
    {
        $data = $request->get_json_params();

        if (empty($data) || !is_array($data)) {
            return new WP_REST_Response($this->error_response('Invalid data.'), 400);
        }

        // Checked first: nothing of the step is saved with an unusable identifier.
        $errors = (new ConsentManager())->trackerIdErrors($data);
        if ($errors !== []) {
            return new WP_REST_Response($this->error_response(implode(' ', $errors)), 400);
        }

        $recommendation_meta = $this->sanitize_recommendation_meta(
            is_array($data['recommendationMeta'] ?? null) ? $data['recommendationMeta'] : [],
        );
        unset($data['recommendationMeta']);

        // The title separator lives in the global template (what %%sep%% reads), not in the meta option.
        $separator = null;
        if (array_key_exists('separator', $data)) {
            $separator = WizardSettings::save_separator((string) $data['separator']);
            unset($data['separator']);
        }

        // Global title / description templates: same store as the separator.
        $templates = [];
        foreach (['title_template' => 'title', 'description_template' => 'description'] as $key => $field) {
            if (array_key_exists($key, $data)) {
                $templates[ $field ] = (string) $data[ $key ];
                unset($data[ $key ]);
            }
        }
        if (!empty($templates)) {
            WizardSettings::save_global_templates($templates);
        }

        $sanitized = $this->sanitize_meta_seo($data);

        // Separate tracking fields → save to analytics settings
        $tracking_fields = ['gtm_enabled', 'gtm_id', 'ga4_enabled', 'ga4_id', 'consent_manager'];
        $tracking        = [];
        foreach ($tracking_fields as $field) {
            if (isset($sanitized[ $field ])) {
                $tracking[ $field ] = $sanitized[ $field ];
                unset($sanitized[ $field ]);
            }
        }

        // Merge: other screens store keys the wizard does not send; replacing would erase them.
        $sanitized = array_merge((array) get_option(Options::META_SEO_GLOBAL, []), $sanitized);
        update_option(Options::META_SEO_GLOBAL, $sanitized);
        if (!empty($tracking)) {
            // Merge tracking into existing analytics settings
            $analytics = (array) get_option(Options::ANALYTICS, []);
            $analytics = array_merge($analytics, $tracking);
            update_option(Options::ANALYTICS, $analytics);
        }
        update_option(Options::WIZARD_META_SEO_RECOMMENDATIONS, $recommendation_meta);

        return $this->success(
            [
                'message'            => __('MetaSEO settings saved successfully.', 'seopulse'),
                'data'               => $sanitized,
                'separator'          => $separator ?? WizardSettings::separator(),
                'recommendationMeta' => $recommendation_meta,
            ],
        );
    }

    /**
     * POST — Save the indexing choices (post types, taxonomies, archives)
     */
    public function save_indexing(WP_REST_Request $request): WP_REST_Response
    {
        $data = $request->get_json_params();

        if (empty($data) || !is_array($data)) {
            return new WP_REST_Response($this->error_response('Invalid data.'), 400);
        }

        return $this->success(
            [
                'message' => __('Indexing settings saved successfully.', 'seopulse'),
                'data'    => WizardSettings::save_indexing($data),
            ],
        );
    }

    /**
     * POST — Save the site identity (entity, name, logo, social accounts)
     */
    public function save_identity(WP_REST_Request $request): WP_REST_Response
    {
        $data = $request->get_json_params();

        if (empty($data) || !is_array($data)) {
            return new WP_REST_Response($this->error_response('Invalid data.'), 400);
        }

        $result = WizardSettings::save_identity($data);

        if (!empty($result['errors'])) {
            return new WP_REST_Response(
                array_merge(
                    $this->error_response(__('Some addresses are not valid. Nothing was saved.', 'seopulse')),
                    ['errors' => $result['errors']],
                ),
                400,
            );
        }

        return $this->success(
            [
                'message' => __('Identity saved successfully.', 'seopulse'),
                'data'    => $result['state'],
            ],
        );
    }

    /**
     * POST — Save the advanced options (attachments, image alt, category base)
     */
    public function save_advanced(WP_REST_Request $request): WP_REST_Response
    {
        $data = $request->get_json_params();

        if (empty($data) || !is_array($data)) {
            return new WP_REST_Response($this->error_response('Invalid data.'), 400);
        }

        return $this->success(
            [
                'message' => __('Advanced options saved successfully.', 'seopulse'),
                'data'    => WizardSettings::save_advanced($data),
            ],
        );
    }

    /**
     * POST — Save Local SEO settings
     */
    public function save_local_seo(WP_REST_Request $request): WP_REST_Response
    {
        $data = $request->get_json_params();

        if (empty($data) || !is_array($data)) {
            return new WP_REST_Response($this->error_response('Invalid data.'), 400);
        }

        $recommendation_meta = $this->sanitize_recommendation_meta(
            is_array($data['recommendationMeta'] ?? null) ? $data['recommendationMeta'] : [],
        );
        unset($data['recommendationMeta']);

        // Merge with the stored settings: the wizard only sends a subset of the fields,
        // and replacing the option would erase hours, social profiles, ratings, etc.
        $existing  = (array) get_option(Options::LOCAL_SEO, []);
        $sanitized = LocalSeoValidator::sanitize_settings(array_merge($existing, $data));

        update_option(Options::LOCAL_SEO, $sanitized);
        update_option(Options::WIZARD_LOCAL_SEO_RECOMMENDATIONS, $recommendation_meta);

        return $this->success(
            [
                'message'            => __('Local SEO settings saved successfully.', 'seopulse'),
                'data'               => $sanitized,
                'recommendationMeta' => $recommendation_meta,
            ],
        );
    }

    /**
     * POST — Remember that the user skipped the wizard ("Skip for now").
     *
     * Stops the activation redirect and the "complete the setup" notification. It does
     * not mark the setup as complete: the dashboard keeps offering the wizard.
     */
    public function dismiss_wizard(WP_REST_Request $request): WP_REST_Response
    {
        update_option(Options::WIZARD_DISMISSED, true);

        return $this->success(
            [
                'message' => __('Setup wizard skipped. You can start it again from the dashboard.', 'seopulse'),
            ],
        );
    }

    /**
     * POST — Counts one wizard event on this site (never sent anywhere).
     */
    public function record_metric(WP_REST_Request $request): WP_REST_Response
    {
        if (!WizardMetrics::enabled()) {
            return $this->success(['recorded' => false]);
        }

        $stored = get_option(Options::WIZARD_METRICS, []);
        $before = is_array($stored) ? $stored : [];
        $after  = WizardMetrics::record(
            $before,
            (string) $request->get_param('run'),
            (string) $request->get_param('event'),
            (string) $request->get_param('step'),
            (int) $request->get_param('seconds'),
            WizardMetrics::step_ids(),
            time(),
        );

        if ($after !== $before) {
            update_option(Options::WIZARD_METRICS, $after, false);
        }

        return $this->success(['recorded' => $after !== $before]);
    }

    /**
     * POST — Mark wizard as complete and store completion metadata.
     */
    public function complete_wizard(WP_REST_Request $request): WP_REST_Response
    {
        $first_completion = !get_option(Options::SETUP_COMPLETE, false);

        update_option(Options::SETUP_COMPLETE, true);
        delete_option(Options::WIZARD_DISMISSED);

        // Persist completion metadata in the profile
        $profile                   = (array) get_option(Options::WIZARD_PROFILE, []);
        $profile['completed_at']   = current_time('mysql');
        $profile['wizard_version'] = self::WIZARD_VERSION;
        update_option(Options::WIZARD_PROFILE, $profile);

        // An import or a settings change made during the wizard can alter what the
        // sitemap, redirections or archives register. Refresh the rewrite rules once,
        // the first time the wizard is completed (soft flush: the .htaccess is untouched).
        if ($first_completion) {
            flush_rewrite_rules(false);
        }

        return $this->success(
            [
                'message' => __('Setup wizard completed successfully!', 'seopulse'),
            ],
        );
    }

    /**
     * GET — Detect the WordPress environment: other SEO plugins, WooCommerce, etc.
     */
    public function get_environment(WP_REST_Request $request): WP_REST_Response
    {
        $seo_plugins     = $this->detect_seo_plugins();
        $has_woocommerce = class_exists('WooCommerce') || is_plugin_active('woocommerce/woocommerce.php');

        return $this->success(
            [
                'seoPlugins'     => $seo_plugins,
                'hasWooCommerce' => $has_woocommerce,
                'phpVersion'     => PHP_VERSION,
                'wpVersion'      => get_bloginfo('version'),
                'isMultisite'    => is_multisite(),
                'postCount'      => (int) wp_count_posts('post')->publish,
                'pageCount'      => (int) wp_count_posts('page')->publish,
            ],
        );
    }

    /**
     * GET — Preview of an import: what it would pick up and what it would meet. Writes nothing.
     */
    public function preview_import(WP_REST_Request $request): WP_REST_Response
    {
        $plugin = sanitize_key((string) $request->get_param('plugin'));

        try {
            $preview = ImportPreview::run($plugin);
        } catch (\Throwable $e) {
            return new WP_REST_Response($this->error_response(__('The preview could not be built.', 'seopulse')), 500);
        }

        if ($preview === null) {
            return new WP_REST_Response($this->error_response(__('No data found to import.', 'seopulse')), 404);
        }

        return $this->success($preview);
    }

    /**
     * GET — The backup taken before an import, if the wizard can put it back.
     */
    public function get_import_backup(WP_REST_Request $request): WP_REST_Response
    {
        $info = ImportBackup::describe(get_option(Options::CONFIG_BACKUP, []));

        return $this->success($info === null ? ['available' => false] : ['available' => true] + $info);
    }

    /**
     * POST — Puts back the options saved before the import.
     *
     * Each module goes through the same cleaning as a configuration file. The current settings
     * are saved first (reason `pre_restore`), which also stops the wizard from offering the same
     * restore twice. Post meta imported on posts is not undone.
     */
    public function restore_import_backup(WP_REST_Request $request): WP_REST_Response
    {
        $plan = ImportBackup::plan(get_option(Options::CONFIG_BACKUP, []), self::getExportableOptions());

        if ($plan === []) {
            return new WP_REST_Response($this->error_response(__('There is no backup to restore.', 'seopulse')), 404);
        }

        $this->createConfigBackup('pre_restore');

        $restored = [];
        $ignored  = [];
        $failed   = [];
        $options  = self::getExportableOptions();

        foreach ($plan as $key => $values) {
            $clean   = ConfigImportSanitizer::sanitize($key, $values);
            $ignored = array_merge($ignored, $clean['ignored']);

            if (Options::ANALYTICS === $options[ $key ]) {
                $clean['data'] = AnalyticsSettingsGuard::filter($clean['data'], get_option($options[ $key ], []));
            }

            // update_option() is false when nothing changes: that is not a failure.
            if (update_option($options[ $key ], $clean['data']) || get_option($options[ $key ], []) === $clean['data']) {
                $restored[] = $key;
            } else {
                $failed[] = $key;
            }
        }

        if ($failed !== []) {
            return new WP_REST_Response(
                $this->error_response(
                    sprintf(
                        /* translators: %s: comma-separated list of module keys */
                        __('Failed to restore the following modules: %s', 'seopulse'),
                        implode(', ', $failed),
                    ),
                ),
                500,
            );
        }

        return $this->success(
            [
                'message'  => __('Settings restored.', 'seopulse'),
                'restored' => $restored,
                'ignored'  => $ignored,
            ],
        );
    }

    /**
     * POST — Deactivates the SEO plugin the settings were imported from.
     *
     * Only the four importable plugins, only their own files, and only what the current user may
     * deactivate. Nothing is deleted. A network-activated plugin is left alone and reported.
     */
    public function deactivate_seo_plugin(WP_REST_Request $request): WP_REST_Response
    {
        $class = ImportPreview::MIGRATORS[ sanitize_key((string) $request->get_param('plugin')) ] ?? null;

        if ($class === null || !class_exists($class)) {
            return new WP_REST_Response($this->error_response(__('Unsupported plugin.', 'seopulse')), 400);
        }

        if (!function_exists('deactivate_plugins')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }

        $migrator = new $class();
        $active   = $migrator->activePluginFiles();
        $split    = SeoPluginDeactivation::split($active, array_values(array_filter($active, 'is_plugin_active_for_network')));
        $allowed  = array_values(array_filter(
            $split['deactivate'],
            static fn (string $file): bool => current_user_can('deactivate_plugin', $file),
        ));

        if ($split['deactivate'] !== [] && $allowed === []) {
            return new WP_REST_Response(
                $this->error_response(__('You are not allowed to deactivate this plugin.', 'seopulse')),
                403,
            );
        }

        if ($allowed !== []) {
            deactivate_plugins($allowed, false, false);
        }

        return $this->success(
            [
                'deactivated' => $allowed,
                // True when a copy is still running (network-activated): the wizard says so.
                'stillActive' => $migrator->activePluginFiles() !== [],
                'network'     => $split['network'],
            ],
        );
    }

    /**
     * GET — Site health check: settings that keep a site out of search results.
     */
    public function get_health(WP_REST_Request $request): WP_REST_Response
    {
        return $this->success(HealthCheck::run());
    }

    /**
     * POST — First audit: average score of the home page and the latest content, and the fixes
     * that would help the most pages. Changes no setting; analyses go to the cache only.
     */
    public function run_audit(WP_REST_Request $request): WP_REST_Response
    {
        $params = (array) $request->get_json_params();

        return $this->success(FirstAudit::run(!empty($params['refresh'])));
    }

    /**
     * POST — Import settings from another SEO plugin.
     *
     * @deprecated 2.1.0 Runs the whole import in a single request, which can hit the PHP
     *             time limit on large sites. The wizard now calls the resumable
     *             `tools/{plugin}/import-batch` route (see MigrationController). Kept so
     *             that third-party callers of this route keep working.
     */
    public function import_from_plugin(WP_REST_Request $request): WP_REST_Response
    {
        $data   = $request->get_json_params();
        $plugin = sanitize_text_field($data['plugin'] ?? '');

        $migrator_map = [
            'yoast'    => \SEOPulse\Services\Migration\YoastMigrator::class,
            'rankmath' => \SEOPulse\Services\Migration\RankMathMigrator::class,
            'seopress' => \SEOPulse\Services\Migration\SeoPressMigrator::class,
            'aioseo'   => \SEOPulse\Services\Migration\AIOSeoMigrator::class,
        ];

        if (!isset($migrator_map[ $plugin ])) {
            return new WP_REST_Response($this->error_response(__('Unsupported plugin.', 'seopulse')), 400);
        }

        $migrator_class = $migrator_map[ $plugin ];

        if (!class_exists($migrator_class)) {
            return new WP_REST_Response($this->error_response(__('Migrator not available.', 'seopulse')), 500);
        }

        $migrator = new $migrator_class();
        $result   = $migrator->import();

        $totalImported = count($result['options_imported'] ?? []) + ($result['post_meta_imported'] ?? 0);

        return $this->success(
            [
                'message' => sprintf(
                    /* translators: %d: number of migrated items */
                    __('Import complete. %d items migrated.', 'seopulse'),
                    $totalImported,
                ),
                'details' => $result,
                'count'   => $totalImported,
            ],
        );
    }

    /**
     * Detect installed SEO plugins that can be imported from.
     *
     * @return array<array{slug: string, name: string, active: bool, canImport: bool}>
     */
    private function detect_seo_plugins(): array
    {
        // Delegates to the real Migrator::detect() implementations instead of
        // re-checking plugin files/option keys by hand here, so this list can
        // never drift out of sync with what MigrationController actually supports.
        $migrators = [
            'yoast'    => ['name' => 'Yoast SEO', 'class' => \SEOPulse\Services\Migration\YoastMigrator::class],
            'rankmath' => ['name' => 'Rank Math', 'class' => \SEOPulse\Services\Migration\RankMathMigrator::class],
            'seopress' => ['name' => 'SEOPress', 'class' => \SEOPulse\Services\Migration\SeoPressMigrator::class],
            'aioseo'   => ['name' => 'All in One SEO', 'class' => \SEOPulse\Services\Migration\AIOSeoMigrator::class],
        ];

        $detected = [];

        foreach ($migrators as $slug => $plugin) {
            $migrator  = new $plugin['class']();
            $detection = $migrator->detect();

            if ($detection['active'] || $detection['has_data']) {
                $detected[] = [
                    'slug'      => $slug,
                    'name'      => $plugin['name'],
                    'active'    => $detection['active'],
                    'canImport' => $detection['has_data'],
                ];
            }
        }

        return $detected;
    }

    /**
     * Sanitize site profile data.
     *
     * @param array $input Raw input data
     * @return array Sanitized profile
     */
    private function sanitize_profile(array $input): array
    {
        $sanitized = [];

        // Allowlisted enums
        $site_type              = sanitize_text_field($input['site_type'] ?? '');
        $sanitized['site_type'] = in_array($site_type, self::SITE_TYPES, true) ? $site_type : 'other';

        $activity_type              = sanitize_text_field($input['activity_type'] ?? '');
        $sanitized['activity_type'] = in_array($activity_type, self::ACTIVITY_TYPES, true) ? $activity_type : 'other';

        $seo_preset              = sanitize_text_field($input['seo_preset'] ?? '');
        $sanitized['seo_preset'] = in_array($seo_preset, self::SEO_PRESETS, true) ? $seo_preset : 'default';

        // Optional connections / features
        $sanitized['wants_analytics'] = !empty($input['wants_analytics']);
        $sanitized['wants_local_seo'] = !empty($input['wants_local_seo']);

        return $sanitized;
    }

    /**
     * Sanitize MetaSEO settings (reuses same logic as MetaSeoSettings)
     */
    private function sanitize_meta_seo(array $input): array
    {
        $sanitized = [];

        $text_fields = [
            'title',
            'author',
            'robots',
            'theme_color',
            'geo_region',
            'geo_placename',
            'geo_position',
            'og_title',
            'og_type',
            'og_site_name',
            'twitter_card',
            'twitter_title',
            'twitter_site',
            'twitter_creator',
            'gtm_id',
            'ga4_id',
        ];

        foreach ($text_fields as $field) {
            if (isset($input[ $field ])) {
                $sanitized[ $field ] = sanitize_text_field($input[ $field ]);
            }
        }

        $textarea_fields = ['description', 'og_description', 'twitter_description'];
        foreach ($textarea_fields as $field) {
            if (isset($input[ $field ])) {
                $sanitized[ $field ] = sanitize_textarea_field($input[ $field ]);
            }
        }

        $url_fields = ['canonical', 'og_url', 'og_image', 'twitter_image'];
        foreach ($url_fields as $field) {
            if (isset($input[ $field ])) {
                $sanitized[ $field ] = esc_url_raw($input[ $field ]);
            }
        }

        $sanitized['gtm_enabled']      = !empty($input['gtm_enabled']);
        $sanitized['ga4_enabled']      = !empty($input['ga4_enabled']);
        $sanitized['remove_generator'] = !empty($input['remove_generator']);

        if (in_array($input['consent_manager'] ?? '', AnalyticsSettingsGuard::MODES, true)) {
            $sanitized['consent_manager'] = $input['consent_manager'];
        }

        return $sanitized;
    }

    /**
     * Sanitize recommendation provenance metadata sent by the wizard.
     */
    private function sanitize_recommendation_meta(array $input): array
    {
        $sanitized = [];

        foreach ($input as $field => $meta) {
            if (!is_array($meta)) {
                continue;
            }

            $source = sanitize_text_field((string) ($meta['source'] ?? 'profile'));
            if ($source !== 'profile') {
                continue;
            }

            $origin = sanitize_text_field((string) ($meta['origin'] ?? 'manual'));
            if (!in_array($origin, ['recommended', 'manual'], true)) {
                $origin = 'manual';
            }

            $clean_field = preg_replace('/[^a-zA-Z0-9_.-]/', '', (string) $field);
            if ($clean_field === null || $clean_field === '') {
                continue;
            }

            $entry = [
                'source' => 'profile',
                'origin' => $origin,
            ];

            if (array_key_exists('recommendedValue', $meta)) {
                $entry['recommendedValue'] = $this->sanitize_recommendation_value($meta['recommendedValue']);
            }

            $sanitized[ $clean_field ] = $entry;
        }

        return $sanitized;
    }

    /**
     * Sanitize scalar recommendation values.
     *
     * @param mixed $value Raw recommended value
     * @return string|bool|null
     */
    private function sanitize_recommendation_value($value)
    {
        if (is_bool($value) || $value === null) {
            return $value;
        }

        return sanitize_text_field((string) $value);
    }

    /**
     * Returns profile data with sane defaults for missing fields.
     *
     * Ensures backward compatibility: existing installations that never
     * went through the profile step still get a fully-formed object.
     *
     * @param array $profile Stored profile data
     * @return array Profile with defaults
     */
    private function get_profile_with_defaults(array $profile): array
    {
        return array_merge(
            [
                'site_type'       => 'other',
                'activity_type'   => 'other',
                'seo_preset'      => 'default',
                'wants_analytics' => false,
                'wants_local_seo' => false,
                'completed_at'    => null,
                'wizard_version'  => null,
            ],
            $profile,
        );
    }

    /**
     * Build error response array
     */
    private function error_response(string $message): array
    {
        return [
            'success' => false,
            'message' => $message,
        ];
    }
}
