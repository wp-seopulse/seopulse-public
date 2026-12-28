<?php

/**
 * SEOPulse — Uninstallation cleanup.
 *
 * Safe by default: deleting the plugin NEVER erases the user's SEO work
 * (settings, per-post SEO metadata, redirects, 404 logs, tables).
 * Permanent data removal is opt-in, through either:
 *   - the constant  SEOPULSE_REMOVE_DATA  (true) in wp-config.php, or
 *   - the option    seopulse_delete_data_on_uninstall  (true), per site.
 * Non-destructive cleanup (scheduled work, caches, transients, generated logs
 * directory, managed robots.txt block, rewrite rules) always runs.
 *
 * Even with the opt-in, data is preserved while a SEOPulse add-on remains
 * installed, because it may still depend on the CORE.
 *
 * @package SEOPulse
 * @since 1.0.0
 */

defined('ABSPATH') || exit;

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

if (!defined('SEOPULSE_UNINSTALL')) {
    define('SEOPULSE_UNINSTALL', true);
}

// ── Protect data still owned or consumed by a SEOPulse add-on ───────────────
if (!function_exists('get_plugins')) {
    require_once ABSPATH . 'wp-admin/includes/plugin.php';
}

$seopulse_installed_plugins = function_exists('get_plugins') ? get_plugins() : [];
if (function_exists('get_mu_plugins')) {
    $seopulse_installed_plugins = array_merge($seopulse_installed_plugins, get_mu_plugins());
}

$seopulse_has_addon = false;
$core_plugin_file = (string) WP_UNINSTALL_PLUGIN;

foreach ($seopulse_installed_plugins as $plugin_file => $plugin_data) {
    if ($plugin_file === $core_plugin_file) {
        continue;
    }

    $identity = strtolower(
        (string) $plugin_file . ' '
        . (string) ($plugin_data['Name'] ?? '') . ' '
        . (string) ($plugin_data['TextDomain'] ?? ''),
    );
    $identity = preg_replace('/[^a-z0-9]/', '', $identity) ?? $identity;

    if (str_contains($identity, 'seopulse')) {
        $seopulse_has_addon = true;
        break;
    }
}

/**
 * Allows an integration to preserve shared SEOPulse data during CORE removal.
 *
 * @param bool $preserve Whether data should be preserved.
 * @param array $plugins Installed plugin headers.
 */
$seopulse_preserve_data = (bool) apply_filters(
    'seopulse_preserve_shared_data_on_uninstall',
    $seopulse_has_addon,
    $seopulse_installed_plugins,
);

if ($seopulse_preserve_data) {
    // The add-on owns or may still consume shared options, metadata, tables,
    // scheduled work and generated files. Its own uninstall routine can clean
    // shared data when the last add-on is removed.
    return;
}

/**
 * Whether permanent data removal was explicitly requested for the current site.
 *
 * The constant wins over the option so a network operator can force either
 * behaviour. Default: keep everything.
 */
$seopulse_wants_data_removal = static function (): bool {
    if (defined('SEOPULSE_REMOVE_DATA')) {
        return (bool) SEOPULSE_REMOVE_DATA;
    }

    return (bool) get_option('seopulse_delete_data_on_uninstall', false);
};

