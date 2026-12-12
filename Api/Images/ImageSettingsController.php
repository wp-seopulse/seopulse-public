<?php

/**
 * REST API controller for the Images page settings.
 *
 * One route reads and saves everything the page shows: the Image SEO settings (the `seopulse_images`
 * option) and the two attachment page switches (kept in the Tools preferences).
 *
 * @package SEOPulse\Api\Images
 * @since 2.1.1
 */

declare(strict_types=1);

namespace SEOPulse\Api\Images;

if (!defined('ABSPATH')) {
    exit;
}

use SEOPulse\Core\Abstracts\RestController;
use SEOPulse\Core\Settings\Preferences;
use SEOPulse\Services\ImageSettings;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * ImageSettingsController class
 *
 * Endpoints:
 *  GET   /seopulse/v1/images/settings — settings of the Images page
 *  POST  /seopulse/v1/images/settings — save them (any group may be left out)
 */
class ImageSettingsController extends RestController
{
    public function __construct()
    {
        $this->rest_base = 'images';
    }

    /** Delegable with seopulse_manage_metaseo, like the other image routes. */
    protected function capabilityArea(): string
    {
        return 'metaseo';
    }

    /**
     * Register REST API routes
     */
    public function register_routes(): void
    {
        register_rest_route(
            $this->namespace,
            '/' . $this->rest_base . '/settings',
            [
                [
                    'methods'             => WP_REST_Server::READABLE,
                    'callback'            => [$this, 'get_settings'],
                    'permission_callback' => [$this, 'check_admin_permissions'],
                ],
                [
                    'methods'             => WP_REST_Server::CREATABLE,
                    'callback'            => [$this, 'save_settings'],
                    'permission_callback' => [$this, 'check_admin_permissions'],
                ],
            ],
        );
    }

    /**
     * Settings of the page.
     */
    public function get_settings(WP_REST_Request $request): WP_REST_Response
    {
        return $this->success(self::payload());
    }

    /**
     * Saves the settings sent and returns the settings as saved.
     *
     * @return WP_REST_Response|\WP_Error
     */
    public function save_settings(WP_REST_Request $request)
    {
        $params = $request->get_json_params();

        if (empty($params) || !is_array($params)) {
            return $this->error(__('Invalid request body.', 'seopulse'), 400);
        }

        ImageSettings::save($params);

        if (isset($params['attachment']) && is_array($params['attachment'])) {
            Preferences::update(array_intersect_key(
                $params['attachment'],
                array_flip(['redirect_attachment_pages', 'redirect_attachment_to_file']),
            ));
        }

        return $this->success(self::payload());
    }

    /**
     * What the page needs: the three Image SEO groups and the attachment page switches.
     *
     * @return array<string, mixed>
     */
    public static function payload(): array
    {
        $prefs = Preferences::get();

        return [
            'upload'     => ImageSettings::get()['upload'],
            'display'    => ImageSettings::get()['display'],
            'diagnostic' => ImageSettings::get()['diagnostic'],
            'attachment' => [
                'redirect_attachment_pages'   => !empty($prefs['redirect_attachment_pages']),
                'redirect_attachment_to_file' => !empty($prefs['redirect_attachment_to_file']),
            ],
        ];
    }
}
