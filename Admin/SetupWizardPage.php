<?php

/**
 * Admin page for the Setup Wizard
 *
 * Registers a hidden submenu page that renders the React-based wizard.
 *
 * @package SEOPulse\Admin
 * @since 1.0.0
 */

declare(strict_types=1);

namespace SEOPulse\Admin;

if (!defined('ABSPATH')) {
    exit;
}

use SEOPulse\Admin\SetupWizard\WizardMetrics;
use SEOPulse\Admin\SetupWizard\WizardSettings;
use SEOPulse\Admin\SetupWizard\WizardSteps;
use SEOPulse\Admin\SetupWizard\WizardTranslations;
use SEOPulse\Core\AnalyticsSettingsGuard;
use SEOPulse\Core\Constants\Options;
use SEOPulse\Core\Contracts\ExecuteHooksAdmin;
use SEOPulse\Modules\LocalSeo\LocalSeoDefaults;
use SEOPulse\Modules\MetaSeo\MetaSeoDefaults;
use SEOPulse\Modules\Analytics\WpConsentApi;

class SetupWizardPage implements ExecuteHooksAdmin
{
    private string $page_slug = 'seopulse-setup-wizard';

    public function hooks(): void
    {
        add_action('admin_menu', [$this, 'register_page'], 20);
        add_action('admin_enqueue_scripts', [$this, 'enqueue_assets']);
        add_action('admin_init', [$this, 'maybe_redirect_after_activation']);

        // The lazy steps are separate files: bring their translations into the wizard's own.
        (new WizardTranslations())->hooks();

        // Where runs stop, read in Tools > Site Health > Info.
        add_filter('debug_information', [new WizardMetrics(), 'add_debug_section']);
    }

    /**
     * Redirect to the setup wizard on first plugin activation
     */
    public function maybe_redirect_after_activation(): void
    {
        if (!get_transient('seopulse_activation_redirect')) {
            return;
        }

        delete_transient('seopulse_activation_redirect');

        // "Skip for now" is remembered: never send that user back to the wizard.
        if (get_option(Options::WIZARD_DISMISSED, false)) {
            return;
        }

        // Don't redirect during bulk activation or AJAX/CLI requests
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only check for bulk activation flag, no form data processed.
        if (wp_doing_ajax() || wp_doing_cron() || defined('WP_CLI') || isset($_GET['activate-multi'])) {
            return;
        }

        if (!\SEOPulse\Core\Security\Capabilities::can('settings')) {
            return;
        }

        wp_safe_redirect(admin_url('admin.php?page=' . $this->page_slug));
        exit;
    }

    /**
     * Register the wizard as a hidden admin page (no menu entry).
     *
     * Uses null parent to avoid a hookname mismatch caused by remove_submenu_page
     * which strips the entry from $submenu, preventing WordPress from resolving
     * the correct parent during the access check in user_can_access_admin_page().
     */
    public function register_page(): void
    {
        $hook = add_submenu_page(
            '',
            __('Setup Wizard', 'seopulse'),
            __('Setup Wizard', 'seopulse'),
            \SEOPulse\Core\Security\Capabilities::cap('settings'),
            $this->page_slug,
            [$this, 'render_page'],
        );

        // Hidden submenu pages (empty parent) don't populate $title automatically.
        // Set it on the load hook, which fires before admin-header.php.
        if ($hook) {
            add_action("load-{$hook}", function () {
                global $title;
                $title = __('Setup Wizard', 'seopulse');
            });
        }
    }

