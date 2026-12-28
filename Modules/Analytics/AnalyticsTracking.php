<?php

/**
 * Tracking management (GTM, GA4, Analytics)
 *
 * Injects Google Tag Manager and Google Analytics 4 scripts
 * on the frontend when enabled in the Analytics settings.
 *
 * @package SEOPulse\Modules\Analytics
 * @since 1.0.0
 */

declare(strict_types=1);

namespace SEOPulse\Modules\Analytics;

if (!defined('ABSPATH')) {
    exit;
}

use SEOPulse\Core\Constants\Options;

/**
 * AnalyticsTracking class
 *
 * Handles injection of GTM and GA4 tracking scripts.
 */
class AnalyticsTracking
{
    /** The GTM noscript is written once, after <body> or in the footer. */
    private bool $noscriptWritten = false;

    /**
     * Normalizes a Matomo base URL (https/http, no query/fragment, trailing slash).
     *
     * @param string $url Raw user input
     * @return string Empty string when invalid
     */
    public static function normalizeMatomoUrl(string $url): string
    {
        $url = trim($url);
        if ($url === '') {
            return '';
        }

        if (!preg_match('#^https?://#i', $url)) {
            $url = 'https://' . $url;
        }

        $parts = wp_parse_url($url);
        if (!is_array($parts) || empty($parts['host']) || !in_array($parts['scheme'] ?? '', ['http', 'https'], true)) {
            return '';
        }

        if (!preg_match('/^[A-Za-z0-9.\-]+$/', (string) $parts['host'])) {
            return '';
        }

        $clean = $parts['scheme'] . '://' . $parts['host'];
        if (!empty($parts['port'])) {
            $clean .= ':' . (int) $parts['port'];
        }

        $path = isset($parts['path']) ? preg_replace('#[^A-Za-z0-9._~/\-]#', '', (string) $parts['path']) : '';

        return $clean . rtrim((string) $path, '/') . '/';
    }

    /**
     * Google Tag Manager container ID, or an empty string.
     */
    public static function normalizeGtmId(string $id): string
    {
        $id = strtoupper(trim($id));

        return preg_match('/^GTM-[A-Z0-9]+$/', $id) === 1 ? $id : '';
    }

    /**
     * GA4 Measurement ID, or an empty string.
     */
    public static function normalizeGa4Id(string $id): string
    {
        $id = strtoupper(trim($id));

        return preg_match('/^G-[A-Z0-9]+$/', $id) === 1 ? $id : '';
    }

    /**
     * Matomo site IDs are positive integers.
     */
    public static function normalizeMatomoSiteId(string $id): string
    {
        $id = trim($id);

        return preg_match('/^[1-9][0-9]{0,9}$/', $id) === 1 ? $id : '';
    }

    /**
     * Microsoft Clarity project IDs are short alphanumeric strings.
     */
    public static function normalizeClarityId(string $id): string
    {
        $id = trim($id);

        return preg_match('/^[A-Za-z0-9]{6,20}$/', $id) === 1 ? $id : '';
    }

    /**
     * Get tracking settings from the analytics option
     *
     * @return array<string, mixed>
     */
    private function getTrackingSettings(): array
    {
        $settings = get_option(Options::ANALYTICS, []);

        return [
            'matomo_enabled' => !empty($settings['matomo_enabled']),
            'matomo_url'     => (string) ($settings['matomo_url'] ?? ''),
            'matomo_site_id' => (string) ($settings['matomo_site_id'] ?? ''),
            'clarity_enabled' => !empty($settings['clarity_enabled']),
            'clarity_id'     => (string) ($settings['clarity_id'] ?? ''),
            'gtm_enabled' => !empty($settings['gtm_enabled']),
            'gtm_id'      => $settings['gtm_id'] ?? '',
            'ga4_enabled' => !empty($settings['ga4_enabled']),
            'ga4_id'      => $settings['ga4_id'] ?? '',
            'ga4_exclude_admins'      => !empty($settings['ga4_exclude_admins']),
            'ga4_exclude_roles'       => $settings['ga4_exclude_roles'] ?? [],
            'ga4_track_outbound'      => !empty($settings['ga4_track_outbound']),
            'ga4_track_downloads'     => !empty($settings['ga4_track_downloads']),
            'ga4_download_extensions' => $settings['ga4_download_extensions'] ?? 'pdf,zip,doc,docx,xls,xlsx',
            // Custom code (legacy ga4_custom_* keys kept as fallback until the next save)
            'custom_head_code'        => $settings['custom_head_code'] ?? $settings['ga4_custom_head_code'] ?? '',
            'custom_footer_code'      => $settings['custom_footer_code'] ?? $settings['ga4_custom_footer_code'] ?? '',
            'custom_marketing_head_code'   => $settings['custom_marketing_head_code'] ?? '',
            'custom_marketing_footer_code' => $settings['custom_marketing_footer_code'] ?? '',
        ];
    }

