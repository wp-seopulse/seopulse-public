<?php

/**
 * REST API: which other contents use the same focus keywords (anti-cannibalisation).
 *
 * GET /seopulse/v1/keywords/usage?post_id=123&keywords[]=main&keywords[]=second
 *
 * Authentication is the WordPress REST cookie with its nonce (X-WP-Nonce, added by apiFetch);
 * without a valid nonce the request is anonymous and refused. The user needs `edit_posts` and
 * must be able to edit the content asked about. The keywords come from the request, so unsaved
 * keywords of the editor can be checked; contents the user cannot edit are only counted.
 *
 * @package SEOPulse\Api
 * @since 1.9.5
 */

declare(strict_types=1);

namespace SEOPulse\Api\Content;

if (!defined('ABSPATH')) {
    exit;
}

use SEOPulse\Core\Abstracts\RestController;
use SEOPulse\Modules\Content\KeywordIndex;
use SEOPulse\Modules\Content\KeywordUsageFinder;
use SEOPulse\Modules\I18n\FocusKeywordLocalization;
use SEOPulse\Modules\I18n\LanguageDetector;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

class KeywordUsageController extends RestController
{
    private const MAX_KEYWORDS       = 10;
    private const MAX_KEYWORD_LENGTH = 100;

    public function __construct()
    {
        $this->rest_base = 'keywords';
    }

    public function register_routes(): void
    {
        register_rest_route(
            $this->namespace,
            '/' . $this->rest_base . '/usage',
            [
                [
                    'methods'             => 'GET',
                    'callback'            => [$this, 'get_usage'],
                    'permission_callback' => [$this, 'check_post_permissions'],
                    'args'                => [
                        'post_id'  => [
                            'required'          => true,
                            'type'              => 'integer',
                            'sanitize_callback' => 'absint',
                            'validate_callback' => static fn ($value): bool => is_numeric($value) && (int) $value > 0,
                        ],
                        'keywords' => [
                            'required'          => true,
                            'type'              => 'array',
                            'items'             => ['type' => 'string'],
                            'sanitize_callback' => [self::class, 'sanitizeKeywords'],
                        ],
                    ],
                ],
            ],
        );
    }

    /**
     * edit_posts, and the right to edit the content asked about.
     *
     * @return bool|WP_Error
     */
    public function check_post_permissions(WP_REST_Request $request)
    {
        $allowed = $this->check_permissions($request);
        if (is_wp_error($allowed)) {
            return $allowed;
        }

        $postId = (int) $request->get_param('post_id');
        if ($postId > 0 && !current_user_can('edit_post', $postId)) {
            return new WP_Error(
                'rest_forbidden',
                __('You do not have permission to check this content.', 'seopulse'),
                ['status' => 403],
            );
        }

        return true;
    }

    /**
     * Trimmed, non-empty, bounded keywords.
     *
     * @param mixed $value
     * @return list<string>
     */
    public static function sanitizeKeywords($value): array
    {
        $out = [];
        foreach ((array) $value as $keyword) {
            if (!is_scalar($keyword)) {
                continue;
            }
            $keyword = trim(sanitize_text_field((string) $keyword));
            if ($keyword === '') {
                continue;
            }
            $out[] = mb_substr($keyword, 0, self::MAX_KEYWORD_LENGTH);
            if (count($out) >= self::MAX_KEYWORDS) {
                break;
            }
        }

        return $out;
    }

    /**
     * @return WP_REST_Response|WP_Error
     */
    public function get_usage(WP_REST_Request $request)
    {
        $postId = (int) $request->get_param('post_id');

        if (get_post($postId) === null) {
            return new WP_Error('seopulse_not_found', __('Content not found.', 'seopulse'), ['status' => 404]);
        }

        $keywords = self::sanitizeKeywords($request->get_param('keywords'));

        $data = KeywordUsageFinder::forSite()->find(
            $postId,
            $keywords,
            FocusKeywordLocalization::meta_key(LanguageDetector::for_post($postId)),
            KeywordUsageFinder::translationsOf($postId),
        );

        $response = new WP_REST_Response(
            [
                'indexReady' => KeywordIndex::isReady(),
                'blocking'   => $data['blocking'],
                'warnings'   => $data['warnings'],
                'results'    => $data['results'],
            ],
        );
        $response->header('Cache-Control', 'no-store');

        return $response;
    }
}
