<?php

/**
 * Analytics & Cookie Consent module for SEOPulse
 *
 * Manages the GDPR-compliant cookie consent banner, script blocking,
 * and Google Consent Mode v2 integration.
 *
 * @package SEOPulse\Modules\Analytics
 * @since 1.0.0
 */

declare(strict_types=1);

namespace SEOPulse\Modules\Analytics;

if (!defined('ABSPATH')) {
    exit();
}

use SEOPulse\Core\AssetPath;
use SEOPulse\Core\Attributes\AsModule;
use SEOPulse\Core\Contracts\ExecuteHooksFrontend;
use SEOPulse\Core\Contracts\ModuleInterface;

/**
 * AnalyticsModule class
 *
 * Main module class that orchestrates tracking scripts (GTM, GA4)
 * and the consent banner on the frontend.
 * Blocks tracking scripts until explicit consent is given when consent mode is enabled.
 */
#[
    AsModule(
        key: 'analytics',
        label: 'Analytics & Cookies',
        description: 'GDPR-compliant cookie consent banner and tracking script management.',
        icon: 'dashicons-shield',
        namespace: 'SEOPulse\\Modules\\Analytics\\',
    ),
]
class AnalyticsModule implements ExecuteHooksFrontend, ModuleInterface
{
    /**
     * Consent manager instance
     *
     * @var ConsentManager
     */
    private ConsentManager $consentManager;

    /**
     * Consent banner renderer
     *
     * @var ConsentBanner
     */
    private ConsentBanner $consentBanner;

    /**
     * Tracking manager
     *
     * @var AnalyticsTracking
     */
    private AnalyticsTracking $tracking;

    /**
     * Constructor
     */
    public function __construct()
    {
        $this->consentManager = new ConsentManager();
        $this->consentBanner = new ConsentBanner();
        $this->tracking = new AnalyticsTracking();
    }

    /**
     * Register WordPress frontend hooks
     *
     * @return void
     */
    public function hooks(): void
    {
        $settings = $this->consentManager->getSettings();

        // Event outbound / download : script identical for all visitors
        // (cache compatible). Consent is checked at the click time, on the JS side.
        add_action('wp_enqueue_scripts', [$this->tracking, 'inject_event_tracking'], 24);

        // A link to the preferences for the footer or a page; empty when there is no banner.
        add_shortcode('seopulse_cookie_settings', [$this, 'cookieSettingsShortcode']);

        // Consent module disabled: historical behavior (server-side injection).
        if (empty($settings['enabled'])) {
            // Decided once every plugin has declared itself.
            add_action('wp', function () use ($settings): void {
                if (WpConsentApi::gates($settings)) {
                    add_action('wp_enqueue_scripts', [$this, 'enqueueConsentGate'], PHP_INT_MAX - 50);

                    return;
                }

                $this->registerTrackingHooks($settings);
                add_action('wp_enqueue_scripts', [$this->tracking, 'inject_custom_code'], 23);
            });

            return;
        }

        // Consent active: NO tracking scripts in server-side HTML.
        // All tracking scripts will be loaded dynamically via JS after consent.
        // GTM / Matomo / Clarity / Custom tracking scripts will be injected by seopulse-consent.js
        // after consent for the "statistics" category.
        add_action('wp_enqueue_scripts', [$this, 'enqueueConsentAssets'], 5);
        add_action('wp_footer', [$this->consentBanner, 'render'], 5);

        // Consent active: the denied defaults are mandatory, whatever gcm_v2_enabled says.
        // Must precede any gtag calls / GTM loading.
        // Written directly, early in <head>: before the tags that themes and plugins print there.
        add_action('wp_head', [$this, 'injectGoogleConsentModeDefaults'], -1);
    }

    /**
     * [seopulse_cookie_settings text="..."]: a button that reopens the consent preferences.
     * The banner script listens to it, so it can be placed anywhere.
     *
     * @param array<string, string>|string $atts
     */
    public function cookieSettingsShortcode($atts = []): string
    {
        if (empty($this->consentManager->getSettings()['enabled'])) {
            return '';
        }

        $atts = shortcode_atts(['text' => ''], $atts, 'seopulse_cookie_settings');
        $text = trim((string) $atts['text']);

        return sprintf(
            '<button type="button" class="seopulse-cookie-settings">%s</button>',
            esc_html($text !== '' ? $text : __('Manage cookies', 'seopulse')),
        );
    }

