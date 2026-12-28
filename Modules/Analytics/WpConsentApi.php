<?php

/**
 * WP Consent API: cohabitation with consent plugins
 *
 * @package SEOPulse\Modules\Analytics
 * @since 2.2.1
 */

declare(strict_types=1);

namespace SEOPulse\Modules\Analytics;

if (!defined('ABSPATH')) {
    exit();
}

use SEOPulse\Core\AnalyticsSettingsGuard;
use SEOPulse\Core\Constants\Options;
use SEOPulse\Core\Contracts\ExecuteHooks;
use SEOPulse\Core\Module\ModuleManager;

/**
 * Two directions, both only when the "WP Consent API" plugin is active:
 * - SEOPulse banner: the visitor's choice is passed on to the other plugins;
 * - another consent plugin: SEOPulse waits for its consent before loading its tags.
 */
final class WpConsentApi implements ExecuteHooks
{
    /** Consent plugins recognized by their folder, to warn about two banners and to find their declaration. */
    private const CONSENT_PLUGINS = [
        'complianz-gdpr' => 'Complianz',
        'complianz-gdpr-premium' => 'Complianz',
        'cookie-law-info' => 'CookieYes',
        'cookiebot' => 'Cookiebot',
        'axeptio-sdk-integration' => 'Axeptio',
        'real-cookie-banner' => 'Real Cookie Banner',
        'real-cookie-banner-pro' => 'Real Cookie Banner',
        'cookie-notice' => 'Cookie Notice',
        'gdpr-cookie-compliance' => 'GDPR Cookie Compliance',
        'iubenda-cookie-law-solution' => 'iubenda',
        'borlabs-cookie' => 'Borlabs Cookie',
    ];

    public function hooks(): void
    {
        add_filter('wp_consent_api_registered_' . SEOPULSE_PLUGIN_BASENAME, '__return_true');
        // Priority 5: a consent plugin that sets its own type (at 10) keeps the last word.
        add_filter('wp_get_consent_type', [self::class, 'consentType'], 5);
        add_filter('wp_consent_api_cookie_expiration', [self::class, 'cookieExpiry'], 5);
    }

    /** Whether the WP Consent API plugin is active. */
    public static function available(): bool
    {
        return function_exists('wp_has_consent') && function_exists('wp_get_consent_type');
    }

    /**
     * @param mixed $type
     * @return mixed "optin" while the SEOPulse banner is on.
     */
    public static function consentType($type)
    {
        return empty($type) && self::bannerIsOn() ? 'optin' : $type;
    }

    /**
     * @param mixed $days
     * @return mixed The other plugins keep the choice as long as SEOPulse does.
     */
    public static function cookieExpiry($days)
    {
        if (!self::bannerIsOn()) {
            return $days;
        }

        $stored = (array) get_option(Options::ANALYTICS, []);

        return (int) ($stored['cookie_expiry'] ?? 0) ?: 180;
    }

    /**
     * Active consent plugins that SEOPulse knows.
     *
     * @return array<string, string> Plugin basename => name.
     */
    public static function consentPlugins(): array
    {
        $active = (array) get_option('active_plugins', []);

        if (function_exists('is_multisite') && is_multisite()) {
            $active = array_merge($active, array_keys((array) get_site_option('active_sitewide_plugins', [])));
        }

        $found = [];

        foreach ($active as $basename) {
            $folder = strtok((string) $basename, '/');

            if (isset(self::CONSENT_PLUGINS[$folder])) {
                $found[(string) $basename] = self::CONSENT_PLUGINS[$folder];
            }
        }

        return $found;
    }

    /**
     * Whether SEOPulse waits for the consent plugin: consent is collected elsewhere, the API is there
     * and a consent plugin says it uses it (a consent type, or its registration).
     *
     * Without that declaration the API answers "yes" to everything, so the tags are printed as before
     * and the consent plugin has to block them.
     *
     * @param array<string, mixed> $settings
     */
    public static function gates(array $settings): bool
    {
        if (AnalyticsSettingsGuard::consentMode($settings) !== 'external' || !self::available()) {
            return false;
        }

        $declared = (string) wp_get_consent_type() !== '';

        foreach (array_keys(self::consentPlugins()) as $basename) {
            $declared = $declared || (bool) apply_filters('wp_consent_api_registered_' . $basename, false);
        }

        /**
         * Filters whether SEOPulse waits for the WP Consent API before loading its tags.
         *
         * Return true for a consent script, added without a plugin, that only sets the consent type
         * in the browser.
         *
         * @since 2.2.1
         *
         * @param bool  $declared A consent plugin declares itself.
         * @param array $settings Analytics settings.
         */
        return (bool) apply_filters('seopulse_wait_for_wp_consent', $declared, $settings);
    }

    /**
     * What the settings screens say about the other consent plugins.
     *
     * @param array<string, mixed> $settings
     * @return array{available: bool, waits: bool, plugins: string}
     */
    public static function status(array $settings): array
    {
        return [
            'available' => self::available(),
            // As if "another consent plugin" was chosen: the screen shows it before saving.
            'waits' => self::gates(['consent_manager' => 'external'] + $settings),
            'plugins' => implode(', ', array_unique(self::consentPlugins())),
        ];
    }

    private static function bannerIsOn(): bool
    {
        $settings = (array) get_option(Options::ANALYTICS, []);

        return !empty($settings['enabled']) && ModuleManager::instance()->isModuleEnabled('analytics');
    }
}
