<?php

/**
 * Tools > Settings administration page (Export / Import)
 *
 * Registers a "Tools" submenu under SEOPulse and renders the
 * React page that handles export and import of global configuration.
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

/**
 * ToolsSettingsPage class
 */
class ToolsSettingsPage implements ExecuteHooksAdmin
{
    /**
     * Page slug
     *
     * @var string
     */
    private string $page_slug = 'seopulse-tools';

    /**
     * Registers admin hooks
     *
     * @return void
     */
    public function hooks(): void
    {
        add_action('admin_menu', [$this, 'register_page'], 80);
        add_action('admin_enqueue_scripts', [$this, 'enqueue_assets']);
    }

    /**
     * Registers the "Tools" submenu in the SEOPulse menu
     *
     * @return void
     */
    public function register_page(): void
    {
        add_submenu_page(
            'seopulse',
            __('Tools', 'seopulse'),
            AdminPageContent::menuLabel('tools', __('Tools', 'seopulse')),
            \SEOPulse\Core\Security\Capabilities::cap('settings'),
            $this->page_slug,
            [$this, 'render_settings_page'],
        );
    }

    /**
     * Enqueues React assets only on the Tools page
     *
     * @param string $hook Current page
     * @return void
     */
    public function enqueue_assets(string $hook): void
    {
        if ($hook !== 'seopulse_page_' . $this->page_slug) {
            return;
        }

        $script_asset_path = SEOPULSE_PLUGIN_DIR . 'assets/build/tools-settings.asset.php';

        if (!file_exists($script_asset_path)) {
            return;
        }

        $script_asset = require $script_asset_path;

        wp_enqueue_script(
            'seopulse-tools-settings',
            SEOPULSE_ASSETS_URL . 'build/tools-settings.js',
            $script_asset['dependencies'],
            $script_asset['version'],
            true,
        );

        wp_set_script_translations('seopulse-tools-settings', 'seopulse', SEOPULSE_PLUGIN_DIR . 'languages');

        wp_enqueue_style(
            'seopulse-tools-settings',
            SEOPULSE_PLUGIN_URL . 'assets/css/seopulse-settings.min.css',
            ['wp-components', 'seopulse-admin-global'],
            $script_asset['version'],
        );

        wp_enqueue_style(
            'seopulse-tools-css',
            SEOPULSE_ASSETS_URL . 'build/tools-settings.css',
            ['seopulse-tools-settings'],
            $script_asset['version'],
        );

        wp_localize_script(
            'seopulse-tools-settings',
            'seopulseTools',
            [
                'restUrl'   => rest_url('seopulse/v1/tools'),
                'nonce'     => wp_create_nonce('wp_rest'),
                'pluginUrl' => SEOPULSE_PLUGIN_URL,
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
        if (!\SEOPulse\Core\Security\Capabilities::can('settings')) {
            return;
        }

        AdminPageContent::begin('tools', __('Tools', 'seopulse'));
        echo '<div id="seopulse-settings-root"></div>';
        AdminPageContent::end();
    }
}