    /**
     * Register tracking script hooks (GTM/GA4/Matomo/Clarity)
     *
     * @param array<string, mixed> $settings
     * @return void
     */
    private function registerTrackingHooks(array $settings): void
    {
        add_action('wp_enqueue_scripts', [$this->tracking, 'inject_gtm_head'], 5);
        // Right after <body>, as Google asks; in the footer for a theme without wp_body_open().
        add_action('wp_body_open', [$this->tracking, 'inject_gtm_noscript'], 1);
        add_action('wp_footer', [$this->tracking, 'inject_gtm_noscript'], 10);
        add_action('wp_enqueue_scripts', [$this->tracking, 'inject_analytics'], 20);
        add_action('wp_enqueue_scripts', [$this->tracking, 'inject_matomo'], 21);
        add_action('wp_enqueue_scripts', [$this->tracking, 'inject_clarity'], 22);
    }

    /**
     * Another consent plugin collects consent through the WP Consent API: the tags are
     * loaded by the script once it says yes. No banner, no style, no Consent Mode defaults.
     *
     * @return void
     */
    public function enqueueConsentGate(): void
    {
        $settings = $this->consentManager->getSettings();

        wp_enqueue_script(
            'seopulse-consent',
            SEOPULSE_PLUGIN_URL . AssetPath::resolve('assets/js/seopulse-consent.js'),
            wp_script_is('wp-consent-api', 'registered') ? ['wp-consent-api'] : [],
            defined('WP_DEBUG') && WP_DEBUG ? (string) time() : SEOPULSE_VERSION,
            true,
        );

        wp_localize_script('seopulse-consent', 'seopulseConsent', [
            'settings' => [
                'mode' => 'wp_consent_api',
                'cookies' => ConsentServices::cookiePatterns($settings),
            ],
            'scripts' => $this->getScriptsForJs($settings),
        ]);
    }

    /**
     * Enqueue consent banner CSS and JS on the frontend
     *
     * @return void
     */
    public function enqueueConsentAssets(): void
    {
        $version = defined('WP_DEBUG') && WP_DEBUG ? (string) time() : SEOPULSE_VERSION;

        wp_enqueue_style(
            'seopulse-consent',
            SEOPULSE_PLUGIN_URL . AssetPath::resolve('assets/css/seopulse-consent.css'),
            [],
            $version,
        );

        $custom_css = $this->buildCustomCss($this->consentManager->getSettings());
        if ($custom_css !== '') {
            wp_add_inline_style('seopulse-consent', $custom_css);
        }

        $settings = $this->consentManager->getSettings();

        wp_enqueue_script(
            'seopulse-consent',
            SEOPULSE_PLUGIN_URL . AssetPath::resolve('assets/js/seopulse-consent.js'),
            [],
            $version,
            false, // head
        );

        $texts = [
            'bannerTitle' => $settings['banner_title'] ?: __('We respect your privacy', 'seopulse'),
            'bannerDescription' =>
                $settings['banner_description'] ?: ConsentServices::defaultDescription($settings),
            'acceptAll' => $settings['btn_accept_all'] ?: __('Accept all', 'seopulse'),
            'rejectAll' => $settings['btn_reject_all'] ?: __('Reject all', 'seopulse'),
            'customize' => $settings['btn_customize'] ?: __('Customize', 'seopulse'),
            'saveChoices' => $settings['btn_save'] ?: __('Save my choices', 'seopulse'),
            'close' => __('Close', 'seopulse'),
            'privacyPolicy' => $settings['privacy_policy_text'] ?: __('Privacy policy', 'seopulse'),
            'privacyPolicyUrl' => $settings['privacy_policy_url'] ?: get_privacy_policy_url(),
            // Category labels
            'catEssential' => __('Essential', 'seopulse'),
            'catEssentialDesc' => __(
                'These cookies are necessary for the website to function properly. They cannot be disabled.',
                'seopulse',
            ),
            'catStatistics' => __('Statistics', 'seopulse'),
            'catStatisticsDesc' => __(
                'These trackers measure how visitors use the website, using an identifier stored in your browser.',
                'seopulse',
            ),
            'catMarketing' => __('Marketing', 'seopulse'),
            'catMarketingDesc' => __(
                'These cookies are used to display personalized ads and track advertising campaign performance.',
                'seopulse',
            ),
            'catPreferences' => __('Preferences', 'seopulse'),
            'catPreferencesDesc' => __(
                'These cookies allow the website to remember choices you make (language, region, display preferences).',
                'seopulse',
            ),
            // Modal
            'modalTitle' => __('Cookie preferences', 'seopulse'),
            'alwaysActive' => __('Always active', 'seopulse'),
            // Footer link
            'manageCookies' => __('Manage cookies', 'seopulse'),
            // Held back social posts
            /* translators: %s: name of the service, such as X */
            'showEmbed' => __('Show the content from %s', 'seopulse'),
        ];

        // What is shown is kept with its fingerprint, to be referred to by the consent log.
        $proof = !empty($settings['log_consents'])
            ? BannerProof::register($texts + ['notice' => ConsentBanner::firstLevelNotice($settings)], $settings)
            : '';

        wp_localize_script('seopulse-consent', 'seopulseConsent', [
            'settings' => [
                'cookieName' => $settings['cookie_name'] ?? 'seopulse_consent',
                'cookieExpiry' => (int) ($settings['cookie_expiry'] ?? 180),
                'version' => ConsentServices::version($settings),
                'cookies' => ConsentServices::cookiePatterns($settings),
                'position' => $settings['position'] ?? 'bottom',
                'theme' => $settings['theme'] ?? 'light',
                'gcmV2' => true,
                'wpConsent' => WpConsentApi::available(),
                'proof' => $proof,
                'cookieUrl' => esc_url_raw(rest_url('seopulse/v1/analytics/consent-cookie')),
                'logUrl' => !empty($settings['log_consents'])
                    ? esc_url_raw(rest_url('seopulse/v1/analytics/consent'))
                    : '',
            ],
            'scripts' => $this->getScriptsForJs($settings),
            'i18n' => $texts + [
                /* translators: 1: consent identifier, 2: date of the choice */
                'consentReference' => __('Your consent reference: %1$s (%2$s)', 'seopulse'),
            ],
        ]);
    }

