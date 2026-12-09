<?php

/**
 * REST API controller for Local SEO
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
use SEOPulse\Core\Constants\Options;
use SEOPulse\Modules\LocalSeo\LocalSeoDefaults;
use SEOPulse\Modules\LocalSeo\LocalSeoRenderer;
use SEOPulse\Modules\LocalSeo\LocalSeoValidator;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * LocalSeoController class
 */
class LocalSeoController extends RestController
{
    /**
     * Constructor
     */
    public function __construct()
    {
        $this->rest_base = 'local-seo';
    }

    /** ADM-01: delegable with seopulse_manage_metaseo. */

    protected function capabilityArea(): string

    {

        return 'metaseo';

    }


    /**
     * Registers routes
     *
     * @return void
     */
    public function register_routes(): void
    {
        // GET/POST /seopulse/v1/local-seo/settings
        register_rest_route(
            $this->namespace,
            '/' . $this->rest_base . '/settings',
            [
                [
                    'methods'             => 'GET',
                    'callback'            => [$this, 'get_settings'],
                    'permission_callback' => [$this, 'check_admin_permissions'],
                ],
                [
                    'methods'             => 'POST',
                    'callback'            => [$this, 'update_settings'],
                    'permission_callback' => [$this, 'check_admin_permissions'],
                ],
            ],
        );

        // POST /seopulse/v1/local-seo/preview — JSON-LD built from unsaved settings
        register_rest_route(
            $this->namespace,
            '/' . $this->rest_base . '/preview',
            [
                [
                    'methods'             => 'POST',
                    'callback'            => [$this, 'preview_settings'],
                    'permission_callback' => [$this, 'check_admin_permissions'],
                ],
            ],
        );

        // POST /seopulse/v1/local-seo/test-jsonld
        register_rest_route(
            $this->namespace,
            '/' . $this->rest_base . '/test-jsonld',
            [
                [
                    'methods'             => 'POST',
                    'callback'            => [$this, 'test_jsonld'],
                    'permission_callback' => [$this, 'check_admin_permissions'],
                    'args'                => [
                        'url' => [
                            'type'     => 'string',
                            'required' => true,
                        ],
                    ],
                ],
            ],
        );

        // POST /seopulse/v1/local-seo/geocode — server-side Nominatim lookup
        register_rest_route(
            $this->namespace,
            '/' . $this->rest_base . '/geocode',
            [
                [
                    'methods'             => 'POST',
                    'callback'            => [$this, 'geocode'],
                    'permission_callback' => [$this, 'check_admin_permissions'],
                    'args'                => [
                        'q' => [
                            'type'     => 'string',
                            'required' => true,
                        ],
                    ],
                ],
            ],
        );
    }

    /**
     * Retrieves settings
     *
     * @param WP_REST_Request $request Request
     * @return WP_REST_Response
     */
    public function get_settings(WP_REST_Request $request): WP_REST_Response
    {
        $settings = get_option(Options::LOCAL_SEO, []);

        if (!is_array($settings) || $settings === []) {
            $settings = LocalSeoDefaults::get_default_settings();
        }

        return $this->success(
            [
                'settings' => $settings,
                'warnings' => LocalSeoValidator::get_warnings($settings),
            ],
        );
    }

    /**
     * Updates settings
     *
     * @param WP_REST_Request $request Request
     * @return WP_REST_Response|WP_Error
     */
    public function update_settings(WP_REST_Request $request)
    {
        $params = $request->get_json_params();

        if (!is_array($params)) {
            return $this->error(__('Invalid data format.', 'seopulse'), 400);
        }

        $sanitized = LocalSeoValidator::sanitize_settings($params);
        update_option(Options::LOCAL_SEO, $sanitized);

        /**
         * Fires after the Local SEO settings were saved (flush page caches here).
         *
         * @since 1.9.0
         * @param array<string, mixed> $sanitized Saved settings.
         */
        do_action('seopulse_local_seo_updated', $sanitized);

        return $this->success(
            [
                'message'  => __('Settings saved successfully.', 'seopulse'),
                'settings' => $sanitized,
                'warnings' => LocalSeoValidator::get_warnings($sanitized),
            ],
        );
    }