// ── CORE-owned options ─────────────────────────────────────────────────────
$seopulse_options_to_delete = [
    'seopulse_settings',
    'seopulse_meta_seo_global',
    'seopulse_local_seo_settings',
    'seopulse_redirections',
    'seopulse_404_logs',
    'seopulse_404_log', // Legacy option key.
    'seopulse_sitemap_settings',
    'seopulse_version',
    'seopulse_trusted_proxies',
    'seopulse_links_generation',
    'seopulse_activated_time',
    'seopulse_modules_enabled',
    'seopulse_analytics_settings',
    'seopulse_consent_banners',
    'seopulse_meta_templates',
    'seopulse_archive_settings',
    'seopulse_taxonomy_settings',
    'seopulse_editor_access',
    'seopulse_head_cache_version',
    'seopulse_html_sitemap_version',
    'seopulse_404_monitor_db_version',
    'seopulse_indexing_settings',
    'seopulse_page_builders_settings',
    'seopulse_image_alt_settings',
    'seopulse_images',
    'seopulse_image_usage',
    'seopulse_image_rename_log',
    'seopulse_admin_columns_settings',
    'seopulse_setup_complete',
    'seopulse_wizard_dismissed',
    'seopulse_wizard_profile',
    'seopulse_wizard_metrics',
    'seopulse_wizard_meta_seo_recommendations',
    'seopulse_wizard_local_seo_recommendations',
    'seopulse_config_backup',
    'seopulse_404_settings',
    'seopulse_log_settings',
    'seopulse_redirect_debug',
    'seopulse_classmap',
    'seopulse_kw_index_version',
    'seopulse_kw_index_cursor',
    'seopulse_url_hash_schema',
    'seopulse_url_hash_backfill',
    'seopulse_score_history',
    'seopulse_redirects_state',
    'seopulse_conflict_mode',
    'seopulse_readability_manual_language',
    'seopulse_migration_state',
    'seopulse_migration_log',
    'seopulse_migration_lock',
    'seopulse_delete_data_on_uninstall', // The opt-in flag itself.
    'seopulse_strip_category_base',
    'seopulse_strip_product_category_base',
];

// Pro-owned options (for example Search Console and white-label settings) are
// intentionally not listed here.

// ── CORE-owned metadata ───────────────────────────────────────────────────
$seopulse_post_meta_keys = [
    '_seopulse_focus_keyword', // Deprecated single-keyword field.
    '_seopulse_focus_keywords',
    '_seopulse_score',
    '_seopulse_last_analysis',
    '_seopulse_scores',
    '_seopulse_score_cap',
    '_seopulse_recommendations_count',
    '_seopulse_dismissed_recommendations',
    '_seopulse_meta_seo',
    '_seopulse_schema_data',
    '_seopulse_redirect_url',
    '_seopulse_redirect_type',
    '_seopulse_exclude_sitemap',
    '_seopulse_sitemap_priority',
    '_seopulse_sitemap_changefreq',
    '_seopulse_news_keywords',
    '_seopulse_stock_tickers',
    '_seopulse_kw_idx', // Normalised keyword index (language variants: see the pattern below).
    '_seopulse_kw_main',
    '_seopulse_image_decorative', // Per-media image options.
    '_seopulse_image_alt_override',
    '_seopulse_image_no_sitemap',
    '_seopulse_image_no_rename',
];

$seopulse_term_meta_keys = [
    '_seopulse_term_meta_seo',
];

$seopulse_user_meta_keys = [
    'seopulse_logs_last_seen',
    'seopulse_dismissed_notifications',
    'seopulse_dashboard_layout',
    'seopulse_conflict_notice_dismissed',
];

// ── Scheduled work owned by the CORE ──────────────────────────────────────
$seopulse_cron_hooks = [
    'seopulse_daily_cleanup',
    'seopulse_indexing_health_check',
    'seopulse_indexing_process_submission',
    'seopulse_head_warm',
    'seopulse_kw_index_backfill',
    'seopulse_404_cleanup_cron',
    'seopulse_404_stats_cron',
    'seopulse_404_weekly_report',
    'seopulse_consent_log_cleanup',
];

// ── CORE-owned database tables ────────────────────────────────────────────
$seopulse_table_suffixes = [
    'seopulse_analysis_history', // Legacy table from earlier releases.
    'seopulse_redirects',
    'seopulse_404_logs',
    'seopulse_404_stats',
    'seopulse_indexing_log',
    'seopulse_consent_log',
];

// Load the cache abstraction so its versioned groups can be invalidated
// without flushing the site's entire persistent object cache.
require_once __DIR__ . '/Core/Cache/ObjectCache.php';

/**
 * Delete all SEOPulse-prefixed transients for the current site.
 *
 * Resolve names first and call delete_transient() so persistent object-cache
 * backends are invalidated too; the final SQL delete is a defensive cleanup.
 */
