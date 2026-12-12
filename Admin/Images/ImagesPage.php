<?php

/**
 * Images page.
 *
 * One screen for everything about images: Image SEO settings, the diagnostic of the media library and the
 * attachment pages. It replaces the two Image SEO tabs of Titles & Metas and the two hidden pages that only
 * redirected there. The right to open it is the one of Meta SEO (delegable to a role).
 *
 * @package SEOPulse\Admin\Images
 * @since 2.1.1
 */

declare(strict_types=1);

namespace SEOPulse\Admin\Images;

if (!defined('ABSPATH')) {
    exit;
}

use SEOPulse\Admin\AdminPageContent;
use SEOPulse\Api\Images\ImageSettingsController;
use SEOPulse\Core\Contracts\ExecuteHooksAdmin;
use SEOPulse\Core\Module\ModuleManager;
use SEOPulse\Core\Security\Capabilities;

/**
 * ImagesPage class
 */
class ImagesPage implements ExecuteHooksAdmin
{
    public const PAGE_SLUG = 'seopulse-images';

    /**
     * Registers admin hooks
     */
    public function hooks(): void
    {
        add_action('admin_menu', [$this, 'register_page'], 13);
        add_action('admin_init', [$this, 'redirect_legacy_pages']);
    }

    /**
     * Sends the two pages that existed before 2.1.1 (hidden, they only redirected to Titles & Metas) to
     * their tab of this page, so old bookmarks keep working.
     */
    public function redirect_legacy_pages(): void
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- navigation only, nothing is changed
        $page = isset($_GET['page']) ? sanitize_key(wp_unslash((string) $_GET['page'])) : '';
        $tabs = [
            'seopulse-image-alt'        => 'settings',
            'seopulse-image-diagnostic' => 'diagnostic',
        ];

        if (!isset($tabs[ $page ]) || !Capabilities::can('metaseo')) {
            return;
        }

        wp_safe_redirect(admin_url('admin.php?page=' . self::PAGE_SLUG . '#tab=' . $tabs[ $page ]));
        exit;
    }

    /**
     * Registers the submenu page under SEOPulse.
     */
    public function register_page(): void
    {
        $hook = add_submenu_page(
            'seopulse',
            __('Images', 'seopulse'),
            AdminPageContent::menuLabel('images', __('Images', 'seopulse')),
            Capabilities::cap('metaseo'),
            self::PAGE_SLUG,
            [$this, 'render_page'],
        );

        if ($hook) {
            add_action('admin_enqueue_scripts', [$this, 'enqueue_assets']);
        }
    }

    /**
     * Enqueues the React app and its data.
     *
     * @param string $hook Current admin page hook.
     */
    public function enqueue_assets(string $hook): void
    {
        if (!str_contains($hook, self::PAGE_SLUG)) {
            return;
        }

        // Module off: no app, it would replace the disabled notice (same root id).
        if (!ModuleManager::instance()->isModuleEnabled('images')) {
            return;
        }

        $asset_file = SEOPULSE_PLUGIN_DIR . 'assets/build/images-settings.asset.php';
        $asset      = file_exists($asset_file)
            ? require $asset_file
            : [
                'dependencies' => ['wp-element', 'wp-i18n', 'wp-api-fetch', 'wp-components'],
                'version'      => SEOPULSE_VERSION,
            ];

        wp_enqueue_style(
            'seopulse-images-settings',
            SEOPULSE_PLUGIN_URL . 'assets/css/seopulse-settings.min.css',
            ['wp-components'],
            $asset['version'],
        );

        wp_enqueue_style(
            'seopulse-images-css',
            SEOPULSE_ASSETS_URL . 'build/images-settings.css',
            ['seopulse-images-settings'],
            $asset['version'],
        );

        // Styles of the diagnostic table
        wp_enqueue_style(
            'seopulse-image-diagnostic',
            SEOPULSE_PLUGIN_URL . 'assets/css/image-diagnostic.min.css',
            ['seopulse-admin-global'],
            SEOPULSE_VERSION,
        );

        wp_enqueue_script(
            'seopulse-images-settings',
            SEOPULSE_ASSETS_URL . 'build/images-settings.js',
            $asset['dependencies'],
            $asset['version'],
            true,
        );

        wp_set_script_translations('seopulse-images-settings', 'seopulse', SEOPULSE_PLUGIN_DIR . 'languages');

        wp_localize_script(
            'seopulse-images-settings',
            'seopulseImages',
            [
                'restUrl'   => rest_url('seopulse/v1/'),
                'nonce'     => wp_create_nonce('wp_rest'),
                'pluginUrl' => SEOPULSE_PLUGIN_URL,
                'settings'  => ImageSettingsController::payload(),
                'toolsUrl'  => admin_url('admin.php?page=seopulse-tools'),
            ],
        );
    }

    /**
     * Renders the React root container.
     */
    public function render_page(): void
    {
        if (!Capabilities::can('metaseo')) {
            return;
        }

        AdminPageContent::begin('images', __('Images', 'seopulse'));

        // Mount the app only while the module is on, otherwise it would replace the disabled notice.
        if (ModuleManager::instance()->isModuleEnabled('images')) {
            echo '<div id="seopulse-settings-root"></div>';
        }

        AdminPageContent::end();
    }
}
