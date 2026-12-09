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
    exit;
}

use SEOPulse\Core\Abstracts\RestController;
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
        register_rest_route(
            $this->namespace,
            '/' . $this->rest_base . '/settings',
            [
                [
                    'methods'             => 'GET',
                    'callback'            => [$this, 'get_settings'],
                    'permission_callback' => [$this, 'check_admin_permissions'],
                ],
            ],
        );

        // POST /seopulse/v1/analytics/settings
        register_rest_route(
            $this->namespace,
            '/' . $this->rest_base . '/settings',
            [
                [
                    'methods'             => 'POST',
                    'callback'            => [$this, 'update_settings'],
                    'permission_callback' => [$this, 'check_admin_permissions'],
                ],
            ],
        );
    }

    /**
     * Registers the consent log routes (called from register_routes()).
     *
     * @return void
     */
    private function register_consent_log_routes(): void
    {
        // POST /seopulse/v1/analytics/consent — public by design: the banner runs for anonymous visitors on cached pages (no nonce).
        // The handler validates the payload strictly, rate-limits and only stores when logging is enabled.
        register_rest_route(
            $this->namespace,
            '/' . $this->rest_base . '/consent',
            [
                'methods'             => 'POST',
                'callback'            => [$this, 'log_consent'],
                'permission_callback' => '__return_true',
            ],
        );

        register_rest_route(
            $this->namespace,
            '/' . $this->rest_base . '/consent-log',
            [
                [
                    'methods'             => 'GET',
                    'callback'            => [$this, 'get_consent_log'],
                    'permission_callback' => [$this, 'check_admin_permissions'],
                ],
                [
                    'methods'             => 'DELETE',
                    'callback'            => [$this, 'delete_consent_log'],
                    'permission_callback' => [$this, 'check_admin_permissions'],
                ],
            ],
        );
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

        $entry = ConsentLog::normalize((array) $request->get_json_params());

        if ($entry === null) {
            return $this->error(__('Invalid consent payload.', 'seopulse'), 400);
        }

        return $this->success(['logged' => ConsentLog::record($entry, $settings)]);
    }

    /**
     * Per-address rate limit (hashed, never stored in the log).
     */
    private function consentLogAllowedNow(): bool
    {
        $address = isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash((string) $_SERVER['REMOTE_ADDR'])) : '';
        $key     = 'seopulse_cl_' . substr(hash('sha256', $address . wp_salt()), 0, 24);
        $count   = (int) get_transient($key);

        if ($count >= ConsentLog::RATE_LIMIT) {
            return false;
        }

        set_transient($key, $count + 1, MINUTE_IN_SECONDS);

        return true;
    }

    /**
     * Lists consent proofs (admin). `?format=csv` returns a CSV string of the page.
     *
     * @param WP_REST_Request $request
     * @return WP_REST_Response
     */
    public function get_consent_log(WP_REST_Request $request): WP_REST_Response
    {
        $per_page = max(1, min(1000, (int) ($request->get_param('per_page') ?: 50)));
        $page     = max(1, (int) ($request->get_param('page') ?: 1));
        $rows     = ConsentLog::recent($per_page, ($page - 1) * $per_page);

        $data = [
            'total' => ConsentLog::count(),
            'rows'  => $rows,
        ];

        if ($request->get_param('format') === 'csv') {
            $data['csv'] = ConsentLog::toCsv($rows);
        }

        return $this->success($data);
    }

    /**
     * Deletes every consent proof (admin).
     *
     * @param WP_REST_Request $request
     * @return WP_REST_Response
     */
    public function delete_consent_log(WP_REST_Request $request): WP_REST_Response
    {
        return $this->success(['deleted' => ConsentLog::purgeAll()]);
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
            return $this->error(
                __('No settings data provided.', 'seopulse'),
                400,
            );
        }

        $this->consentManager->saveSettings($params);

        // Return the saved settings
        $settings = $this->consentManager->getSettings();

        return $this->success(
            [
                'settings' => $settings,
                'message'  => __('Settings saved successfully.', 'seopulse'),
            ],
        );
    }
}
