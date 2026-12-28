<?php

/**
 * admin-ajax fallback for the SEOPulse REST API.
 *
 * Some hosts and security plugins block /wp-json/. The scripts of SEOPulse then replay a failed request
 * through admin-ajax.php (action `seopulse_rest`, see assets/js/seopulse-rest-fallback.js), and this class
 * dispatches it on the server as a normal REST request: same routes, same arguments validation, same
 * permission callbacks. Only the `seopulse/v1` namespace is reachable this way, only by a logged-in user
 * holding a valid `wp_rest` nonce.
 *
 * Turn it off with `add_filter( 'seopulse_rest_ajax_fallback', '__return_false' )`.
 *
 * @package SEOPulse
 * @since   2.0.0
 */

declare(strict_types=1);

namespace SEOPulse\Core\Rest;

if (!defined('ABSPATH')) {
    exit();
}

final class AjaxFallback
{
    public const ACTION = 'seopulse_rest';
    public const NAMESPACE = '/seopulse/v1';
    public const SCRIPT = 'assets/js/seopulse-rest-fallback.js';

    private const METHODS = ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'];

    private static bool $printed = false;

    /**
     * Hooks the handler and the inline script. Called once at boot.
     */
    public static function register(): void
    {
        add_action('wp_ajax_' . self::ACTION, [self::class, 'handle']);

        // The script is printed after `wp-api-fetch`, so only where that script is loaded.
        foreach (['admin_enqueue_scripts', 'wp_enqueue_scripts', 'enqueue_block_editor_assets'] as $hook) {
            add_action($hook, [self::class, 'attach_script'], 20);
        }
        add_action('elementor/editor/before_enqueue_scripts', [self::class, 'attach_script'], 20);
    }

    /**
     * Whether the fallback is on.
     */
    public static function enabled(): bool
    {
        return (bool) apply_filters('seopulse_rest_ajax_fallback', true);
    }

    /**
     * Prints the settings and the middleware after `wp-api-fetch`.
     */
    public static function attach_script(): void
    {
        if (self::$printed || !self::enabled() || !is_user_logged_in() || !current_user_can('edit_posts')) {
            return;
        }

        $file = SEOPULSE_PLUGIN_DIR . self::SCRIPT;

        if (!is_readable($file)) {
            return;
        }

        $config = [
            'url' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('wp_rest'),
        ];

        $inline =
            'window.seopulseRestFallback = ' . wp_json_encode($config) . ";\n" . (string) file_get_contents($file);

        if (wp_add_inline_script('wp-api-fetch', $inline, 'after')) {
            self::$printed = true;
        }
    }

    /**
     * Normalises the route: it must belong to seopulse/v1 and contain no path trick.
     *
     * @return string|null The route, or null when it is refused.
     */
    public static function clean_route(string $route): ?string
    {
        $route = '/' . ltrim(trim($route), '/');

        if (
            str_contains($route, '..') ||
            str_contains($route, '\\') ||
            str_contains($route, '?') ||
            str_contains($route, '#')
        ) {
            return null;
        }

        if ($route !== self::NAMESPACE && !str_starts_with($route, self::NAMESPACE . '/')) {
            return null;
        }

        return rtrim($route, '/');
    }

    /**
     * Upper-cases the method and keeps it only when REST knows it.
     */
    public static function clean_method(string $method): ?string
    {
        $method = strtoupper(trim($method));

        return in_array($method, self::METHODS, true) ? $method : null;
    }

    /**
     * Decodes a JSON object sent as a string. Anything else gives an empty array.
     *
     * @return array<string|int, mixed>
     */
    public static function decode_object(string $json): array
    {
        if ('' === $json) {
            return [];
        }

        $data = json_decode($json, true);

        return is_array($data) ? $data : [];
    }

    /**
     * admin-ajax handler: dispatches the request and sends the REST response as JSON, with its status.
     */
    public static function handle(): void
    {
        if (!self::enabled()) {
            self::fail('rest_ajax_disabled', __('The admin-ajax fallback is disabled.', 'seopulse'), 403);
        }

        if (false === check_ajax_referer('wp_rest', '_wpnonce', false)) {
            self::fail('rest_cookie_invalid_nonce', __('Cookie check failed', 'seopulse'), 403);
        }

        // phpcs:disable WordPress.Security.NonceVerification.Missing -- checked above.
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- validated by the callee.
        $route = self::clean_route(isset($_POST['route']) ? (string) wp_unslash($_POST['route']) : '');
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- validated by the callee.
        $method = self::clean_method(isset($_POST['method']) ? (string) wp_unslash($_POST['method']) : 'GET');
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- validated by the callee.
        $query = self::decode_object(isset($_POST['query']) ? (string) wp_unslash($_POST['query']) : '');
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- validated by the callee.
        $body = self::decode_object(isset($_POST['body']) ? (string) wp_unslash($_POST['body']) : '');
        // phpcs:enable

        if (null === $route || null === $method) {
            self::fail('rest_no_route', __('No route was found matching the URL and request method.', 'seopulse'), 404);
        }

        $request = new \WP_REST_Request($method, $route);
        $request->set_query_params($query);

        if ([] !== $body && 'GET' !== $method) {
            $request->set_header('content-type', 'application/json');
            $request->set_body((string) wp_json_encode($body));
            $request->set_body_params($body);
        }

        $response = rest_do_request($request);
        $server = rest_get_server();
        $data = $server->response_to_data($response, false);

        wp_send_json($data, $response->get_status());
    }

    /**
     * Sends a REST-shaped error and stops.
     */
    private static function fail(string $code, string $message, int $status): void
    {
        wp_send_json(['code' => $code, 'message' => $message, 'data' => ['status' => $status]], $status);
    }
}
