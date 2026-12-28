<?php

/**
 * Consent log: proof of the choices made in the cookie banner.
 *
 * Privacy by design: no IP address, no user agent, no user id. A row holds a
 * random pseudonymous id generated in the visitor's browser, the three
 * optional categories, a hash of the banner wording and a UTC date. The
 * server derives the action from the categories and never trusts the client.
 * Rows older than the retention period are purged.
 *
 * @package SEOPulse\Modules\Analytics
 * @since 1.9.5
 */

declare(strict_types=1);

namespace SEOPulse\Modules\Analytics;

if (!defined('ABSPATH')) {
    exit();
}

/** Storage and validation of consent proofs. */
final class ConsentLog
{
    public const TABLE_SUFFIX = 'seopulse_consent_log';

    public const DEFAULT_RETENTION_DAYS = 395;

    /** Maximum accepted writes per minute and per visitor address. */
    public const RATE_LIMIT = 20;

    public static function tableName(): string
    {
        global $wpdb;

        return $wpdb->prefix . self::TABLE_SUFFIX;
    }

    /** Creates the table (dbDelta, idempotent). */
    public static function createTable(): void
    {
        global $wpdb;

        $table = self::tableName();
        $charset_collate = $wpdb->get_charset_collate();

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        dbDelta("CREATE TABLE {$table} (
            id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            consent_id char(32) NOT NULL,
            action varchar(12) NOT NULL,
            statistics tinyint(1) NOT NULL DEFAULT 0,
            marketing tinyint(1) NOT NULL DEFAULT 0,
            preferences tinyint(1) NOT NULL DEFAULT 0,
            banner_version varchar(20) NOT NULL DEFAULT '',
            text_hash char(12) NOT NULL DEFAULT '',
            created_at datetime NOT NULL,
            PRIMARY KEY (id),
            KEY idx_consent_id (consent_id),
            KEY idx_created_at (created_at)
        ) {$charset_collate};");
    }

    /**
     * Validates and normalises a payload sent by the banner script.
     *
     * @param array<string,mixed> $payload
     * @return
     *     array{consent_id:string,action:string,statistics:int,marketing:int,preferences:int,banner_version:string}|null
     *     Null when invalid.
     */
    public static function normalize(array $payload): ?array
    {
        $id =
            isset($payload['consent_id']) && is_string($payload['consent_id'])
                ? strtolower($payload['consent_id'])
                : '';

        if (preg_match('/^[a-f0-9]{32}$/', $id) !== 1) {
            return null;
        }

        $categories = $payload['categories'] ?? null;

        if (!is_array($categories)) {
            return null;
        }

        $flags = [];

        foreach (['statistics', 'marketing', 'preferences'] as $name) {
            $flags[$name] = !empty($categories[$name]) ? 1 : 0;
        }

        $version = isset($payload['version']) && is_string($payload['version']) ? $payload['version'] : '';

        if (preg_match('/^[0-9A-Za-z._-]{1,20}$/', $version) !== 1) {
            $version = '';
        }

        return [
            'consent_id' => $id,
            'action' => self::actionFor($flags),
            'statistics' => $flags['statistics'],
            'marketing' => $flags['marketing'],
            'preferences' => $flags['preferences'],
            'banner_version' => $version,
        ];
    }

    /**
     * @param array<string,int> $flags
     */
    public static function actionFor(array $flags): string
    {
        $on = array_sum($flags);

        if ($on === 0) {
            return 'reject_all';
        }

        return $on === count($flags) ? 'accept_all' : 'custom';
    }

    /** Short fingerprint of the wording shown to the visitor (proves which text was displayed). */
    public static function textHash(array $settings): string
    {
        $parts = [];

        $items = [
            'banner_title',
            'banner_description',
            'btn_accept_all',
            'btn_reject_all',
            'btn_customize',
            'btn_save',
            'privacy_policy_url',
        ];
        foreach ($items as $key) {
            $parts[] = (string) ($settings[$key] ?? '');
        }

        return substr(sha1(implode("\n", $parts)), 0, 12);
    }

    /** Retention in days, bounded to 30..1095. */
    public static function retentionDays(array $settings): int
    {
        $days = (int) ($settings['log_retention_days'] ?? self::DEFAULT_RETENTION_DAYS);

        return max(30, min(1095, $days > 0 ? $days : self::DEFAULT_RETENTION_DAYS));
    }

    /**
     * Records one proof.
     *
     * @param array<string,mixed> $entry A result of normalize()
     * @param array<string,mixed> $settings Consent settings
     */
    public static function record(array $entry, array $settings): bool
    {
        global $wpdb;

        $entry['text_hash'] = self::textHash($settings);
        $entry['created_at'] = gmdate('Y-m-d H:i:s');

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $inserted = $wpdb->insert(self::tableName(), $entry, ['%s', '%s', '%d', '%d', '%d', '%s', '%s', '%s']);

        self::maybePurge(self::retentionDays($settings));

        return (bool) $inserted;
    }

    /** Purges expired rows at most once a day. */
    public static function maybePurge(int $days): void
    {
        if (get_transient('seopulse_consent_log_purged') !== false) {
            return;
        }

        set_transient('seopulse_consent_log_purged', 1, DAY_IN_SECONDS);
        self::purgeOlderThan($days);
    }

    public static function purgeOlderThan(int $days): int
    {
        global $wpdb;

        $table = self::tableName();
        $cutoff = gmdate('Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS);

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
        return (int) $wpdb->query($wpdb->prepare("DELETE FROM `{$table}` WHERE created_at < %s", $cutoff));
    }

    public static function purgeAll(): int
    {
        global $wpdb;

        $table = self::tableName();

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
        return (int) $wpdb->query("DELETE FROM `{$table}`");
    }

    public static function count(): int
    {
        global $wpdb;

        $table = self::tableName();

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
        return (int) $wpdb->get_var("SELECT COUNT(*) FROM `{$table}`");
    }

    /**
     * Most recent rows first.
     *
     * @return list<array<string,mixed>>
     */
    public static function recent(int $limit = 50, int $offset = 0): array
    {
        global $wpdb;

        $table = self::tableName();
        $limit = max(1, min(1000, $limit));

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names and fixed SQL fragments only; values go through prepare().
        $rows = $wpdb->get_results(
            $wpdb->prepare("SELECT * FROM `{$table}` ORDER BY id DESC LIMIT %d OFFSET %d", $limit, max(0, $offset)),
            ARRAY_A,
        );
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

        return is_array($rows) ? array_values($rows) : [];
    }

    /**
     * CSV of rows (UTF-8, header included). Cells are protected against spreadsheet formula injection.
     *
     * @param list<array<string,mixed>> $rows
     */
    public static function toCsv(array $rows): string
    {
        $columns = [
            'created_at',
            'consent_id',
            'action',
            'statistics',
            'marketing',
            'preferences',
            'banner_version',
            'text_hash',
        ];
        $lines = [implode(',', $columns)];

        foreach ($rows as $row) {
            $cells = [];

            foreach ($columns as $column) {
                $value = (string) ($row[$column] ?? '');

                if ($value !== '' && strpbrk($value[0], '=+-@') !== false) {
                    $value = "'" . $value;
                }

                $cells[] = '"' . str_replace('"', '""', $value) . '"';
            }

            $lines[] = implode(',', $cells);
        }

        return implode("\n", $lines) . "\n";
    }
}
