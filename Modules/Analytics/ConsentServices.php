<?php

/**
 * Services listed to visitors by the consent banner
 *
 * @package SEOPulse\Modules\Analytics
 * @since 2.2.1
 */

declare(strict_types=1);

namespace SEOPulse\Modules\Analytics;

if (!defined('ABSPATH')) {
    exit();
}

/**
 * ConsentServices class
 *
 * Builds, from the settings, the list of services the banner actually gates. Cookie
 * names and lifetimes are the vendors' published defaults: a site that changes them,
 * or adds tags inside its GTM container, adjusts the list with the "Other services"
 * setting or the `seopulse_consent_services` filter.
 */
class ConsentServices
{
    /**
     * Services the banner loads with the current settings.
     *
     * @param array<string, mixed> $settings
     * @return list<array{name: string, company: string, categories: list<string>, purpose: string, cookies: string, transfer: string}>
     */
    public static function all(array $settings): array
    {
        $outside = __('Data may be transferred outside the European Union, in particular to the United States.', 'seopulse');
        $gtm = !empty($settings['gtm_enabled'])
            && AnalyticsTracking::normalizeGtmId((string) ($settings['gtm_id'] ?? '')) !== '';
        $services = [];

        if ($gtm) {
            $services[] = [
                'name' => 'Google Tag Manager',
                'company' => 'Google Ireland Limited',
                'categories' => ['statistics', 'marketing'],
                'purpose' => __('Loads the measurement and advertising tags configured by the site owner.', 'seopulse'),
                'cookies' => __('Depends on the tags of the container. Google Analytics: _ga, _ga_* (up to 2 years). Google Ads: _gcl_* (90 days).', 'seopulse'),
                'transfer' => $outside,
            ];
        } elseif (
            !empty($settings['ga4_enabled'])
            && AnalyticsTracking::normalizeGa4Id((string) ($settings['ga4_id'] ?? '')) !== ''
        ) {
            $services[] = [
                'name' => 'Google Analytics 4',
                'company' => 'Google Ireland Limited',
                'categories' => ['statistics'],
                'purpose' => __('Audience measurement: pages viewed and interactions, linked to an identifier of your browser.', 'seopulse'),
                'cookies' => __('_ga, _ga_* (up to 2 years).', 'seopulse'),
                'transfer' => $outside,
            ];
        }

        if (!empty($settings['matomo_enabled']) && !empty($settings['matomo_url']) && !empty($settings['matomo_site_id'])) {
            $services[] = [
                'name' => 'Matomo',
                'company' => (string) wp_parse_url((string) $settings['matomo_url'], PHP_URL_HOST),
                'categories' => ['statistics'],
                'purpose' => __('Audience measurement: pages viewed and interactions, linked to an identifier of your browser.', 'seopulse'),
                'cookies' => __('_pk_id (13 months), _pk_ses (30 minutes).', 'seopulse'),
                'transfer' => __('The data goes to the server above.', 'seopulse'),
            ];
        }

        if (!empty($settings['clarity_enabled']) && !empty($settings['clarity_id'])) {
            $services[] = [
                'name' => 'Microsoft Clarity',
                'company' => 'Microsoft',
                'categories' => ['statistics'],
                'purpose' => __('Records how pages are used (clicks, scrolling, replay of visits) and draws heatmaps.', 'seopulse'),
                'cookies' => __('_clck, _clsk, and cookies set by Microsoft on its own domains (CLID, MUID).', 'seopulse'),
                'transfer' => $outside,
            ];
        }

        if (!empty($settings['enabled']) && !empty($settings['block_embeds'])) {
            $services[] = [
                // Stable across languages, for the consent version.
                'key' => 'embedded_content',
                'name' => __('Embedded content (videos, maps, social posts)', 'seopulse'),
                'company' => 'Google, Vimeo, Dailymotion, Spotify, SoundCloud, X, TikTok, Meta',
                'categories' => ['marketing'],
                'purpose' => __('Displays content from other sites on the pages that contain some. These sites can then set their own trackers.', 'seopulse'),
                'cookies' => __('Set by each service on its own domains.', 'seopulse'),
                'transfer' => $outside,
                // Depends on the pages: announced by its own sentence, not among the recipients.
                'first_level' => false,
            ];
        }

        /**
         * Filters the services listed in the cookie preferences window.
         *
         * @since 2.2.1
         *
         * @param array $services List of services (name, company, categories, purpose, cookies, transfer).
         * @param array $settings Analytics settings.
         */
        $filtered = apply_filters('seopulse_consent_services', $services, $settings);

        return is_array($filtered) ? array_values(array_filter($filtered, 'is_array')) : $services;
    }