    /**
     * Builds the JSON-LD that would be printed for the given (unsaved) settings.
     *
     * Same sanitizer and same node builder as the frontend: a single source of truth.
     *
     * @param WP_REST_Request $request Request
     * @return WP_REST_Response|WP_Error
     */
    public function preview_settings(WP_REST_Request $request)
    {
        $params = $request->get_json_params();

        if (!is_array($params)) {
            return $this->error(__('Invalid data format.', 'seopulse'), 400);
        }

        $sanitized = LocalSeoValidator::sanitize_settings($params);

        return $this->success(
            [
                'jsonld'   => LocalSeoRenderer::build_node($sanitized),
                'warnings' => LocalSeoValidator::get_warnings($sanitized),
            ],
        );
    }

    /**
     * Fetches a page and reports the JSON-LD it really contains
     *
     * @param WP_REST_Request $request Request
     * @return WP_REST_Response|WP_Error
     */
    public function test_jsonld(WP_REST_Request $request)
    {
        $url = $request->get_param('url');
        $url = is_string($url) ? esc_url_raw(trim($url)) : '';

        if ($url === '') {
            return $this->error(__('URL is required.', 'seopulse'), 400);
        }

        if (!wp_http_validate_url($url)) {
            return $this->error(__('This URL cannot be tested.', 'seopulse'), 400);
        }

        $same_host = wp_parse_url($url, PHP_URL_HOST) === wp_parse_url(home_url(), PHP_URL_HOST);

        // wp_safe_remote_get() refuses private/loopback addresses (SSRF), except for the site's own host.
        $response = wp_safe_remote_get(
            $url,
            [
                'timeout'             => 10,
                'redirection'         => 3,
                'limit_response_size' => 2 * MB_IN_BYTES,
                'user-agent'          => 'SEOPulse/' . SEOPULSE_VERSION,
                'sslverify'           => $same_host ? (bool) apply_filters('https_local_ssl_verify', true) : true,
            ],
        );

        if (is_wp_error($response)) {
            return $this->error(__('Failed to check URL.', 'seopulse'), 500);
        }

        $code = (int) wp_remote_retrieve_response_code($response);
        if ($code >= 400) {
            return $this->error(
                sprintf(
                    /* translators: %d: HTTP status code */
                    __('The page returned HTTP status %d.', 'seopulse'),
                    $code,
                ),
                400,
            );
        }

        $report = $this->analyse_html(wp_remote_retrieve_body($response));

        if ($report['blocks'] === 0) {
            $message = __('No JSON-LD detected.', 'seopulse');
        } elseif ($report['invalid_blocks'] > 0) {
            $message = sprintf(
                /* translators: 1: number of JSON-LD blocks, 2: number of invalid blocks */
                __('%1$d JSON-LD block(s) detected, %2$d with invalid JSON.', 'seopulse'),
                $report['blocks'],
                $report['invalid_blocks'],
            );
        } else {
            $message = sprintf(
                /* translators: %d: number of JSON-LD blocks */
                __('%d valid JSON-LD block(s) detected on this page.', 'seopulse'),
                $report['blocks'],
            );
        }

        return $this->success(
            [
                'has_jsonld'         => $report['blocks'] > 0,
                'message'            => $message,
                'blocks'             => $report['blocks'],
                'invalid_blocks'     => $report['invalid_blocks'],
                'types'              => $report['types'],
                'duplicate_ids'      => $report['duplicate_ids'],
                'has_local_business' => $report['has_local_business'],
            ],
        );
    }

