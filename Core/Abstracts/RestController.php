<?php

/**
 * Abstract class for REST API controllers
 *
 * @package SEOPulse\Core\Abstracts
 * @since 1.0.0
 */

declare(strict_types=1);

namespace SEOPulse\Core\Abstracts;

if (!defined('ABSPATH')) {
    exit;
}

use SEOPulse\Core\Contracts\ExecuteHooks;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use SEOPulse\Core\Security\Capabilities;

/**
 * Abstract RestController class
 *
 * Implements ExecuteHooks for auto-registration via the Kernel.
 * The hooks() method registers register_routes() on rest_api_init.
 */
abstract class RestController implements ExecuteHooks
{
    /**
     * API namespace
     *
     * @var string
     */
    protected string $namespace = 'seopulse/v1';

    /**
     * Base route
     *
     * @var string
     */
    protected string $rest_base = '';

    /**
     * Registers WordPress hooks (rest_api_init)
     *
     * @return void
     */
    public function hooks(): void
    {
        add_action('rest_api_init', [$this, 'register_routes']);
    }

    /**
     * Registers routes
     *
     * @return void
     */
    abstract public function register_routes(): void;

    /**
     * Checks permissions (edit_posts level)
     *
     * Suitable for content-level operations (analysis, meta editing).
     *
     * @param WP_REST_Request $request Request
     * @return bool|WP_Error
     */
    public function check_permissions(WP_REST_Request $request)
    {
        // By default: the user must be able to edit posts
        if (!current_user_can('edit_posts')) {
            return new WP_Error(
                'rest_forbidden',
                __('You do not have permission to perform this action.', 'seopulse'),
                ['status' => 403],
            );
        }

        return true;
    }

    /**
     * Checks that the user can edit the post targeted by the route (`post_id` parameter)
     *
     * Stricter than check_permissions(): a Contributor holds `edit_posts` but must not read the
     * title, excerpt, image or SEO settings of content they cannot edit (other authors' drafts,
     * private posts). A post that does not exist is let through so the handler answers 404.
     *
     * @since 1.9.6
     *
     * @param WP_REST_Request $request Request
     * @return bool|WP_Error
     */
    public function check_edit_post_permission(WP_REST_Request $request)
    {
        $base = $this->check_permissions($request);
        if ($base instanceof WP_Error) {
            return $base;
        }

        $post_id = (int) $request->get_param('post_id');
        if ($post_id > 0 && get_post($post_id) instanceof \WP_Post && !current_user_can('edit_post', $post_id)) {
            return new WP_Error(
                'rest_forbidden',
                __('You do not have permission to perform this action.', 'seopulse'),
                ['status' => 403],
            );
        }

        return true;
    }

    /**
     * Capability area of this controller's admin routes (see Capabilities::AREAS).
     *
     * Controllers whose screen can be delegated to another role override this; the default is
     * the strictest area, so a new controller is never accidentally delegable.
     */
    protected function capabilityArea(): string
    {
        return 'settings';
    }

    /**
     * Checks admin-level permissions (the controller's seopulse_manage_* capability, held by every administrator)
     *
     * Suitable for settings, tools, migration, and analytics configuration.
     * Subclasses should reference this as their permission_callback for admin routes.
     *
     * @param WP_REST_Request $request Request
     * @return bool|WP_Error
     */
    public function check_admin_permissions(WP_REST_Request $request)
    {
        if (!Capabilities::can($this->capabilityArea())) {
            return new WP_Error(
                'rest_forbidden',
                __('You do not have permission to manage plugin settings.', 'seopulse'),
                ['status' => 403],
            );
        }

        return true;
    }

    /**
     * Verifies the nonce
     *
     * @param WP_REST_Request $request Request
     * @return bool
     */
    protected function verify_nonce(WP_REST_Request $request): bool
    {
        $nonce = $request->get_header('X-WP-Nonce');

        if (empty($nonce)) {
            return false;
        }

        // wp_verify_nonce() returns 1, 2 or false: normalize to a strict boolean.
        return false !== wp_verify_nonce($nonce, 'wp_rest');
    }

    /**
     * Returns a success response
     *
     * @param mixed $data Data
     * @param int $status HTTP code
     * @return WP_REST_Response
     */
    protected function success($data, int $status = 200): WP_REST_Response
    {
        return new WP_REST_Response(
            [
                'success' => true,
                'data'    => $data,
            ],
            $status,
        );
    }

    /**
     * Returns an error response
     *
     * @param string $message Error message
     * @param int $status HTTP code
     * @param array $data Additional data
     * @param string $code Machine-readable error code (defaults to the historical 'seopulse_error')
     * @return WP_Error
     */
    protected function error(string $message, int $status = 400, array $data = [], string $code = 'seopulse_error'): WP_Error
    {
        return new WP_Error(
            $code,
            $message,
            array_merge(['status' => $status], $data),
        );
    }
}