    /**
     * Version of what the visitor agreed to. It changes with the services, their recipients,
     * the purposes, the owner's description and the listed services: the banner then asks again.
     * Built from stored values only, so that it is the same in every language.
     *
     * @param array<string, mixed> $settings
     */
    public static function version(array $settings): string
    {
        $settings = self::untranslated($settings);
        $services = array_map(
            static fn(array $service): array => [
                (string) ($service['key'] ?? $service['name'] ?? ''),
                (string) ($service['company'] ?? ''),
                (array) ($service['categories'] ?? []),
            ],
            self::all($settings),
        );

        $version = substr(sha1((string) wp_json_encode([
            $services,
            self::categories($settings),
            self::extraLines($settings),
            trim((string) ($settings['banner_description'] ?? '')),
        ])), 0, 12);

        /**
         * Filters the consent version. Changing it asks every visitor to choose again.
         *
         * @since 2.2.1
         *
         * @param string $version  Up to 20 characters: letters, digits, dot, dash, underscore.
         * @param array  $settings Analytics settings.
         */
        $filtered = apply_filters('seopulse_consent_version', $version, $settings);

        return is_string($filtered) && preg_match('/^[0-9A-Za-z._-]{1,20}$/', $filtered) === 1
            ? $filtered
            : $version;
    }

    /**
     * Names of the cookies deleted when a purpose is refused. A trailing "*" matches a prefix.
     *
     * @param array<string, mixed> $settings
     * @return array<string, list<string>>
     */
    public static function cookiePatterns(array $settings): array
    {
        $patterns = [
            'statistics' => ['_ga', '_ga_*', '_gid', '_gat', '_gat_*', '_pk_*', '_clck', '_clsk', 'CLARITY*', '_hj*'],
            'marketing' => ['_gcl_*', '_gac_*', '_fbp', '_fbc'],
            'preferences' => [],
        ];

        /**
         * Filters the cookies deleted when a purpose is refused or withdrawn.
         *
         * @since 2.2.1
         *
         * @param array $patterns Cookie names by category; a trailing "*" matches a prefix.
         * @param array $settings Analytics settings.
         */
        $filtered = apply_filters('seopulse_consent_cookies', $patterns, $settings);

        return is_array($filtered) ? $filtered : $patterns;
    }

    /**
     * With WPML or Polylang, the texts read from the option are those of the current language. The version
     * must not depend on it (a visitor who changes language would be asked again): the stored texts count.
     *
     * @param array<string, mixed> $settings
     * @return array<string, mixed>
     */
    private static function untranslated(array $settings): array
    {
        global $wpdb;

        if ((!function_exists('pll_current_language') && !defined('ICL_SITEPRESS_VERSION')) || !is_object($wpdb)) {
            return $settings;
        }

        // Read from the table: get_option() is what the translation plugins filter.
        $stored = maybe_unserialize($wpdb->get_var(
            $wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", ConsentManager::OPTION_KEY),
        ));

        foreach (['banner_description', 'consent_extra_services'] as $key) {
            if (is_array($stored) && array_key_exists($key, $stored)) {
                $settings[$key] = $stored[$key];
            }
        }

        return $settings;
    }

    /**
     * Lines typed by the site owner, one service per line.
     *
     * @param array<string, mixed> $settings
     * @return list<string>
     */
    public static function extraLines(array $settings): array
    {
        $lines = preg_split('/\R/', (string) ($settings['consent_extra_services'] ?? '')) ?: [];

        return array_values(array_filter(array_map('trim', $lines), 'strlen'));
    }

    /**
     * Companies to name on the first level of the banner.
     *
     * @param array<string, mixed> $settings
     * @return list<string>
     */
    public static function companies(array $settings): array
    {
        $companies = array_map(
            static fn(array $service): string => ($service['first_level'] ?? true) ? (string) ($service['company'] ?? '') : '',
            self::all($settings),
        );

        return array_values(array_unique(array_filter($companies, 'strlen')));
    }

    /**
     * Categories that something on the site is waiting for.
     *
     * @param array<string, mixed> $settings
     * @return list<string>
     */
    public static function categories(array $settings): array
    {
        $categories = [];

        foreach (self::all($settings) as $service) {
            if (!($service['first_level'] ?? true)) {
                continue;
            }

            $categories = array_merge($categories, (array) ($service['categories'] ?? []));
        }

        if (!empty($settings['custom_head_code']) || !empty($settings['custom_footer_code'])) {
            $categories[] = 'statistics';
        }

        if (!empty($settings['custom_marketing_head_code']) || !empty($settings['custom_marketing_footer_code'])) {
            $categories[] = 'marketing';
        }

        return array_values(array_unique($categories));
    }

    /**
     * Default first-level text, naming the purposes actually in use.
     *
     * @param array<string, mixed> $settings
     */
    public static function defaultDescription(array $settings): string
    {
        $categories = self::categories($settings);
        $statistics = in_array('statistics', $categories, true);
        $marketing = in_array('marketing', $categories, true);

        if ($statistics && $marketing) {
            return __('With your agreement, we use cookies and other trackers to measure how this site is used and for advertising. You can accept, refuse or choose by purpose.', 'seopulse');
        }

        if ($statistics) {
            return __('With your agreement, we use cookies and other trackers to measure how this site is used. You can accept or refuse.', 'seopulse');
        }

        if ($marketing) {
            return __('With your agreement, we use cookies and other trackers for advertising. You can accept or refuse.', 'seopulse');
        }

        return __('With your agreement, we use cookies and other trackers. You can accept, refuse or choose by purpose.', 'seopulse');
    }
}
