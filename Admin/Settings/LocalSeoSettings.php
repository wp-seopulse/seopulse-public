<?php

/**
 * Local SEO configuration page
 *
 * @package SEOPulse\Admin
 * @since 1.0.0
 */

declare(strict_types=1);

namespace SEOPulse\Admin\Settings;

if (!defined('ABSPATH')) {
    exit;
}

use SEOPulse\Admin\AdminPageContent;
use SEOPulse\Core\Constants\Options;
use SEOPulse\Core\Contracts\ExecuteHooksAdmin;
use SEOPulse\Core\Module\ModuleManager;
use SEOPulse\Modules\LocalSeo\LocalSeoDefaults;
use SEOPulse\Modules\LocalSeo\LocalSeoValidator;

/**
 * LocalSeoSettings class
 */
class LocalSeoSettings implements ExecuteHooksAdmin
{
    /**
     * Page slug
     *
     * @var string
     */
    private string $page_slug = 'seopulse-local-seo';

    /**
     * Page hook suffix returned by add_submenu_page() (depends on the translated parent menu title,
     * so it must not be hard-coded).
     *
     * @var string
     */
    private string $hook_suffix = '';

    /**
     * Registers admin hooks
     *
     * @return void
     */
    public function hooks(): void
    {
        add_action('admin_menu', [$this, 'register_settings_page'], 13);
        add_action('admin_init', [$this, 'register_settings']);
        add_action('admin_enqueue_scripts', [$this, 'enqueue_scripts']);
    }

    /**
     * Registers the settings page
     *
     * @return void
     */
    public function register_settings_page(): void
    {
        $suffix = add_submenu_page(
            'seopulse',
            __('Local SEO Settings', 'seopulse'),
            AdminPageContent::menuLabel('local_seo', __('Local SEO', 'seopulse')),
            \SEOPulse\Core\Security\Capabilities::cap('metaseo'),
            $this->page_slug,
            [$this, 'render_settings_page'],
        );

        $this->hook_suffix = is_string($suffix) ? $suffix : '';
    }

    /**
     * Enqueues scripts and styles
     *
     * @param string $hook Current admin page hook suffix.
     * @return void
     */
    public function enqueue_scripts(string $hook): void
    {
        if ($this->hook_suffix === '' || $hook !== $this->hook_suffix) {
            return;
        }

        // When the module is disabled, skip JS/CSS.
        if (!ModuleManager::instance()->isModuleEnabled('local_seo')) {
            return;
        }

        // Allow Pro plugin to enqueue Leaflet map assets.
        do_action('seopulse_local_seo_enqueue_map_assets', $hook);

        $asset_file = SEOPULSE_PLUGIN_DIR . 'assets/build/local-seo-settings.asset.php';
        $asset      = file_exists($asset_file) ? require $asset_file : ['dependencies' => [], 'version' => SEOPULSE_VERSION];

        // Add leaflet dependency when available (Pro).
        $deps = $asset['dependencies'];
        if (wp_script_is('leaflet', 'registered') || wp_script_is('leaflet', 'enqueued')) {
            $deps[] = 'leaflet';
        }

        wp_enqueue_style(
            'seopulse-local-seo-settings',
            SEOPULSE_PLUGIN_URL . 'assets/css/seopulse-settings.min.css',
            ['wp-components'],
            $asset['version'],
        );

        wp_enqueue_style(
            'seopulse-local-seo-css',
            SEOPULSE_ASSETS_URL . 'build/local-seo-settings.css',
            ['seopulse-local-seo-settings'],
            $asset['version'],
        );

        wp_enqueue_media();

        wp_enqueue_script(
            'seopulse-local-seo-settings',
            SEOPULSE_ASSETS_URL . 'build/local-seo-settings.js',
            $deps,
            $asset['version'],
            true,
        );

        wp_set_script_translations('seopulse-local-seo-settings', 'seopulse', SEOPULSE_PLUGIN_DIR . 'languages');

        // Locale / 12h logic
        $locale       = get_locale();
        $country_code = '';
        if (is_string($locale) && strpos($locale, '_') !== false) {
            $parts        = explode('_', $locale);
            $country_code = strtoupper(end($parts));
        }

        $am_pm_countries = apply_filters(
            'seopulse_local_seo_am_pm_countries',
            ['US', 'CA', 'AU', 'NZ', 'PH', 'IN', 'PK', 'BD', 'LK', 'MY', 'SG', 'HK', 'EG', 'SA', 'AE'],
        );
        $use12_hour = !empty($country_code)
            ? in_array($country_code, $am_pm_countries, true)
            : (bool) preg_match('/a|A/', (string) get_option('time_format'));

        wp_localize_script(
            'seopulse-local-seo-settings',
            'seopulseLocalSeo',
            [
                'restUrl'      => rest_url('seopulse/v1/local-seo'),
                'restNonce'    => wp_create_nonce('wp_rest'),
                'pluginUrl'    => SEOPULSE_PLUGIN_URL,
                'daysOfWeek'   => LocalSeoDefaults::get_days_of_week(),
                'use12Hour'    => $use12_hour,
                'allowedTypes' => LocalSeoDefaults::get_allowed_types(),
                // Same data as `allowedTypes`, grouped by business category —
                // used to render the Business Type select as <optgroup>s.
                'allowedTypesGrouped' => LocalSeoDefaults::get_allowed_types_grouped(),
            ],
        );

        $settings = get_option(Options::LOCAL_SEO, LocalSeoDefaults::get_default_settings());
        wp_localize_script(
            'seopulse-local-seo-settings',
            'seopulseLocalSeoData',
            is_array($settings) ? $settings : [],
        );
    }

    /**
     * Registers WordPress settings
     *
     * @return void
     */
    public function register_settings(): void
    {
        register_setting(
            'seopulse_local_seo_group',
            Options::LOCAL_SEO,
            [
                'sanitize_callback' => [LocalSeoValidator::class, 'sanitize_settings'],
            ],
        );
    }

    /**
     * Renders the settings page
     *
     * @return void
     */
    public function render_settings_page(): void
    {
        if (!\SEOPulse\Core\Security\Capabilities::can('metaseo')) {
            return;
        }

        AdminPageContent::begin('local_seo', __('Local SEO & Local Business', 'seopulse'));
        if (ModuleManager::instance()->isModuleEnabled('local_seo')) {
            echo '<div id="seopulse-settings-root"></div>';
        }
        AdminPageContent::end();
    }
}
