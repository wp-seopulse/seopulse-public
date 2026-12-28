<?php

/**
 * Suggested text for the site's privacy policy
 *
 * @package SEOPulse\Modules\Analytics
 * @since 2.2.1
 */

declare(strict_types=1);

namespace SEOPulse\Modules\Analytics;

if (!defined('ABSPATH')) {
    exit();
}

use SEOPulse\Core\Contracts\ExecuteHooksAdmin;

/**
 * Shown in Settings > Privacy > Policy guide: what the current settings load, for the site owner
 * to adapt.
 */
final class PrivacyPolicyContent implements ExecuteHooksAdmin
{
    public function hooks(): void
    {
        add_action('admin_init', [self::class, 'register']);
    }

    public static function register(): void
    {
        if (!function_exists('wp_add_privacy_policy_content')) {
            return;
        }

        $content = self::content((new ConsentManager())->getSettings());

        if ($content !== '') {
            wp_add_privacy_policy_content('SEOPulse', wp_kses_post($content));
        }
    }

    /**
     * @param array<string, mixed> $settings Analytics settings.
     * @return string HTML, empty when SEOPulse loads nothing and records nothing.
     */
    public static function content(array $settings): string
    {
        $services = ConsentServices::all($settings);
        $banner = !empty($settings['enabled']);
        $log = $banner && !empty($settings['log_consents']);

        if ($services === [] && !$banner) {
            return '';
        }

        $html = '<p class="privacy-policy-tutorial">' . esc_html__('Adapt this text to your site and have it checked. It only covers what SEOPulse knows about: add the tags of your Google Tag Manager container and the services of your custom code.', 'seopulse') . '</p>';

        if ($banner) {
            $html .= '<p>' . esc_html(sprintf(
                /* translators: 1: cookie name, 2: number of days */
                __('Trackers for statistics and advertising are only loaded after you agree. Your choice is kept in the "%1$s" cookie for %2$d days. You can change or withdraw it at any time with the cookie button shown on the pages.', 'seopulse'),
                (string) ($settings['cookie_name'] ?? 'seopulse_consent'),
                (int) ($settings['cookie_expiry'] ?? 180),
            )) . '</p>';
        }

        if ($services !== []) {
            $items = '';

            foreach ($services as $service) {
                $items .= '<li><strong>' . esc_html((string) ($service['name'] ?? '')) . '</strong> (' . esc_html((string) ($service['company'] ?? '')) . '): '
                    . esc_html(trim((string) ($service['purpose'] ?? ''))) . ' '
                    . esc_html(sprintf(
                        /* translators: %s: cookie names and lifetimes */
                        __('Cookies: %s', 'seopulse'),
                        (string) ($service['cookies'] ?? ''),
                    )) . ' '
                    . esc_html((string) ($service['transfer'] ?? ''))
                    . '</li>';
            }

            $html .= '<p>' . esc_html__('Services used on this site:', 'seopulse') . '</p><ul>' . $items . '</ul>';
        }

        if ($log) {
            $html .= '<p>' . esc_html(sprintf(
                /* translators: %d: number of days */
                __('To be able to prove your choice, we record it with a random identifier, the categories accepted, the date and the version of the banner shown, without your IP address. This record is kept for %d days.', 'seopulse'),
                ConsentLog::retentionDays($settings),
            )) . '</p>';
        }

        return $html;
    }
}
