<?php

/**
 * 404 Monitor – Admin Page
 *
 * Registers the admin submenu page and enqueues the React SPA assets
 * with a rich `seopulse404Monitor` config object for the frontend.
 *
 * @package SEOPulse\Admin
 * @since 1.0.0
 */

declare(strict_types=1);

namespace SEOPulse\Admin;

if (!defined('ABSPATH')) {
    exit;
}

use SEOPulse\Core\Contracts\ExecuteHooksAdmin;
use SEOPulse\Core\Module\ModuleManager;

class Monitor404Page implements ExecuteHooksAdmin
{
    private string $page_slug = 'seopulse-404-monitor';

    public function hooks(): void
    {
        add_action('admin_menu', [$this, 'registerPage'], 15);
        add_action('admin_enqueue_scripts', [$this, 'enqueueAssets']);
    }

    public function registerPage(): void
    {
        add_submenu_page(
            'seopulse',
            __('404 Monitor', 'seopulse'),
            AdminPageContent::menuLabel('monitor_404', __('404 Monitor', 'seopulse')),
            \SEOPulse\Core\Security\Capabilities::cap('redirects'),
            $this->page_slug,
            [$this, 'render_page'],
        );
    }

    public function enqueueAssets(string $hook): void
    {
        if ($hook !== 'seopulse_page_' . $this->page_slug) {
            return;
        }

        // When the module is disabled, skip JS/CSS/localization — the API
        // routes they call are gated and would 404.
        if (!ModuleManager::instance()->isModuleEnabled('monitor_404')) {
            return;
        }

        // CSS always loaded for disabled overlay styling
        wp_enqueue_style(
            'seopulse-404-monitor',
            SEOPULSE_PLUGIN_URL . 'assets/css/seopulse-settings.min.css',
            ['wp-components', 'seopulse-admin-global'],
            SEOPULSE_VERSION,
        );

        // 404 Monitor-specific styles (decoupled from the settings shell since 1.3.0)
        wp_enqueue_style(
            'seopulse-404-monitor-css',
            SEOPULSE_ASSETS_URL . 'build/404-monitor.css',
            ['seopulse-404-monitor'],
            SEOPULSE_VERSION,
        );

        wp_enqueue_script(
            'seopulse-404-monitor',
            SEOPULSE_ASSETS_URL . 'build/404-monitor.js',
            ['wp-element', 'wp-components', 'wp-api-fetch', 'wp-i18n', 'wp-hooks'],
            SEOPULSE_VERSION,
            true,
        );

        wp_set_script_translations('seopulse-404-monitor', 'seopulse', SEOPULSE_PLUGIN_DIR . 'languages');

        // Load saved settings for React
        $settings = get_option('seopulse_404_settings', []);
        if (!is_array($settings)) {
            $settings = [];
        }

        wp_localize_script(
            'seopulse-404-monitor',
            'seopulse404Monitor',
            [
                'restUrl'    => rest_url('seopulse/v1/'),
                'nonce'      => wp_create_nonce('wp_rest'),
                'pluginUrl'  => SEOPULSE_ASSETS_URL,
                'siteUrl'    => get_bloginfo('url'),
                'homeUrl'    => home_url('/'),
                'settings'   => $settings,
            ],
        );
    }

    public function render_page(): void
    {
        AdminPageContent::begin('monitor_404', __('404 Monitor', 'seopulse'));

        if (ModuleManager::instance()->isModuleEnabled('monitor_404')) {
            echo '<div id="seopulse-settings-root"></div>';
        }

        AdminPageContent::end();
    }
}
