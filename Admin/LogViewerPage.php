<?php

/**
 * Log Viewer administration page
 *
 * Shows recent log entries with level filtering, export and clear actions.
 *
 * @package SEOPulse\Admin
 * @since 1.0.0
 */

declare(strict_types=1);

namespace SEOPulse\Admin;

if (!defined('ABSPATH')) {
    exit();
}

use SEOPulse\Core\Contracts\ExecuteHooksAdmin;
use SEOPulse\Core\Logger;

use function SEOPulse\seopulse_get_service;

/**
 * LogViewerPage class
 */
class LogViewerPage implements ExecuteHooksAdmin
{
    /**
     * Page slug
     *
     * @var string
     */
    private string $page_slug = 'seopulse-logs';

    /**
     * Registers admin hooks
     *
     * @return void
     */
    public function hooks(): void
    {
        add_action('admin_menu', [$this, 'register_page'], 70);
        add_action('admin_menu', [$this, 'hide_menu_entry'], 999);
        add_filter('submenu_file', [$this, 'highlight_submenu']);
        add_action('admin_init', [$this, 'handle_actions']);
        add_action('admin_enqueue_scripts', [$this, 'enqueue_assets']);
    }

    /**
     * Enqueues admin CSS and JS for the logs page
     *
     * @param string $hook Current admin page
     * @return void
     */
    public function enqueue_assets(string $hook): void
    {
        if (strpos($hook, $this->page_slug) === false) {
            return;
        }

        $react_asset_file = SEOPULSE_PLUGIN_DIR . 'assets/build/logs-viewer.asset.php';
        $asset = require $react_asset_file;

        wp_enqueue_script(
            'seopulse-logs-viewer',
            SEOPULSE_PLUGIN_URL . 'assets/build/logs-viewer.js',
            $asset['dependencies'],
            $asset['version'],
            true,
        );

        wp_set_script_translations('seopulse-logs-viewer', 'seopulse', SEOPULSE_PLUGIN_DIR . 'languages');

        wp_enqueue_style(
            'seopulse-logs-viewer',
            SEOPULSE_PLUGIN_URL . 'assets/css/seopulse-settings.min.css',
            ['wp-components', 'seopulse-admin-global'],
            $asset['version'],
        );

        wp_enqueue_style(
            'seopulse-logs-viewer-css',
            SEOPULSE_ASSETS_URL . 'build/logs-viewer.css',
            ['seopulse-logs-viewer'],
            $asset['version'],
        );

        $logger = seopulse_get_service('Logger');
        $dailyCounts = $logger instanceof Logger ? $logger->getDailyCounts(7) : [];
        $sources = $logger instanceof Logger ? $logger->getDistinctSources() : [];
        $retention =
            $logger instanceof Logger
                ? $logger->getRetentionSettings()
                : ['max_file_size' => 5242880, 'max_files' => 5];
        $fileSize = $logger instanceof Logger ? $logger->getFileSize() : 0;

        // Current filter
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only routing flag, or the nonce is verified by the caller.
        $level_filter = isset($_GET['level']) ? sanitize_text_field(wp_unslash($_GET['level'])) : '';
        $allowed_levels = ['', Logger::LEVEL_DEBUG, Logger::LEVEL_INFO, Logger::LEVEL_WARNING, Logger::LEVEL_ERROR];
        if (!in_array($level_filter, $allowed_levels, true)) {
            $level_filter = '';
        }

        // Initial entries for SSR-like fast paint
        $all_entries = $logger instanceof Logger ? $logger->readLastLines(500, $level_filter ?: null) : [];
        $entries = array_values(array_reverse($all_entries));
        $paged = array_slice($entries, 0, 50);
        $counts =
            $logger instanceof Logger
                ? $logger->countByLevel(500)
                : ['error' => 0, 'warning' => 0, 'info' => 0, 'debug' => 0];

        wp_localize_script('seopulse-logs-viewer', 'seopulseLogs', [
            'restUrl' => rest_url('seopulse/v1/logs'),
            'nonce' => wp_create_nonce('wp_rest'),
            'pluginUrl' => SEOPULSE_PLUGIN_URL,
            'dailyCounts' => $dailyCounts,
            'sources' => $sources,
            'settings' => $retention,
            'initialEntries' => $paged,
            'initialTotal' => count($entries),
            'initialCounts' => $counts,
            'fileSize' => $fileSize,
            'levelFilter' => $level_filter,
        ]);
    }

    /**
     * Registers the logs page under the SEOPulse menu; hide_menu_entry() then hides its link.
     *
     * The page is reached from Tools (link and badge of new errors) and by its address,
     * admin.php?page=seopulse-logs. It is registered under SEOPulse, not with an empty parent,
     * because WordPress works out which menu to keep open from the submenu the page belongs to
     * (get_admin_page_parent() runs after the parent_file filter and overwrites it).
     *
     * @return void
     */
    public function register_page(): void
    {
        add_submenu_page(
            'seopulse',
            __('Logs', 'seopulse'),
            __('Logs', 'seopulse'),
            \SEOPulse\Core\Security\Capabilities::cap('settings'),
            $this->page_slug,
            [$this, 'render_settings_page'],
        );
    }