$seopulse_delete_transients = static function (): void {
    global $wpdb;

    $prefixes = [
        '_transient_seopulse_',
        '_transient_timeout_seopulse_',
        '_transient__seopulse_',
        '_transient_timeout__seopulse_',
    ];
    $patterns = array_map(
        static fn (string $prefix): string => $wpdb->esc_like($prefix) . '%',
        $prefixes,
    );

    $conditions = implode(' OR ', array_fill(0, count($patterns), 'option_name LIKE %s'));
    $sql = "SELECT option_name FROM {$wpdb->options} WHERE {$conditions}";
    // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table names and fixed SQL fragments only; values go through prepare().
    $option_names = $wpdb->get_col($wpdb->prepare($sql, ...$patterns));

    $transient_names = [];

    foreach ((array) $option_names as $option_name) {
        $option_name = (string) $option_name;

        if (str_starts_with($option_name, '_transient_timeout_')) {
            $transient_name = substr($option_name, strlen('_transient_timeout_'));
        } elseif (str_starts_with($option_name, '_transient_')) {
            $transient_name = substr($option_name, strlen('_transient_'));
        } else {
            continue;
        }

        if (str_starts_with($transient_name, 'seopulse_') || str_starts_with($transient_name, '_seopulse_')) {
            $transient_names[$transient_name] = true;
        }
    }

    foreach (array_keys($transient_names) as $transient_name) {
        delete_transient($transient_name);
    }

    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- table names and fixed SQL fragments only; values go through prepare().
    $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE {$conditions}", ...$patterns));
};

/** Invalidate known SEOPulse object-cache groups for the current site. */
$seopulse_flush_object_cache = static function (): void {
    $groups = [
        'seopulse_dashboard',
        'seopulse_analysis',
        'seopulse_404',
        'seopulse_html_sitemap',
        'seopulse_sitemap',
        'seopulse_images',
        'seopulse_redirects',
    ];

    if (function_exists('wp_cache_flush_group')) {
        foreach ($groups as $group) {
            wp_cache_flush_group($group);
        }
    }

    SEOPulse\Core\Cache\ObjectCache::flush_all();
};

/** Initialize the WordPress filesystem once and return the adapter if available. */
$seopulse_get_filesystem = static function (): ?object {
    if (!function_exists('WP_Filesystem')) {
        require_once ABSPATH . 'wp-admin/includes/file.php';
    }

    global $wp_filesystem;

    if (!WP_Filesystem() || !is_object($wp_filesystem)) {
        return null;
    }

    return $wp_filesystem;
};

/** Delete only the log directory owned by the CORE, never a shared uploads/seopulse folder. */
$seopulse_delete_uploads = static function () use ($seopulse_get_filesystem): void {
    $upload = wp_upload_dir(null, false);
    $base = (string) ($upload['basedir'] ?? '');

    if ($base === '') {
        return;
    }

    $log_dir = rtrim($base, '/\\') . '/seopulse-logs';
    $filesystem = $seopulse_get_filesystem();

    if ($filesystem && $filesystem->exists($log_dir)) {
        $filesystem->delete($log_dir, true);
    }
};

/**
 * Run all per-site cleanup while the target blog is current.
 */
