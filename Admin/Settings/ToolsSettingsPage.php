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
    exit();
}

use SEOPulse\Admin\AdminPageContent;
use SEOPulse\Admin\LogViewerPage;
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
        $menu_title = AdminPageContent::menuLabel('tools', __('Tools', 'seopulse'));

        // The logs page has no menu entry of its own: new errors are signalled here.
        $unseen = LogViewerPage::unseen_error_count();
        if ($unseen > 0) {
            $menu_title .= ' <span class="awaiting-mod seopulse-logs-badge">' . esc_html((string) $unseen) . '</span>';
        }

        add_submenu_page(
            'seopulse',
            __('Tools', 'seopulse'),
            $menu_title,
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

        wp_localize_script('seopulse-tools-settings', 'seopulseTools', [
            'restUrl' => rest_url('seopulse/v1/tools'),
            'nonce' => wp_create_nonce('wp_rest'),
            'pluginUrl' => SEOPULSE_PLUGIN_URL,
            // The role manager routes answer administrators only: the tab is not shown to others.
            'canManageRoles' => current_user_can('manage_options'),
        ]);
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
        $this->render_logs_link();
        AdminPageContent::end();
    }

    /**
     * Link to the logs page, which has no menu entry of its own.
     *
     * @return void
     */
    private function render_logs_link(): void
    {
        $unseen = LogViewerPage::unseen_error_count();

        echo '<div class="seopulse-tools-logs" style="margin:24px 0 0;">';
        echo '<h2 style="margin:0 0 4px;font-size:16px;">' . esc_html__('Troubleshooting', 'seopulse') . '</h2>';
        echo '<p style="margin:0 0 8px;">' .
            esc_html__('Errors and warnings raised by SEOPulse. Useful when you ask for support.', 'seopulse') .
            '</p>';

        if ($unseen > 0) {
            echo '<p style="margin:0 0 8px;"><strong>' .
                esc_html(
                    sprintf(
                        /* translators: %d: number of errors logged since the last visit of the logs page */
                        __('New errors since your last visit: %d', 'seopulse'),
                        $unseen,
                    ),
                ) .
                '</strong></p>';
        }

        echo '<a class="button button-secondary" href="' .
            esc_url(admin_url('admin.php?page=seopulse-logs')) .
            '">' .
            esc_html__('View the logs', 'seopulse') .
            '</a>';
        echo '</div>';
    }
}
