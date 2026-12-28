<?php

/**
 * Plugin-level preferences exposed in Tools > Preferences.
 *
 * - Data removal on uninstall (opt-in; the SEOPULSE_REMOVE_DATA constant wins).
 * - How SEOPulse behaves when another SEO plugin is active (defer | force).
 * - The language of the readability tests when no multilingual plugin sets one.
 *
 * Kept apart from the module settings so "Reset all settings" does not change
 * a deliberate choice about uninstall behaviour.
 *
 * @package SEOPulse\Core\Settings
 * @since 1.9.5
 */

declare(strict_types=1);

namespace SEOPulse\Core\Settings;

use SEOPulse\Core\Compat\ConflictGuard;
use SEOPulse\Core\Http\ClientIp;
use SEOPulse\Modules\Content\ReadabilityLanguage;

if (!defined('ABSPATH')) {
    exit();
}

final class Preferences
{
    public const DELETE_DATA_OPTION = 'seopulse_delete_data_on_uninstall';

    /** SEO-02: create a 301 when the address of published content changes (on by default). */
    public const AUTO_REDIRECT_SLUG_OPTION = 'seopulse_auto_redirect_slug';

    /** SEO-06: 301 from attachment pages to the parent post or the file (off until the owner enables it). */
    public const ATTACHMENT_REDIRECT_OPTION = 'seopulse_redirect_attachment_pages';

    /** 2.1.1: attachment pages always go to the file, never to the parent post (off by default). */
    public const ATTACHMENT_FILE_REDIRECT_OPTION = 'seopulse_redirect_attachment_to_file';

    /**
     * Current preferences, with what the interface needs to explain them.
     *
     * @return array{
     *     delete_data_on_uninstall: bool,
     *     delete_data_locked: bool,
     *     conflict_mode: string,
     *     conflict_mode_overridden: bool,
     *     detected_plugins: list<string>,
     *     readability_language: string,
     *     readability_languages: list<array{value: string, label: string}>,
     *     trusted_proxies: string,
     *     trusted_proxies_warning: bool
     * }
     */
    public static function get(): array
    {
        $locked = defined('SEOPULSE_REMOVE_DATA');
        $stored = self::storedConflictMode();

        return [
            // What uninstall.php will actually do.
            'delete_data_on_uninstall' => $locked
                ? (bool) SEOPULSE_REMOVE_DATA
                : (bool) get_option(self::DELETE_DATA_OPTION, false),
            'delete_data_locked' => $locked,
            'auto_redirect_slug_change' => (bool) get_option(self::AUTO_REDIRECT_SLUG_OPTION, true),
            'redirect_attachment_pages' => (bool) get_option(self::ATTACHMENT_REDIRECT_OPTION, false),
            'redirect_attachment_to_file' => (bool) get_option(self::ATTACHMENT_FILE_REDIRECT_OPTION, false),
            'conflict_mode' => $stored,
            // A filter changed the behaviour the stored value asks for.
            'conflict_mode_overridden' => ConflictGuard::mode() !== $stored,
            'detected_plugins' => array_values(ConflictGuard::detected()),
            // '' = automatic: the language Polylang/WPML gives to the content, else the site locale.
            'readability_language' => ReadabilityLanguage::manual(),
            'readability_languages' => array_map(
                static fn(string $code, string $label): array => ['value' => $code, 'label' => $label],
                array_keys(ReadabilityLanguage::choices()),
                array_values(ReadabilityLanguage::choices()),
            ),
            // One entry per line: exact IP addresses or CIDR ranges of the reverse proxies / CDN in front of the site.
            'trusted_proxies' => implode("\n", (array) get_option(ClientIp::OPTION, [])),
            // A forwarded address header arrives although no proxy is declared.
            'trusted_proxies_warning' => ClientIp::proxyHeaderWithoutDeclaration(),
        ];
    }

    /**
     * Saves the keys present in $changes; invalid values are ignored.
     *
     * @param array<string,mixed> $changes
     * @return array<string,mixed> The preferences after saving.
     */
    public static function update(array $changes): array
    {
        if (array_key_exists('delete_data_on_uninstall', $changes) && !defined('SEOPULSE_REMOVE_DATA')) {
            $enabled = filter_var(
                $changes['delete_data_on_uninstall'],
                FILTER_VALIDATE_BOOLEAN,
                FILTER_NULL_ON_FAILURE,
            );

            if (null !== $enabled) {
                // Not autoloaded: only read when the plugin is deleted.
                update_option(self::DELETE_DATA_OPTION, $enabled, false);
            }
        }

        if (array_key_exists('auto_redirect_slug_change', $changes)) {
            $enabled = filter_var(
                $changes['auto_redirect_slug_change'],
                FILTER_VALIDATE_BOOLEAN,
                FILTER_NULL_ON_FAILURE,
            );

            if (null !== $enabled) {
                // Autoloaded: read whenever published content is saved.
                update_option(self::AUTO_REDIRECT_SLUG_OPTION, $enabled, true);
            }
        }

        if (array_key_exists('redirect_attachment_pages', $changes)) {
            $enabled = filter_var(
                $changes['redirect_attachment_pages'],
                FILTER_VALIDATE_BOOLEAN,
                FILTER_NULL_ON_FAILURE,
            );

            if (null !== $enabled) {
                // Autoloaded: read on every front request that lands on an attachment page.
                update_option(self::ATTACHMENT_REDIRECT_OPTION, $enabled, true);
            }
        }

        if (array_key_exists('redirect_attachment_to_file', $changes)) {
            $enabled = filter_var(
                $changes['redirect_attachment_to_file'],
                FILTER_VALIDATE_BOOLEAN,
                FILTER_NULL_ON_FAILURE,
            );

            if (null !== $enabled) {
                // Autoloaded: read with the attachment page redirect.
                update_option(self::ATTACHMENT_FILE_REDIRECT_OPTION, $enabled, true);
            }
        }

        if (
            array_key_exists('conflict_mode', $changes) &&
            in_array($changes['conflict_mode'], [ConflictGuard::MODE_DEFER, ConflictGuard::MODE_FORCE], true)
        ) {
            // Autoloaded: read on every front request while another SEO plugin is active.
            update_option(ConflictGuard::MODE_OPTION, $changes['conflict_mode'], true);
        }

        if (array_key_exists('readability_language', $changes) && is_string($changes['readability_language'])) {
            $before = ReadabilityLanguage::manual();

            if (
                ReadabilityLanguage::saveManual($changes['readability_language']) &&
                ReadabilityLanguage::manual() !== $before
            ) {
                // The analyses already made used the other language: they are made again when a content is next opened.
                $cache = function_exists('SEOPulse\\seopulse_get_service')
                    ? \SEOPulse\seopulse_get_service('CacheManager')
                    : null;

                if ($cache instanceof \SEOPulse\Services\CacheManager) {
                    $cache->clear_all();
                }
            }
        }

        if (array_key_exists('trusted_proxies', $changes) && is_string($changes['trusted_proxies'])) {
            ClientIp::save($changes['trusted_proxies']);
        }

        return self::get();
    }

    private static function storedConflictMode(): string
    {
        return ConflictGuard::MODE_FORCE === get_option(ConflictGuard::MODE_OPTION, ConflictGuard::MODE_DEFER)
            ? ConflictGuard::MODE_FORCE
            : ConflictGuard::MODE_DEFER;
    }
}