$seopulse_cleanup_site = static function () use (
    $seopulse_wants_data_removal,
    $seopulse_options_to_delete,
    $seopulse_post_meta_keys,
    $seopulse_term_meta_keys,
    $seopulse_cron_hooks,
    $seopulse_table_suffixes,
    $seopulse_delete_transients,
    $seopulse_flush_object_cache,
    $seopulse_delete_uploads,
): void {
    global $wpdb;

    // Always: stop scheduled work owned by the CORE.
    foreach ($seopulse_cron_hooks as $hook) {
        wp_unschedule_hook($hook);
    }

    // Opt-in only: permanent removal of the user's data.
    if ($seopulse_wants_data_removal()) {
        foreach ($seopulse_options_to_delete as $option_name) {
            delete_option($option_name);
        }

        foreach ($seopulse_post_meta_keys as $meta_key) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_key
            $wpdb->delete($wpdb->postmeta, ['meta_key' => $meta_key], ['%s']);
        }

        // Focus keywords can be localized as _seopulse_focus_keywords_{language}; so can their index rows.
        foreach (['_seopulse_focus_keywords_', '_seopulse_kw_idx_', '_seopulse_kw_main_'] as $seopulse_localized_prefix) {
            $localized_key_pattern = $wpdb->esc_like($seopulse_localized_prefix) . '%';
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_key
            $wpdb->query(
                $wpdb->prepare(
                    "DELETE FROM {$wpdb->postmeta} WHERE meta_key LIKE %s",
                    $localized_key_pattern,
                ),
            );
        }

        // ADM-01: capabilities granted to roles through the role manager.
        foreach (wp_roles()->role_objects as $seopulse_role) {
            foreach (['redirects', 'sitemap', 'metaseo', 'analytics', 'settings'] as $seopulse_area) {
                $seopulse_role->remove_cap('seopulse_manage_' . $seopulse_area);
            }
        }

        foreach ($seopulse_term_meta_keys as $meta_key) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $wpdb->delete($wpdb->termmeta, ['meta_key' => $meta_key], ['%s']);
        }

        foreach ($seopulse_table_suffixes as $suffix) {
            $table = $wpdb->prefix . $suffix;
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
            $wpdb->query("DROP TABLE IF EXISTS `{$table}`");
        }
    }

    // Always: caches, transients and generated files are re-creatable.
    $seopulse_flush_object_cache();
    $seopulse_delete_transients();
    $seopulse_delete_uploads();

    // Remove sitemap and robots rewrite rules left in the shared rewrite_rules option.
    flush_rewrite_rules(false);
};

// Capture the network-wide user-meta decision BEFORE per-site cleanup deletes the flag.
$seopulse_user_meta_removal_requested = $seopulse_wants_data_removal();

// ── Per-site cleanup, including every site in a multisite network ──────────
if (is_multisite()) {
    $limit = 100;
    $offset = 0;

    do {
        $site_ids = get_sites([
            'fields'  => 'ids',
            'number'  => $limit,
            'offset'  => $offset,
            'orderby' => 'id',
            'order'   => 'ASC',
        ]);

        foreach ((array) $site_ids as $site_id) {
            $switched = switch_to_blog((int) $site_id);

            if (!$switched) {
                continue;
            }

            try {
                $seopulse_cleanup_site();
            } finally {
                restore_current_blog();
            }
        }

        $count = count((array) $site_ids);
        $offset += $count;
    } while ($count === $limit);
} else {
    $seopulse_cleanup_site();
}

// User meta is stored in the network-wide usermeta table, so delete it once.
// WordPress includes this file from within a function (delete_plugins()), so $wpdb
// is not a top-level global here and must be imported explicitly.
global $wpdb;

// Opt-in only. Option flags were deleted per site above, so the decision for
// network-wide user meta is taken from the constant or the main site's flag
// captured before any deletion.
if ($seopulse_user_meta_removal_requested) {
    foreach ($seopulse_user_meta_keys as $meta_key) {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $wpdb->delete($wpdb->usermeta, ['meta_key' => $meta_key], ['%s']);
    }
}

// ── Remove only the explicitly managed SEOPulse robots.txt block ──────────
$robots_file = ABSPATH . 'robots.txt';
$filesystem = $seopulse_get_filesystem();

if ($filesystem && $filesystem->exists($robots_file)) {
    $content = $filesystem->get_contents($robots_file);
    $begin_marker = '# BEGIN SEOPULSE MANAGED ROBOTS';
    $end_marker = '# END SEOPULSE MANAGED ROBOTS';

    if (is_string($content)) {
        $begin = strpos($content, $begin_marker);
        $end = strpos($content, $end_marker);

        if ($begin !== false && $end !== false && $end >= $begin) {
            $end += strlen($end_marker);
            $remaining = substr($content, 0, $begin) . substr($content, $end);

            if (trim($remaining) === '') {
                $filesystem->delete($robots_file);
            } else {
                // Preserve all user-owned content and whitespace outside our block.
                $filesystem->put_contents($robots_file, $remaining, FS_CHMOD_FILE);
            }
        }
    }
}