    /**
     * Returns an array of tracking IDs for JavaScript, based on the provided settings and user consent.
     * GA4 tracking ID is only returned if GTM is not used, as GA4 can be loaded via GTM.
     *
     * @param array<string, mixed> $settings
     * @return array<string, mixed>
     */
    private function getScriptsForJs(array $settings): array
    {
        // Users who are excluded (admins, specific roles) do not receive any trackers.
        $excluded = $this->tracking->should_exclude_current_user();

        $gtm_id =
            !$excluded && !empty($settings['gtm_enabled'])
                ? AnalyticsTracking::normalizeGtmId((string) ($settings['gtm_id'] ?? ''))
                : '';

        $ga4_id =
            !$excluded && $gtm_id === '' && !empty($settings['ga4_enabled'])
                ? AnalyticsTracking::normalizeGa4Id((string) ($settings['ga4_id'] ?? ''))
                : '';

        $matomo_url = AnalyticsTracking::normalizeMatomoUrl((string) ($settings['matomo_url'] ?? ''));
        $matomo_id = AnalyticsTracking::normalizeMatomoSiteId((string) ($settings['matomo_site_id'] ?? ''));

        return [
            'gtm_id' => $gtm_id,
            'ga4_id' => $ga4_id,
            'matomo' =>
                !$excluded && !empty($settings['matomo_enabled']) && $matomo_url !== '' && $matomo_id !== ''
                    ? ['url' => $matomo_url, 'site_id' => $matomo_id]
                    : null,
            'clarity_id' =>
                !$excluded && !empty($settings['clarity_enabled'])
                    ? AnalyticsTracking::normalizeClarityId((string) ($settings['clarity_id'] ?? ''))
                    : '',
            'custom_code' => $this->getCustomCodeForJs($settings, 'custom_'),
            'custom_code_marketing' => $this->getCustomCodeForJs($settings, 'custom_marketing_'),
        ];
    }

    /**
     * Settings key => CSS custom properties (see seopulse-consent.css).
     * Every color is optional: when empty, the stylesheet default applies.
     *
     * @var array<string, string[]>
     */
    private const COLOR_CSS_VARS = [
        'main_bg_color' => ['--sp-consent-bg', '--sp-consent-bg-solid'],
        'main_text_color' => ['--sp-consent-text', '--sp-consent-text-muted'],
        'main_link_color' => ['--sp-consent-link', '--sp-consent-link-hover', '--sp-consent-customize-text'],
        'primary_btn_bg_color' => ['--sp-consent-btn-primary-bg'],
        'primary_btn_bg_color_hover' => ['--sp-consent-btn-primary-bg-hover'],
        'primary_btn_text_color' => ['--sp-consent-btn-primary-text'],
        'primary_btn_text_color_hover' => ['--sp-consent-btn-primary-text-hover'],
        'secondary_btn_bg_color' => ['--sp-consent-btn-secondary-bg'],
        'secondary_btn_bg_color_hover' => ['--sp-consent-btn-secondary-bg-hover'],
        'secondary_btn_text_color' => ['--sp-consent-btn-secondary-text'],
        'secondary_btn_text_color_hover' => ['--sp-consent-btn-secondary-text-hover'],
    ];