    /**
     * Enqueue React wizard assets only on the wizard page
     */
    public function enqueue_assets(string $hook): void
    {
        if ($hook !== 'admin_page_' . $this->page_slug) {
            return;
        }

        $script_asset_path = SEOPULSE_PLUGIN_DIR . 'assets/build/setup-wizard.asset.php';

        if (!file_exists($script_asset_path)) {
            return;
        }

        $script_asset = require $script_asset_path;

        wp_enqueue_media();
        wp_enqueue_style('wp-components');

        wp_enqueue_script(
            'seopulse-setup-wizard',
            SEOPULSE_PLUGIN_URL . 'assets/build/setup-wizard.js',
            // `seopulse-admin-global` provides window.SEOPulse.notify (shared snackbar).
            array_values(array_unique(array_merge($script_asset['dependencies'], ['seopulse-admin-global']))),
            $script_asset['version'],
            true,
        );

        wp_set_script_translations('seopulse-setup-wizard', 'seopulse', SEOPULSE_PLUGIN_DIR . 'languages');

        // Page shell shared by every module page (title, step sidebar, content area).
        wp_enqueue_style(
            'seopulse-setup-wizard-shell',
            SEOPULSE_PLUGIN_URL . 'assets/css/seopulse-settings.min.css',
            ['wp-components', 'seopulse-admin-global'],
            $script_asset['version'],
        );

        wp_enqueue_style(
            'seopulse-setup-wizard',
            SEOPULSE_PLUGIN_URL . 'assets/build/setup-wizard.css',
            ['wp-components', 'seopulse-admin-global', 'seopulse-setup-wizard-shell'],
            $script_asset['version'],
        );

        // Provide data for the wizard
        $data = [
            'restUrl'             => rest_url('seopulse/v1/setup-wizard'),
            'toolsRestUrl'        => rest_url('seopulse/v1/tools'),
            'nonce'               => wp_create_nonce('wp_rest'),
            'setupComplete'       => (bool) get_option(Options::SETUP_COMPLETE, false),
            'dismissed'           => (bool) get_option(Options::WIZARD_DISMISSED, false),
            'dashboardUrl'        => admin_url('admin.php?page=seopulse'),
            'editPostUrl'         => admin_url('edit.php'),
            'settingsUrl'         => admin_url('admin.php?page=seopulse-settings'),
            'siteInfo'            => [
                'name'        => get_bloginfo('name'),
                'description' => get_bloginfo('description'),
                'url'         => home_url(),
            ],
            'profile'             => $this->get_profile_with_defaults(),
            'metaSeo'             => (array) get_option(Options::META_SEO_GLOBAL, []),
            'canEditSources'      => AnalyticsSettingsGuard::canEditSources(),
            'consentApi'          => WpConsentApi::status((array) get_option(Options::ANALYTICS, [])),
            'metaSeoTracking'     => array_merge(
                array_intersect_key(
                    (array) get_option(Options::ANALYTICS, []),
                    array_flip(['gtm_enabled', 'gtm_id', 'ga4_enabled', 'ga4_id']),
                ),
                ['consent_manager' => AnalyticsSettingsGuard::consentMode((array) get_option(Options::ANALYTICS, []))],
            ),
            'localSeo'            => (array) get_option(Options::LOCAL_SEO, LocalSeoDefaults::get_default_settings()),
            'separator'           => WizardSettings::separator(),
            'separators'          => WizardSettings::SEPARATORS,
            'templates'           => WizardSettings::global_templates(),
            'engineRestUrl'       => rest_url('seopulse/v1/meta-engine'),
            'indexing'            => WizardSettings::indexing_state(),
            'identity'            => WizardSettings::identity_state(),
            'multilingual'        => WizardSettings::multilingual_state(),
            'metrics'             => WizardMetrics::enabled(),
            'advanced'            => WizardSettings::advanced_state(),
            'recommendationState' => $this->get_recommendation_state(),
            'ogTypes'             => MetaSeoDefaults::get_og_type_options(),
            'twitterCards'        => MetaSeoDefaults::get_twitter_card_options(),
            'geoTypes'            => LocalSeoDefaults::get_allowed_types(),
            'daysOfWeek'          => LocalSeoDefaults::get_days_of_week(),
            'environment'         => $this->get_environment_info(),
            'importLogos'         => $this->get_import_logos(),
            'steps'               => WizardSteps::get(),
        ];

        /**
         * Filters the data the wizard receives as `window.seopulseWizard`.
         *
         * Add keys for your own code; do not remove the ones the wizard reads
         * (`restUrl`, `nonce`, `profile`…). A filter that returns something other than an
         * array is ignored.
         *
         * @since 2.1.0
         *
         * @param array<string, mixed> $data Localized data.
         */
        $filtered = apply_filters('seopulse_wizard_data', $data);

        wp_localize_script(
            'seopulse-setup-wizard',
            'seopulseWizard',
            is_array($filtered) ? $filtered : $data,
        );
    }

    /**
     * Render the wizard page container
     */
    public function render_page(): void
    {
        if (!\SEOPulse\Core\Security\Capabilities::can('settings')) {
            return;
        }
        ?>
<div class="seopulse-setup-wizard-wrap">
    <div id="seopulse-setup-wizard-root"></div>
</div>
        <?php
    }

    /**
     * Logos of the SEO plugins the import step can read from, by plugin slug.
     *
     * @return array<string, string>
     */
    private function get_import_logos(): array
    {
        $files = [
            'yoast'    => 'logo-yoast.png',
            'rankmath' => 'logo-rankmath.png',
            'seopress' => 'logo-seopress.svg',
            'aioseo'   => 'logo-aioseo.png',
        ];

        $logos = [];

        foreach ($files as $slug => $file) {
            $logos[$slug] = SEOPULSE_PLUGIN_URL . 'assets/images/import/' . $file;
        }

        return $logos;
    }

    /**
     * Returns persisted recommendation provenance for wizard-managed fields.
     */
    private function get_recommendation_state(): array
    {
        return [
            'metaSeo'  => (array) get_option(Options::WIZARD_META_SEO_RECOMMENDATIONS, []),
            'localSeo' => (array) get_option(Options::WIZARD_LOCAL_SEO_RECOMMENDATIONS, []),
        ];
    }

    /**
     * Returns the stored site profile merged with defaults.
     */
    private function get_profile_with_defaults(): array
    {
        $profile = (array) get_option(Options::WIZARD_PROFILE, []);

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
     * Detect SEO-related environment info to pass to the wizard frontend.
     */
    private function get_environment_info(): array
    {
        if (!function_exists('is_plugin_active')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }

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

        return [
            'seoPlugins'     => $detected,
            'hasWooCommerce' => class_exists('WooCommerce') || is_plugin_active('woocommerce/woocommerce.php'),
            'phpVersion'     => PHP_VERSION,
            'wpVersion'      => get_bloginfo('version'),
            'isMultisite'    => is_multisite(),
            'postCount'      => (int) wp_count_posts('post')->publish,
            'pageCount'      => (int) wp_count_posts('page')->publish,
        ];
    }
}
