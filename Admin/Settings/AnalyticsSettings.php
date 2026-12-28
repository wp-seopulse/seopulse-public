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
use SEOPulse\Core\AnalyticsSettingsGuard;
use SEOPulse\Core\Constants\Options;
use SEOPulse\Core\Contracts\ExecuteHooksAdmin;
use SEOPulse\Core\Module\ModuleManager;
use SEOPulse\Core\Http\ClientIp;
use SEOPulse\Modules\Analytics\ConsentManager;
use SEOPulse\Modules\Analytics\WpConsentApi;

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
        add_action('admin_notices', [$this, 'render_consent_notices']);
    }

    /**
     * Persistent notices about the consent of the visitors
     *
     * - On every admin screen while trackers run and nobody has said who
     *   collects the consent.
     * - On the dashboard and SEOPulse screens while the banner is on without
     *   a privacy policy link.
     *
     * @return void
     */
    public function render_consent_notices(): void
    {
        if (
            !ModuleManager::instance()->isModuleEnabled('analytics')
            || !\SEOPulse\Core\Security\Capabilities::can('analytics')
        ) {
            return;
        }

        $settings = (array) get_option(Options::ANALYTICS, []);
        $url      = admin_url('admin.php?page=' . $this->page_slug);

        if (AnalyticsSettingsGuard::needsDecision($settings)) {
            $this->print_notice(
                __('SEOPulse: your tracking scripts load for every visitor without asking for consent. Say who collects consent: the SEOPulse banner, another consent plugin, or none.', 'seopulse'),
                $url,
                __('Choose now', 'seopulse'),
            );
            return;
        }

        $screen    = get_current_screen();
        $screen_id = $screen ? (string) $screen->id : '';
        $plugins   = WpConsentApi::consentPlugins();

        if (
            ($screen_id === 'dashboard' || $screen_id === 'plugins' || str_contains($screen_id, 'seopulse'))
            && !empty($settings['enabled'])
            && $plugins !== []
        ) {
            $this->print_notice(
                sprintf(
                    /* translators: %s: names of the active consent plugins */
                    __('SEOPulse: its consent banner is on while %s is also active. Visitors may see two banners: keep only one.', 'seopulse'),
                    implode(', ', array_unique($plugins)),
                ),
                $url,
                __('Choose who collects consent', 'seopulse'),
            );
        }

        if (
            ($screen_id === 'dashboard' || str_contains($screen_id, 'seopulse'))
            && !empty($settings['enabled'])
            && empty($settings['privacy_policy_url'])
            && get_privacy_policy_url() === ''
        ) {
            $this->print_notice(
                __('SEOPulse: the consent banner has no link to a privacy policy. Visitors must be able to read it before they choose.', 'seopulse'),
                $url,
                __('Add the link', 'seopulse'),
            );
        }
    }

    /**
     * Prints one warning notice with a link
     *
     * @param string $message Notice text
     * @param string $url     Link target
     * @param string $label   Link text
     * @return void
     */
    private function print_notice(string $message, string $url, string $label): void
    {
        printf(
            '<div class="notice notice-warning"><p>%1$s <a href="%2$s">%3$s</a></p></div>',
            esc_html($message),
            esc_url($url),
            esc_html($label),
        );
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
                'canEditCode'    => current_user_can('unfiltered_html'),
                'canEditSources' => AnalyticsSettingsGuard::canEditSources(),
                'consentApi'     => WpConsentApi::status($settings),
                'proxyUndeclared' => ClientIp::proxyHeaderWithoutDeclaration(),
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