    /**
     * Build the inline CSS overriding the banner colors.
     *
     * Identical for every visitor (safe for page caching). Colors are
     * re-sanitized here as a defense in depth.
     *
     * @param array<string, mixed> $settings
     * @return string
     */
    private function buildCustomCss(array $settings): string
    {
        $declarations = [];

        foreach (self::COLOR_CSS_VARS as $key => $vars) {
            $color = ConsentManager::sanitizeColor((string) ($settings[$key] ?? ''));
            if ($color === '') {
                continue;
            }
            foreach ($vars as $var) {
                $declarations[] = $var . ':' . $color;
            }
        }

        $css = '';

        // Banner / modal scope. "html" raises specificity above the theme rules
        // ([data-theme="dark"], .seopulse-consent-banner) of the stylesheet.
        if ($declarations !== []) {
            $css .= 'html .seopulse-consent-banner,html .seopulse-consent-modal{' . implode(';', $declarations) . ';}';
        }

        if (!empty($settings['backdrop_enabled'])) {
            $backdrop = ConsentManager::sanitizeColor((string) ($settings['backdrop_bg_color'] ?? ''));
            if ($backdrop !== '') {
                $css .= ':root{--sp-consent-backdrop:' . $backdrop . ';}';
            }
        }

        return $css;
    }

    /**
     * Custom code handed to the consent JS, which runs it once its category
     * ("statistics" or "marketing") is accepted (at load if consent is already
     * stored, or right after the visitor accepts).
     *
     * Always passed regardless of the current consent state, so the HTML stays
     * identical for every visitor and is safe to cache.
     *
     * Returns null when there is nothing to run: no custom code configured or
     * user excluded from tracking.
     *
     * @param array<string, mixed> $settings
     * @param string               $prefix Setting prefix of the category.
     * @return array{head: string, footer: string}|null
     */
    private function getCustomCodeForJs(array $settings, string $prefix): ?array
    {
        $head = (string) ($settings[$prefix . 'head_code'] ?? '');
        $footer = (string) ($settings[$prefix . 'footer_code'] ?? '');

        if ($head === '' && $footer === '') {
            return null;
        }

        if ($this->tracking->should_exclude_current_user()) {
            return null;
        }

        return [
            'head' => $head,
            'footer' => $footer,
        ];
    }

    /**
     * Google Consent Mode v2: everything denied until the visitor chooses. Printed at the top
     * of <head>, without going through the script queue, so that nothing delays it.
     *
     * @return void
     */
    public function injectGoogleConsentModeDefaults(): void
    {
        $inline =
            'window.dataLayer = window.dataLayer || [];' .
            'function gtag(){dataLayer.push(arguments);}' .
            "gtag('consent','default',{" .
            "'ad_storage':'denied'," .
            "'ad_user_data':'denied'," .
            "'ad_personalization':'denied'," .
            "'analytics_storage':'denied'," .
            "'functionality_storage':'denied'," .
            "'personalization_storage':'denied'," .
            "'security_storage':'granted'," .
            "'wait_for_update':500" .
            '});' .
            "gtag('set','ads_data_redaction',true);";

        /**
         * Filters whether ad click identifiers are passed from page to page in the URL while the
         * advertising cookies are refused (Google "URL passthrough").
         *
         * @since 2.2.1
         *
         * @param bool $passthrough Default false.
         */
        if (apply_filters('seopulse_consent_mode_url_passthrough', false)) {
            $inline .= "gtag('set','url_passthrough',true);";
        }

        wp_print_inline_script_tag(
            $inline,
            ['id' => 'seopulse-gcm-defaults-js'] + ScriptOptimizerCompat::ATTRIBUTES,
        );
    }

    /**
     * {@inheritDoc}
     */
    public function getKey(): string
    {
        return 'analytics';
    }

    /**
     * {@inheritDoc}
     */
    public function onActivate(): void
    {
        // No initial setup needed
    }

    /**
     * {@inheritDoc}
     */
    public function onDeactivate(): void
    {
        // No cleanup needed
    }
}
