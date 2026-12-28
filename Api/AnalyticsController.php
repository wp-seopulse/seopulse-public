<?php

/**
 * Analytics REST API Controller
 *
 * Handles CRUD operations for the Analytics & Cookie Consent settings
 * via the WordPress REST API.
 *
 * @package SEOPulse\Api
 * @since 1.0.0
 */

declare(strict_types=1);

namespace SEOPulse\Api;

if (!defined('ABSPATH')) {
    exit();
}

use SEOPulse\Core\Abstracts\RestController;
use SEOPulse\Core\Http\ClientIp;
use SEOPulse\Core\Http\RateLimiter;
use SEOPulse\Core\PageCachePurger;
use SEOPulse\Modules\Analytics\BannerProof;
use SEOPulse\Modules\Analytics\ConsentCookie;
use SEOPulse\Modules\Analytics\ConsentLog;
use SEOPulse\Modules\Analytics\ConsentManager;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * AnalyticsController class
 *
 * REST endpoints for analytics/consent settings management.
 */
class AnalyticsController extends RestController
{
    /**
     * REST base path
     *
     * @var string
     */
    protected string $rest_base = 'analytics';

    /**
     * Consent manager instance
     *
     * @var ConsentManager
     */
    private ConsentManager $consentManager;

    /**
     * Constructor
     */
    public function __construct()
    {
        $this->consentManager = new ConsentManager();
    }

    /** ADM-01: delegable with seopulse_manage_analytics. */

    protected function capabilityArea(): string
    {
        return 'analytics';
    }

    /**
     * Register REST routes
     *
     * @return void
     */
    public function register_routes(): void
    {
        $this->register_consent_log_routes();

        // GET /seopulse/v1/analytics/settings
        register_rest_route($this->namespace, '/' . $this->rest_base . '/settings', [
            [
                'methods' => 'GET',
                'callback' => [$this, 'get_settings'],
                'permission_callback' => [$this, 'check_admin_permissions'],
            ],
        ]);

        // POST /seopulse/v1/analytics/settings
        register_rest_route($this->namespace, '/' . $this->rest_base . '/settings', [
            [
                'methods' => 'POST',
                'callback' => [$this, 'update_settings'],
                'permission_callback' => [$this, 'check_admin_permissions'],
            ],
        ]);
    }

    /**
     * Registers the consent log routes (called from register_routes()).
     *
     * @return void
     */
    private function register_consent_log_routes(): void
    {
        // POST /seopulse/v1/analytics/consent — public by design: the banner runs for anonymous visitors on cached
        // pages (no nonce).
        // The handler validates the payload strictly, rate-limits and only stores when logging is enabled.
        register_rest_route($this->namespace, '/' . $this->rest_base . '/consent', [
            'methods' => 'POST',
            'callback' => [$this, 'log_consent'],
            'permission_callback' => '__return_true',
        ]);

        // POST /seopulse/v1/analytics/consent-cookie — public by design too: it only hands the visitor's own
        // choice back to the same browser, as a Set-Cookie header. Same origin only; nothing is stored.
        register_rest_route($this->namespace, '/' . $this->rest_base . '/consent-cookie', [
            'methods' => 'POST',
            'callback' => [$this, 'set_consent_cookie'],
            'permission_callback' => '__return_true',
        ]);

        register_rest_route($this->namespace, '/' . $this->rest_base . '/consent-log', [
            [
                'methods' => 'GET',
                'callback' => [$this, 'get_consent_log'],
                'permission_callback' => [$this, 'check_admin_permissions'],
            ],
            [
                'methods' => 'DELETE',
                'callback' => [$this, 'delete_consent_log'],
                'permission_callback' => [$this, 'check_admin_permissions'],
            ],
        ]);
    }

    /**
     * Stores one consent proof sent by the cookie banner.
     *
     * @param WP_REST_Request $request
     * @return WP_REST_Response|WP_Error
     */
    public function log_consent(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $settings = $this->consentManager->getSettings();

        if (empty($settings['enabled']) || empty($settings['log_consents'])) {
            return $this->success(['logged' => false]);
        }

        if (!$this->consentLogAllowedNow()) {
            return $this->error(__('Too many requests.', 'seopulse'), 429);
        }

        $payload = (array) $request->get_json_params();
        $entry = ConsentLog::normalize($payload);

        if ($entry === null) {
            return $this->error(__('Invalid consent payload.', 'seopulse'), 400);
        }

        // Only a banner that this site has shown can be referred to.
        $banner = is_string($payload['banner'] ?? null) ? $payload['banner'] : '';
        $entry['text_hash'] = BannerProof::exists($banner) ? $banner : '';

        return $this->success(['logged' => ConsentLog::record($entry, $settings)]);
    }

