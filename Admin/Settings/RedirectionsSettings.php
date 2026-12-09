<?php

/**
 * Redirections configuration page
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
use SEOPulse\Modules\Redirections\RedirectionsManager;
use SEOPulse\Modules\Redirections\RedirectRepository;

/**
 * RedirectionsSettings class
 */
class RedirectionsSettings implements ExecuteHooksAdmin
{
    /**
     * Page slug
     *
     * @var string
     */
    private string $page_slug = 'seopulse-redirections';
    /**
     * Registers admin hooks
     *
     * @return void
     */
    public function hooks(): void
    {
        add_action('admin_menu', [$this, 'register_settings_page'], 14);
    }
    /**
     * Manager
     *
     * @var RedirectionsManager
     */
    private RedirectionsManager $manager;

    /**
     * SQL repository
     *
     * @var RedirectRepository
     */
    private RedirectRepository $repository;

    /**
     * Constructor
     */
    public function __construct()
    {
        $this->manager    = new RedirectionsManager();
        $this->repository = new RedirectRepository();
    }

    /**
     * Registers the settings page
     *
     * @return void
     */
    public function register_settings_page(): void
    {
        add_submenu_page(
            'seopulse',
            __('Redirects Manager', 'seopulse'),
            AdminPageContent::menuLabel('redirections', __('Redirects Manager', 'seopulse')),
            \SEOPulse\Core\Security\Capabilities::cap('redirects'),
            $this->page_slug,
            [$this, 'render_settings_page'],
        );

        if (is_admin()) {
            add_action('admin_enqueue_scripts', [$this, 'enqueue_scripts']);
        }
    }

    /**
     * Enqueues admin assets
     *
     * @param string $hook Current page
     * @return void
     */
    public function enqueue_scripts(string $hook): void
    {
        if (strpos($hook, 'seopulse-redirections') === false) {
            return;
        }

        // When the module is disabled, skip JS/CSS/localization — the API
        // routes they call are gated and would 404.
        if (!ModuleManager::instance()->isModuleEnabled('redirections')) {
            return;
        }

        // React SPA entry point
        $asset_file = SEOPULSE_PLUGIN_DIR . 'assets/build/redirections.asset.php';
        $asset      = file_exists($asset_file) ? require $asset_file : ['dependencies' => [], 'version' => SEOPULSE_VERSION];

        wp_enqueue_style(
            'seopulse-redirections-admin-spa',
            SEOPULSE_PLUGIN_URL . 'assets/css/seopulse-settings.min.css',
            [],
            $asset['version'],
        );

        wp_enqueue_style(
            'seopulse-redirections-css',
            SEOPULSE_ASSETS_URL . 'build/redirections.css',
            ['seopulse-redirections-admin-spa'],
            $asset['version'],
        );

        wp_enqueue_script(
            'seopulse-redirections-admin',
            SEOPULSE_ASSETS_URL . 'build/redirections.js',
            array_merge($asset['dependencies'], ['seopulse-admin-global']),
            $asset['version'],
            true,
        );

        wp_set_script_translations('seopulse-redirections-admin', 'seopulse', SEOPULSE_PLUGIN_DIR . 'languages');

        // Localization
        wp_localize_script(
            'seopulse-redirections-admin',
            'seopulseRedirections',
            [
                'ajaxUrl'    => admin_url('admin-ajax.php'),
                'nonce'      => wp_create_nonce('seopulse_redirections'),
                'restUrl'    => rest_url('seopulse/v1/redirections'),
                'restNonce'  => wp_create_nonce('wp_rest'),
                'pluginUrl'  => SEOPULSE_PLUGIN_URL,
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
        if (!\SEOPulse\Core\Security\Capabilities::can('redirects')) {
            return;
        }

        AdminPageContent::begin('redirections', __('Redirects Manager', 'seopulse'));
        if (ModuleManager::instance()->isModuleEnabled('redirections')) {
            echo '<div id="seopulse-settings-root"></div>';
        }
        AdminPageContent::end();
    }
}