    /**
     * Hides the link of the logs page in the menu while keeping the page registered.
     *
     * The fifth element of a submenu entry is a CSS class of its <li>; "hidden" is a WordPress
     * admin class (display: none). Run late so that the entry exists, and before the menu is printed.
     *
     * @return void
     */
    public function hide_menu_entry(): void
    {
        global $submenu;

        if (empty($submenu['seopulse']) || !is_array($submenu['seopulse'])) {
            return;
        }

        foreach ($submenu['seopulse'] as $index => $item) {
            if (($item[2] ?? '') === $this->page_slug) {
                $submenu['seopulse'][$index][4] = trim(($item[4] ?? '') . ' hidden');
            }
        }
    }

    /**
     * Highlights "Tools" while the logs page is displayed, since that is where it is reached from.
     *
     * @param string|null $submenu_file Current submenu file.
     * @return string|null
     */
    public function highlight_submenu($submenu_file)
    {
        return $this->is_logs_screen() ? 'seopulse-tools' : $submenu_file;
    }

    /**
     * Whether the current request is for the logs page.
     *
     * @return bool
     */
    private function is_logs_screen(): bool
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- reading the page slug to pick a menu entry.
        $page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';

        return $this->page_slug === $page;
    }

    /**
     * Handle clear and export POST actions
     *
     * @return void
     */
    public function handle_actions(): void
    {
        if (!isset($_GET['page']) || $_GET['page'] !== $this->page_slug) {
            return;
        }

        if (!\SEOPulse\Core\Security\Capabilities::can('settings')) {
            return;
        }

        // Clear action
        if (isset($_POST['seopulse_clear_logs'])) {
            if (
                !isset($_POST['_wpnonce']) ||
                !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['_wpnonce'])), 'seopulse_clear_logs')
            ) {
                wp_die(esc_html__('Security check failed.', 'seopulse'));
            }

            $logger = seopulse_get_service('Logger');
            if ($logger instanceof Logger) {
                $logger->clear();
            }

            wp_safe_redirect(admin_url('admin.php?page=' . $this->page_slug . '&cleared=1'));
            exit();
        }

        // Export action
        if (isset($_POST['seopulse_export_logs'])) {
            if (
                !isset($_POST['_wpnonce']) ||
                !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['_wpnonce'])), 'seopulse_export_logs')
            ) {
                wp_die(esc_html__('Security check failed.', 'seopulse'));
            }

            $logger = seopulse_get_service('Logger');
            if (!($logger instanceof Logger)) {
                return;
            }

            $contents = $logger->getContents();

            header('Content-Type: text/plain; charset=utf-8');
            header('Content-Disposition: attachment; filename="seopulse-logs-' . gmdate('Y-m-d') . '.log"');
            header('Content-Length: ' . strlen($contents));
            echo esc_html($contents);
            exit();
        }
    }

    /**
     * Renders the log viewer page
     *
     * @return void
     */
    public function render_settings_page(): void
    {
        if (!\SEOPulse\Core\Security\Capabilities::can('settings')) {
            return;
        }

        $logger = seopulse_get_service('Logger');
        if (!($logger instanceof Logger)) {
            echo '<div class="wrap"><h1>' . esc_html__('Logs', 'seopulse') . '</h1>';
            echo '<p>' . esc_html__('Logger service is not available.', 'seopulse') . '</p></div>';

            return;
        }

        // Mark errors as seen on page visit
        $this->mark_errors_seen($logger);

        AdminPageContent::begin('logs', __('Logs', 'seopulse'));
        echo '<div id="seopulse-settings-root"></div>';
        AdminPageContent::end();
    }

    /**
     * Get count of unseen error log entries since last visit
     *
     * Read once per request: the Tools menu entry and the Tools page both ask for it.
     *
     * @return int
     */
    public static function unseen_error_count(): int
    {
        static $count = null;

        if (null !== $count) {
            return $count;
        }

        $count = self::count_unseen_errors();

        return $count;
    }

    /**
     * @return int
     */
    private static function count_unseen_errors(): int
    {
        $user_id = get_current_user_id();
        if ($user_id === 0) {
            return 0;
        }

        $last_seen = get_user_meta($user_id, 'seopulse_logs_last_seen', true);
        if (empty($last_seen)) {
            return 0;
        }

        $logger = seopulse_get_service('Logger');
        if (!($logger instanceof Logger)) {
            return 0;
        }

        $entries = $logger->readLastLines(500, Logger::LEVEL_ERROR);
        $count = 0;

        foreach ($entries as $entry) {
            if (($entry['timestamp'] ?? '') > $last_seen) {
                ++$count;
            }
        }

        return $count;
    }

    /**
     * Mark errors as seen by saving current timestamp to user meta
     *
     * @param Logger $logger
     * @return void
     */
    private function mark_errors_seen(Logger $logger): void
    {
        $user_id = get_current_user_id();
        if ($user_id === 0) {
            return;
        }

        update_user_meta($user_id, 'seopulse_logs_last_seen', gmdate('Y-m-d\TH:i:s\Z'));
    }
}