    /**
     * Writes the consent cookie from the server, so that Safari keeps it as long as planned.
     *
     * @param WP_REST_Request $request
     * @return WP_REST_Response|WP_Error
     */
    public function set_consent_cookie(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $settings = $this->consentManager->getSettings();
        $host = isset($_SERVER['HTTP_HOST']) ? sanitize_text_field(wp_unslash($_SERVER['HTTP_HOST'])) : '';

        if (!ConsentCookie::sameOrigin($request->get_header('sec_fetch_site'), $request->get_header('origin'), $host)) {
            return $this->error(__('Invalid consent payload.', 'seopulse'), 403);
        }

        if (empty($settings['enabled'])) {
            return $this->success(['set' => false]);
        }

        $value = ConsentCookie::value((array) $request->get_json_params());

        if ($value === null) {
            return $this->error(__('Invalid consent payload.', 'seopulse'), 400);
        }

        return $this->success(['set' => ConsentCookie::send($value, $settings)]);
    }

    /**
     * Per-address rate limit (hashed, never stored in the log).
     */
    private function consentLogAllowedNow(): bool
    {
        return RateLimiter::allow('consent', ClientIp::resolve(), ConsentLog::RATE_LIMIT, MINUTE_IN_SECONDS);
    }

    /**
     * Lists consent proofs (admin). `?format=csv` returns a CSV string of the page; with `after`,
     * the page holds the rows that follow that id, to export the whole log. `?banners=1` adds
     * the banner versions that the fingerprints refer to. `?reference=` returns what was recorded
     * under the reference that a visitor quotes, with the banners shown.
     *
     * @param WP_REST_Request $request
     * @return WP_REST_Response|WP_Error
     */
    public function get_consent_log(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $reference = $request->get_param('reference');

        if ($reference !== null) {
            return $this->findConsent(is_string($reference) ? strtolower(trim($reference)) : '');
        }

        $per_page = max(1, min(1000, (int) ($request->get_param('per_page') ?: 50)));
        $page = max(1, (int) ($request->get_param('page') ?: 1));
        $after = $request->get_param('after');
        $rows = $after !== null
            ? ConsentLog::after((int) $after, $per_page)
            : ConsentLog::recent($per_page, ($page - 1) * $per_page);

        $data = [
            'total' => ConsentLog::count(),
            'rows' => $rows,
        ];

        if ($after !== null && $rows !== []) {
            $data['last_id'] = (int) $rows[count($rows) - 1]['id'];
        }

        if ($request->get_param('banners')) {
            $data['banners'] = BannerProof::all();
        }

        if ($request->get_param('format') === 'csv') {
            $data['csv'] = ConsentLog::toCsv($rows);
        }

        return $this->success($data);
    }

    /**
     * The proofs of one visitor (admin).
     */
    private function findConsent(string $reference): WP_REST_Response|WP_Error
    {
        if (preg_match('/^[a-f0-9]{32}$/D', $reference) !== 1) {
            return $this->error(__('A consent reference is made of 32 characters: digits and letters from a to f.', 'seopulse'), 400);
        }

        $rows = ConsentLog::byConsentId($reference);

        return $this->success([
            'rows' => $rows,
            'banners' => array_intersect_key(BannerProof::all(), array_flip(array_column($rows, 'text_hash'))),
        ]);
    }

    /**
     * Deletes every consent proof (admin).
     *
     * @param WP_REST_Request $request
     * @return WP_REST_Response
     */
    public function delete_consent_log(WP_REST_Request $request): WP_REST_Response
    {
        $deleted = ConsentLog::purgeAll();
        BannerProof::deleteAll();
        // Cached pages still carry the fingerprint of a forgotten banner: they are built again.
        PageCachePurger::purge();

        return $this->success(['deleted' => $deleted]);
    }

    /**
     * Get current analytics/consent settings
     *
     * @param WP_REST_Request $request
     * @return WP_REST_Response
     */
    public function get_settings(WP_REST_Request $request): WP_REST_Response
    {
        $settings = $this->consentManager->getSettings();

        return $this->success($settings);
    }

    /**
     * Update analytics/consent settings
     *
     * @param WP_REST_Request $request
     * @return WP_REST_Response|WP_Error
     */
    public function update_settings(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $params = $request->get_json_params();

        if (empty($params)) {
            return $this->error(__('No settings data provided.', 'seopulse'), 400);
        }

        $errors = $this->consentManager->trackerIdErrors(array_merge($this->consentManager->getSettings(), $params));

        if ($errors !== []) {
            return $this->error(implode(' ', $errors), 400);
        }

        $this->consentManager->saveSettings($params);

        // Return the saved settings
        $settings = $this->consentManager->getSettings();

        return $this->success([
            'settings' => $settings,
            'message' => __('Settings saved successfully.', 'seopulse'),
            'cache_purged' => PageCachePurger::purged(),
        ]);
    }
}