    /**
     * Check if current user should be excluded from tracking
     */
    public function should_exclude_current_user(): bool
    {
        if (!is_user_logged_in()) {
            return false;
        }

        $settings = $this->getTrackingSettings();
        $user = wp_get_current_user();

        // Exclude admins
        if (!empty($settings['ga4_exclude_admins']) && in_array('administrator', (array) $user->roles, true)) {
            return true;
        }

        // Exclude specific roles
        $excluded_roles = $settings['ga4_exclude_roles'] ?? [];
        if (!empty($excluded_roles)) {
            foreach ((array) $user->roles as $role) {
                if (in_array($role, $excluded_roles, true)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Track outbound links and file downloads.
     *
     * Via GTM: pushes events to the dataLayer (seopulse_file_download, seopulse_outbound_click)
     * Without GTM: fallback to gtag('event') if GA4 is active directly.
     * The script is identical for all visitors; consent is checked on click.
     */
    public function inject_event_tracking(): void
    {
        $settings = $this->getTrackingSettings();

        $via_gtm = !empty($settings['gtm_enabled']) && self::normalizeGtmId((string) $settings['gtm_id']) !== '';
        $ga4_id  = !$via_gtm && !empty($settings['ga4_enabled']) ? self::normalizeGa4Id((string) $settings['ga4_id']) : '';
        $via_ga4 = $ga4_id !== '';

        if (!$via_gtm && !$via_ga4) {
            return;
        }

        if ($this->should_exclude_current_user()) {
            return;
        }

        /**
         * Which click events SEOPulse sends. An add-on that tracks one of them itself turns it off here,
         * so that it is not counted twice.
         *
         * @param array{outbound: bool, downloads: bool} $types
         */
        $types = (array) apply_filters('seopulse_ga4_event_tracking', [
            'outbound'  => !empty($settings['ga4_track_outbound']),
            'downloads' => !empty($settings['ga4_track_downloads']),
        ]);

        $track_outbound  = !empty($types['outbound']);
        $track_downloads = !empty($types['downloads']);

        if (!$track_outbound && !$track_downloads) {
            return;
        }

        $raw_ext    = sanitize_text_field((string) ($settings['ga4_download_extensions'] ?? 'pdf,zip,doc,docx,xls,xlsx'));
        $extensions = array_values(array_filter(
            array_map('trim', explode(',', $raw_ext)),
            static fn ($e) => preg_match('/^[A-Za-z0-9]{1,10}$/', $e) === 1,
        ));

        $config = wp_json_encode([
            'outbound'   => $track_outbound,
            'downloads'  => $track_downloads && $extensions !== [],
            'extensions' => array_map('strtolower', $extensions),
            'viaGtm'     => $via_gtm,
            'ga4Id'      => $ga4_id,
        ]);

        $js = <<<'JS'
(function(){
    var cfg = window.seopulseEvents || {};
    var siteHost = window.location.hostname;
    function strip(h){ return h.replace(/^www\./i, ''); }
    var dlRe = (cfg.downloads && cfg.extensions.length)
        ? new RegExp('\\.(' + cfg.extensions.join('|') + ')$', 'i') : null;

    // No consent module => allowed; otherwise requires "statistics".
    function allowed(){
        return !window.SEOPulseConsent || window.SEOPulseConsent.hasConsent('statistics');
    }
    function send(gtmEvent, gaEvent, params){
        if (cfg.viaGtm) {
            window.dataLayer = window.dataLayer || [];
            var p = { event: gtmEvent };
            for (var k in params) { p[k] = params[k]; }
            window.dataLayer.push(p);
        } else if (typeof window.gtag === 'function') {
            // Only to this property: other Google tags of the page do not receive it.
            if (cfg.ga4Id) { params.send_to = cfg.ga4Id; }
            window.gtag('event', gaEvent, params);
        }
    }
    // Personal data never leaves in an event: no query string, no fragment, no e-mail address.
    function mask(value){
        try { value = decodeURIComponent(value); } catch (err) {}
        return value.replace(/[^\/\s@]+@[^\/\s@]+\.[^\/\s@]+/g, '[email]');
    }
    function cleanUrl(url){
        return url.protocol + '//' + url.host + mask(url.pathname);
    }
    document.addEventListener('click', function(e){
        if (!allowed()) { return; }
        var el = e.target && e.target.closest ? e.target.closest('a[href]') : null;
        if (!el) { return; }
        var url;
        try { url = new URL(el.getAttribute('href') || '', window.location.href); } catch (err) { return; }
        // mailto:, tel: and script links have no host: nothing is sent for them.
        if (url.protocol !== 'http:' && url.protocol !== 'https:') { return; }
        var link = cleanUrl(url);
        if (dlRe && dlRe.test(url.pathname)) {
            send('seopulse_file_download', 'file_download', {
                file_name: mask(url.pathname).split('/').pop(),
                file_extension: url.pathname.split('.').pop().toLowerCase(),
                link_url: link
            });
            return;
        }
        if (cfg.outbound && strip(url.hostname) !== strip(siteHost)) {
            send('seopulse_outbound_click', 'outbound_click', {
                event_category: 'outbound',
                event_label: link,
                transport_type: 'beacon',
                link_url: link
            });
        }
    }, true);
})();
JS;

        wp_register_script('seopulse-events', false, [], SEOPULSE_VERSION, true);
        wp_enqueue_script('seopulse-events');
        wp_add_inline_script('seopulse-events', 'window.seopulseEvents=' . $config . ';' . $js);
    }

    /**
     * Inject custom code (head and footer) server-side.
     *
     * Independent of GA4: does not require gtag nor any tracking provider.
     * Only hooked when the consent module is disabled; otherwise the code is
     * run by seopulse-consent.js after consent (see AnalyticsModule).
     *
     * @return void
     */
    public function inject_custom_code(): void
    {
        $this->inject_custom_head_code();
        $this->inject_custom_footer_code();
    }

    /**
     * Inject custom code — head
     */
    public function inject_custom_head_code(): void
    {
        $settings = $this->getTrackingSettings();
        $code = self::joinCode($settings, 'head_code');

        if ($code === '') {
            return;
        }

        if ($this->should_exclude_current_user()) {
            return;
        }

        wp_register_script('seopulse-custom-head', false, [], SEOPULSE_VERSION, false);
        wp_enqueue_script('seopulse-custom-head');
        wp_add_inline_script('seopulse-custom-head', $code);
    }

    /**
     * Inject custom code — footer
     */
    public function inject_custom_footer_code(): void
    {
        $settings = $this->getTrackingSettings();
        $code = self::joinCode($settings, 'footer_code');

        if ($code === '') {
            return;
        }

        if ($this->should_exclude_current_user()) {
            return;
        }

        wp_register_script('seopulse-custom-footer', false, [], SEOPULSE_VERSION, true);
        wp_enqueue_script('seopulse-custom-footer');
        wp_add_inline_script('seopulse-custom-footer', $code);
    }

    /**
     * Statistics and marketing code of one position, for the server-side output
     * (consent banner off).
     *
     * @param array<string, mixed> $settings
     */
    private static function joinCode(array $settings, string $suffix): string
    {
        $parts = [
            (string) ($settings['custom_' . $suffix] ?? ''),
            (string) ($settings['custom_marketing_' . $suffix] ?? ''),
        ];

        return implode("\n;\n", array_filter($parts, 'strlen'));
    }

    /**
     * Injects the Matomo tracker (self-hosted or cloud, URL provided by the site owner)
     *
     * @return void
     */
    public function inject_matomo(): void
    {
        $tracking = $this->getTrackingSettings();

        if (empty($tracking['matomo_enabled'])) {
            return;
        }

        $base    = self::normalizeMatomoUrl($tracking['matomo_url']);
        $site_id = self::normalizeMatomoSiteId($tracking['matomo_site_id']);

        if ($base === '' || $site_id === '' || $this->should_exclude_current_user()) {
            return;
        }

        wp_register_script('seopulse-matomo', false, [], SEOPULSE_VERSION, false);
        wp_enqueue_script('seopulse-matomo');
        wp_add_inline_script('seopulse-matomo', self::matomoSnippet($base, $site_id));
    }

    /**
     * Injects Microsoft Clarity
     *
     * @return void
     */
    public function inject_clarity(): void
    {
        $tracking = $this->getTrackingSettings();

        if (empty($tracking['clarity_enabled'])) {
            return;
        }

        $clarity_id = self::normalizeClarityId($tracking['clarity_id']);

        if ($clarity_id === '' || $this->should_exclude_current_user()) {
            return;
        }

        wp_register_script('seopulse-clarity', false, [], SEOPULSE_VERSION, false);
        wp_enqueue_script('seopulse-clarity');
        wp_add_inline_script('seopulse-clarity', self::claritySnippet($clarity_id));
    }

    /**
     * Matomo JS snippet for already validated inputs.
     */
    public static function matomoSnippet(string $base_url, string $site_id): string
    {
        $base = wp_json_encode($base_url, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP);
        $id   = wp_json_encode($site_id);

        return 'var _paq=window._paq=window._paq||[];'
            . "_paq.push(['trackPageView']);_paq.push(['enableLinkTracking']);"
            . '(function(){var u=' . $base . ';'
            . "_paq.push(['setTrackerUrl',u+'matomo.php']);_paq.push(['setSiteId'," . $id . ']);'
            . "var d=document,g=d.createElement('script'),s=d.getElementsByTagName('script')[0];"
            . "g.async=true;g.src=u+'matomo.js';s.parentNode.insertBefore(g,s);})();";
    }

    /**
     * Clarity JS snippet for an already validated project ID.
     */
    public static function claritySnippet(string $project_id): string
    {
        return '(function(c,l,a,r,i,t,y){c[a]=c[a]||function(){(c[a].q=c[a].q||[]).push(arguments)};'
            . 't=l.createElement(r);t.async=1;t.src="https://www.clarity.ms/tag/"+i;'
            . 'y=l.getElementsByTagName(r)[0];y.parentNode.insertBefore(t,y);})'
            . '(window,document,"clarity","script",' . wp_json_encode($project_id) . ');';
    }

    /**
     * Injects Google Tag Manager in the <head>
     *
     * @return void
     */
    public function inject_gtm_head(): void
    {
        $tracking = $this->getTrackingSettings();

        if (empty($tracking['gtm_enabled']) || empty($tracking['gtm_id'])) {
            return;
        }

        if ($this->should_exclude_current_user()) {
            return;
        }

        $gtm_id = self::normalizeGtmId((string) $tracking['gtm_id']);

        if ($gtm_id === '') {
            return;
        }

        wp_register_script('seopulse-gtm', false, [], SEOPULSE_VERSION, false);
        wp_enqueue_script('seopulse-gtm');

        $inline = "(function(w,d,s,l,i){w[l]=w[l]||[];w[l].push({'gtm.start':new Date().getTime(),event:'gtm.js'});"
            . "var f=d.getElementsByTagName(s)[0],j=d.createElement(s),dl=l!='dataLayer'?'&l='+l:'';"
            . "j.async=true;j.src='https://www.googletagmanager.com/gtm.js?id='+i+dl;"
            . 'f.parentNode.insertBefore(j,f);'
            . "})(window,document,'script','dataLayer','" . esc_js($gtm_id) . "');";

        wp_add_inline_script('seopulse-gtm', $inline);
    }

    /**
     * Injects Google Tag Manager noscript
     *
     * @return void
     */
    public function inject_gtm_noscript(): void
    {
        $tracking = $this->getTrackingSettings();

        if (empty($tracking['gtm_enabled']) || empty($tracking['gtm_id'])) {
            return;
        }

        if ($this->should_exclude_current_user()) {
            return;
        }

        $gtm_id = self::normalizeGtmId((string) $tracking['gtm_id']);

        if ($gtm_id === '' || $this->noscriptWritten) {
            return;
        }

        $this->noscriptWritten = true;

        ?>
<!-- Google Tag Manager (noscript) -->
<noscript><iframe
        src="https://www.googletagmanager.com/ns.html?id=<?php echo esc_attr($gtm_id); ?>"
        height="0" width="0" style="display:none;visibility:hidden"></iframe></noscript>
<!-- End Google Tag Manager (noscript) -->
        <?php
    }

    /**
     * Injects Google Analytics 4
     *
     * @return void
     */
    public function inject_analytics(): void
    {
        $tracking = $this->getTrackingSettings();

        // Only a usable container replaces the direct GA4 tag.
        if (!empty($tracking['gtm_enabled']) && self::normalizeGtmId((string) $tracking['gtm_id']) !== '') {
            return;
        }

        if (empty($tracking['ga4_enabled']) || empty($tracking['ga4_id'])) {
            return;
        }

        if ($this->should_exclude_current_user()) {
            return;
        }

        $ga4_id = self::normalizeGa4Id((string) $tracking['ga4_id']);

        if ($ga4_id === '') {
            return;
        }

        wp_enqueue_script(
            'google-analytics-gtag',
            'https://www.googletagmanager.com/gtag/js?id=' . esc_attr($ga4_id),
            [],
            // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion
            null,
            true,
        );

        $inline_script = sprintf(
            "window.dataLayer = window.dataLayer || [];
            function gtag(){dataLayer.push(arguments);}
            gtag('js', new Date());
            gtag('config', '%s');",
            esc_js($ga4_id),
        );

        wp_add_inline_script('google-analytics-gtag', $inline_script);
    }
}
?>