    /**
     * Geocodes an address through Nominatim (OpenStreetMap), server-side.
     *
     * The request is made from the server so that a proper User-Agent is sent
     * (browsers ignore it) and results can be cached, as the Nominatim usage policy asks.
     *
     * @param WP_REST_Request $request Request
     * @return WP_REST_Response|WP_Error
     */
    public function geocode(WP_REST_Request $request)
    {
        $query = $request->get_param('q');
        $query = is_string($query) ? trim(sanitize_text_field($query)) : '';

        if ($query === '' || strlen($query) > 300) {
            return $this->error(__('Please fill in at least one address field.', 'seopulse'), 400);
        }

        $cache_key = 'seopulse_geo_' . md5(strtolower($query));
        $cached    = get_transient($cache_key);

        if (is_array($cached)) {
            return $this->success($cached);
        }

        $response = wp_safe_remote_get(
            add_query_arg(
                [
                    'q'              => $query,
                    'format'         => 'json',
                    'limit'          => 1,
                    'addressdetails' => 1,
                ],
                'https://nominatim.openstreetmap.org/search',
            ),
            [
                'timeout'    => 10,
                'user-agent' => 'SEOPulse/' . SEOPULSE_VERSION . '; ' . home_url('/'),
                'headers'    => ['Accept-Language' => str_replace('_', '-', get_locale())],
            ],
        );

        if (is_wp_error($response) || (int) wp_remote_retrieve_response_code($response) !== 200) {
            return $this->error(__('An error occurred while searching. Please try again.', 'seopulse'), 502);
        }

        $data   = json_decode(wp_remote_retrieve_body($response), true);
        $first  = is_array($data) && isset($data[0]) && is_array($data[0]) ? $data[0] : null;
        $result = ['found' => false];

        if ($first !== null && isset($first['lat'], $first['lon'])) {
            $address = isset($first['address']) && is_array($first['address']) ? $first['address'] : [];

            $result = [
                'found'   => true,
                'lat'     => (string) $first['lat'],
                'lon'     => (string) $first['lon'],
                'address' => [
                    'locality'     => (string) ($address['city'] ?? $address['town'] ?? $address['village'] ?? ''),
                    'postcode'     => (string) ($address['postcode'] ?? ''),
                    'state'        => (string) ($address['state'] ?? ''),
                    'country_code' => strtoupper((string) ($address['country_code'] ?? '')),
                ],
            ];
        }

        set_transient($cache_key, $result, $result['found'] ? DAY_IN_SECONDS : HOUR_IN_SECONDS);

        return $this->success($result);
    }

    /**
     * Extracts and decodes the JSON-LD blocks of an HTML document.
     *
     * @param string $html HTML source.
     * @return array{blocks: int, invalid_blocks: int, types: string[], duplicate_ids: string[], has_local_business: bool}
     */
    private function analyse_html(string $html): array
    {
        $blocks  = 0;
        $invalid = 0;
        $types   = [];
        $ids     = [];

        if (preg_match_all('#<script\b[^>]*\btype\s*=\s*(["\'])application/ld\+json\1[^>]*>(.*?)</script>#is', $html, $matches) > 0) {
            foreach ($matches[2] as $raw) {
                ++$blocks;

                $data = json_decode(trim($raw), true);

                if (!is_array($data)) {
                    ++$invalid;
                    continue;
                }

                if (isset($data['@graph']) && is_array($data['@graph'])) {
                    $nodes = $data['@graph'];
                } else {
                    $nodes = isset($data[0]) ? $data : [$data];
                }

                foreach ($nodes as $node) {
                    if (!is_array($node)) {
                        continue;
                    }

                    foreach ((array) ($node['@type'] ?? []) as $type) {
                        if (is_string($type)) {
                            $types[] = $type;
                        }
                    }

                    if (isset($node['@id']) && is_string($node['@id']) && isset($node['@type'])) {
                        $ids[] = $node['@id'];
                    }
                }
            }
        }

        $types      = array_values(array_unique($types));
        $duplicates = array_keys(array_filter(array_count_values($ids), static fn (int $count): bool => $count > 1));

        return [
            'blocks'             => $blocks,
            'invalid_blocks'     => $invalid,
            'types'              => $types,
            'duplicate_ids'      => array_map('strval', $duplicates),
            'has_local_business' => !empty(array_intersect($types, LocalSeoValidator::local_business_types())),
        ];
    }
}
