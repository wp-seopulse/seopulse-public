<?php

/**
 * Rules applied to every write of the Analytics settings
 *
 * @package SEOPulse\Core
 * @since 2.2.1
 */

declare(strict_types=1);

namespace SEOPulse\Core;

if (!defined('ABSPATH')) {
    exit();
}

use SEOPulse\Core\Constants\Options;
use SEOPulse\Core\Contracts\ExecuteHooks;

/**
 * AnalyticsSettingsGuard class
 *
 * The settings screen, the setup wizard, the configuration imports, the SEOPress
 * migration and WP-CLI all write the same option. The three rules below are applied
 * on the option itself, so none of them can skip one:
 *
 * - custom code can only be changed by a user who has the `unfiltered_html` capability;
 * - the GTM container ID and the Matomo address, which also decide what JavaScript runs on
 *   the site, can only be changed by an administrator (`manage_options`, filterable);
 * - turning a tracker on turns the consent banner on, unless the site owner has declared
 *   that another plugin collects consent, or that no consent is needed.
 *
 * Lives in Core so that it stays active when the Analytics module is turned off.
 */
final class AnalyticsSettingsGuard implements ExecuteHooks
{
    /** Who collects the visitor's consent. An empty string means "not decided yet". */
    public const MODES = ['seopulse', 'external', 'none'];

    /** Settings holding JavaScript that is printed on the front end. */
    public const CODE_KEYS = [
        'custom_head_code',
        'custom_footer_code',
        'custom_marketing_head_code',
        'custom_marketing_footer_code',
    ];

    /** Settings that choose whose JavaScript is loaded on the front end. */
    public const SOURCE_KEYS = ['gtm_id', 'matomo_url'];

    /** Pre-2.0 names that ConsentManager still reads when the new key is absent. */
    private const LEGACY_CODE_KEYS = [
        'ga4_custom_head_code' => 'custom_head_code',
        'ga4_custom_footer_code' => 'custom_footer_code',
    ];

    public function hooks(): void
    {
        add_filter('pre_update_option_' . Options::ANALYTICS, [self::class, 'filter'], 10, 2);
    }

    /**
     * Apply the rules to a value about to be stored. Safe to apply twice.
     *
     * @param mixed $value New option value.
     * @param mixed $old   Stored option value.
     * @return mixed
     */
    public static function filter($value, $old = [])
    {
        if (!is_array($value)) {
            return $value;
        }

        $old = is_array($old) ? $old : [];

        // Without a logged-in user (WP-CLI without --user, cron) there is nobody to restrict.
        if (is_user_logged_in()) {
            if (!current_user_can('unfiltered_html')) {
                $value = self::keepStored(self::renameLegacyKeys($value), self::renameLegacyKeys($old), self::CODE_KEYS);
            }
            if (!self::canEditSources()) {
                $value = self::keepStored($value, $old, self::SOURCE_KEYS);
            }
        }

        return self::applyConsentMode($value, $old);
    }

    /**
     * Whether the current user may change the GTM container ID and the Matomo address.
     */
    public static function canEditSources(): bool
    {
        /**
         * Filters the capability needed to change the GTM container ID and the Matomo address.
         *
         * A multisite network open to the public can ask for more than the site administrator,
         * for example `manage_network_options`.
         *
         * @since 2.2.1
         *
         * @param string $capability Default `manage_options`.
         */
        $capability = apply_filters('seopulse_tracker_id_capability', 'manage_options');

        return current_user_can(is_string($capability) && $capability !== '' ? $capability : 'manage_options');
    }

    /**
     * Who collects consent, given the stored settings. A banner turned on before 2.2.1,
     * when the choice did not exist, counts as "seopulse".
     *
     * @param array<string, mixed> $settings
     */
    public static function consentMode(array $settings): string
    {
        $mode = (string) ($settings['consent_manager'] ?? '');

        if (in_array($mode, self::MODES, true)) {
            return $mode;
        }

        return !empty($settings['enabled']) ? 'seopulse' : '';
    }

    /**
     * Trackers that the settings would load.
     *
     * @param array<string, mixed> $settings
     * @return list<string>
     */
    public static function activeTrackers(array $settings): array
    {
        $required = [
            'gtm' => ['gtm_enabled', 'gtm_id'],
            'ga4' => ['ga4_enabled', 'ga4_id'],
            'matomo' => ['matomo_enabled', 'matomo_url', 'matomo_site_id'],
            'clarity' => ['clarity_enabled', 'clarity_id'],
        ];

        $active = [];

        foreach ($required as $tracker => $keys) {
            foreach ($keys as $key) {
                if (empty($settings[ $key ])) {
                    continue 2;
                }
            }
            $active[] = $tracker;
        }

        return $active;
    }

    /**
     * Whether something is loaded for every visitor without anyone having said who
     * collects consent. This is the state the persistent admin notice reports.
     *
     * @param array<string, mixed> $settings
     */
    public static function needsDecision(array $settings): bool
    {
        if (self::consentMode($settings) !== '') {
            return false;
        }

        if (self::activeTrackers($settings) !== []) {
            return true;
        }

        foreach (self::CODE_KEYS as $key) {
            if (trim((string) ($settings[ $key ] ?? '')) !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * Keep the consent mode and the banner switch coherent.
     *
     * @param array<string, mixed> $value
     * @param array<string, mixed> $old
     * @return array<string, mixed>
     */
    private static function applyConsentMode(array $value, array $old): array
    {
        $oldMode = self::consentMode($old);
        $declared = (string) ($value['consent_manager'] ?? '');
        $mode = in_array($declared, self::MODES, true) ? $declared : $oldMode;
        $added = array_diff(self::activeTrackers($value), self::activeTrackers($old)) !== [];

        if ($mode === '' && (!empty($value['enabled']) || $added)) {
            $mode = 'seopulse';
        }

        // "No consent needed" was said about the trackers of that moment, not about new ones.
        if ($mode === 'none' && $oldMode === 'none' && $added) {
            $mode = 'seopulse';
        }

        // Undecided site with nothing new: left as it is, the admin notice asks for the choice.
        if ($mode === '') {
            return $value;
        }

        $value['consent_manager'] = $mode;
        $value['enabled'] = $mode === 'seopulse';

        // Turning the banner on turns the proof of consent on; it can be switched off afterwards.
        if ($value['enabled'] && empty($old['enabled'])) {
            $value['log_consents'] = true;
        }

        return $value;
    }

    /**
     * Put the stored values back over the submitted ones.
     *
     * @param array<string, mixed> $value
     * @param array<string, mixed> $old
     * @param list<string>         $keys
     * @return array<string, mixed>
     */
    private static function keepStored(array $value, array $old, array $keys): array
    {
        foreach ($keys as $key) {
            if (array_key_exists($key, $old)) {
                $value[ $key ] = $old[ $key ];
            } else {
                unset($value[ $key ]);
            }
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $settings
     * @return array<string, mixed>
     */
    private static function renameLegacyKeys(array $settings): array
    {
        foreach (self::LEGACY_CODE_KEYS as $legacy => $key) {
            if (!array_key_exists($legacy, $settings)) {
                continue;
            }
            if (!array_key_exists($key, $settings)) {
                $settings[ $key ] = $settings[ $legacy ];
            }
            unset($settings[ $legacy ]);
        }

        return $settings;
    }
}
