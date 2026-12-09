<?php

/**
 * Analytics Settings administration page
 *
 * Registers the "Analytics" submenu under SEOPulse and renders the
 * React page for cookie consent configuration.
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
use SEOPulse\Core\Contracts\ExecuteHooksAdmin;
use SEOPulse\Core\Module\ModuleManager;
use SEOPulse\Modules\Analytics\ConsentManager;

/**
 * AnalyticsSettings class
 *
 * Manages the Analytics & Cookie Consent admin page with React UI.
 */
class AnalyticsSettings implements ExecuteHooksAdmin
{
    /**
     * Page slug
     *
     * @var string
     */
    private string $page_slug = 'seopulse-analytics';

    /**
     * Registers admin hooks
     *
     * @return void
     */
    public function hooks(): void
    {
        add_action('admin_menu', [$this, 'register_page'], 11);
        add_action('admin_enqueue_scripts', [$this, 'enqueue_assets']);
    }

    /**
     * Registers the "Analytics" submenu in the SEOPulse menu
     *
     * @return void
     */
    public function register_page(): void
    {
        add_submenu_page(
            'seopulse',
            __('Analytics & Cookies', 'seopulse'),
            AdminPageContent::menuLabel('analytics', __('Analytics', 'seopulse')),
            \SEOPulse\Core\Security\Capabilities::cap('analytics'),
            $this->page_slug,
            [$this, 'render_settings_page'],
        );
    }

    /**
     * Enqueue React assets only on the Analytics page
     *
     * @param string $hook Current admin page hook
     * @return void
     */
    public function enqueue_assets(string $hook): void
    {
        if ($hook !== 'seopulse_page_' . $this->page_slug) {
            return;
        }

        // When the module is disabled, skip JS/CSS/localization — the API
        // routes they call are gated and would 404.
        if (!ModuleManager::instance()->isModuleEnabled('analytics')) {
            return;
        }

        // CSS is always loaded so the page renders correctly even when
        // the module is disabled (the "disabled" overlay needs styling).
        $script_asset_path = SEOPULSE_PLUGIN_DIR . 'assets/build/analytics-settings.asset.php';
        $script_asset      = file_exists($script_asset_path)
            ? require $script_asset_path
            : [
                'dependencies' => [],
                'version'      => SEOPULSE_VERSION,
            ];

        wp_enqueue_style(
            'seopulse-analytics-settings',
            SEOPULSE_PLUGIN_URL . 'assets/css/seopulse-settings.min.css',
            ['wp-components', 'seopulse-admin-global'],
            $script_asset['version'],
        );

        wp_enqueue_style(
            'seopulse-analytics-css',
            SEOPULSE_ASSETS_URL . 'build/analytics-settings.css',
            ['seopulse-analytics-settings'],
            $script_asset['version'],
        );

        wp_enqueue_script(
            'seopulse-analytics-settings',
            SEOPULSE_ASSETS_URL . 'build/analytics-settings.js',
            $script_asset['dependencies'],
            $script_asset['version'],
            true,
        );

        wp_set_script_translations('seopulse-analytics-settings', 'seopulse', SEOPULSE_PLUGIN_DIR . 'languages');

        $consentManager = new ConsentManager();
        $settings       = $consentManager->getSettings();

        wp_localize_script(
            'seopulse-analytics-settings',
            'seopulseAnalytics',
            [
                'restUrl'        => rest_url('seopulse/v1/analytics'),
                'nonce'          => wp_create_nonce('wp_rest'),
                'pluginUrl'      => SEOPULSE_PLUGIN_URL,
                'settings'       => $settings,
                'tracking'       => [
                    'gtm_enabled' => !empty($settings['gtm_enabled']),
                    'gtm_id'      => $settings['gtm_id'] ?? '',
                    'ga4_enabled' => !empty($settings['ga4_enabled']),
                    'ga4_id'      => $settings['ga4_id'] ?? '',
                ],
                'availableRoles' => $this->get_available_roles(),
                'privacyPageUrl' => get_privacy_policy_url(),
            ],
        );
    }

    /**
     * Returns an array of available roles for Google Analytics
     *
     * @return array<string, string>
     */
    private function get_available_roles(): array
    {
        $roles = wp_roles();
        $result = [];
        foreach ($roles->roles as $key => $role) {
            $result[] = [
                'value' => $key,
                'label' => translate_user_role($role['name']),
            ];
        }

        return $result;
    }

    /**
     * Renders the React page container
     *
     * @return void
     */
    public function render_settings_page(): void
    {
        if (!\SEOPulse\Core\Security\Capabilities::can('analytics')) {
            return;
        }

        AdminPageContent::begin('analytics', __('Analytics & Cookie Consent', 'seopulse'));
        if (ModuleManager::instance()->isModuleEnabled('analytics')) {
            echo '<div id="seopulse-settings-root"></div>';
        }
        AdminPageContent::end();
    }
}
