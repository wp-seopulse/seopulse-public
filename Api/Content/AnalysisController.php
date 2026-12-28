<?php

/**
 * REST API controller for SEO analysis
 *
 * @package SEOPulse\Api
 * @since 1.0.0
 */

declare(strict_types=1);

namespace SEOPulse\Api\Content;

if (!defined('ABSPATH')) {
    exit();
}

use SEOPulse\Core\Abstracts\RestController;
use SEOPulse\Core\Constants\PostMeta;
use SEOPulse\Core\Logger;
use SEOPulse\Core\Security\EditorAccess;
use SEOPulse\Modules\Content\KeywordStemming;
use SEOPulse\Modules\Content\KeywordUsageFinder;
use SEOPulse\Modules\Content\LinkSuggester;
use SEOPulse\Modules\Content\ScoreCap;
use SEOPulse\Modules\I18n\FocusKeywordLocalization;
use SEOPulse\Modules\I18n\LanguageDetector;
use SEOPulse\Services\CacheManager;
use SEOPulse\Services\DashboardSummary;
use SEOPulse\Services\ScoreCalculator;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

use function SEOPulse\seopulse_get_service;

/**
 * AnalysisController class
 */
class AnalysisController extends RestController
{
    /**
     * Score calculator
     *
     * @var ScoreCalculator
     */
    private ScoreCalculator $score_calculator;

    /**
     * Cache manager
     *
     * @var CacheManager
     */
    private CacheManager $cache;

    /**
     * Constructor
     */
    public function __construct()
    {
        $this->rest_base = 'analyze';
        $this->score_calculator = new ScoreCalculator();
        $this->cache = new CacheManager();
    }

    /**
     * The analysis routes need the right to edit and a role that is not blocked from the content analysis.
     *
     * @param WP_REST_Request $request Request
     * @return bool|WP_Error
     */
    public function check_permissions(WP_REST_Request $request)
    {
        $allowed = parent::check_permissions($request);

        if (true !== $allowed) {
            return $allowed;
        }

        if (!EditorAccess::can(EditorAccess::ANALYSIS)) {
            return new WP_Error('rest_forbidden', __('Your role cannot use the content analysis.', 'seopulse'), [
                'status' => 403,
            ]);
        }

        return true;
    }

    /**
     * Registers routes
     *
     * @return void
     */
    public function register_routes(): void
    {
        // GET /seopulse/v1/analyze/rules/{post_id}
        // Rules of the instant analysis for one content (language, word lists, stemming): add-ons run the shared
        // browser engine (window.SEOPulse.analysis) with them, so they never keep a table of their own.
        register_rest_route($this->namespace, '/' . $this->rest_base . '/rules/(?P<post_id>\d+)', [
            [
                'methods' => 'GET',
                'callback' => [$this, 'get_analysis_rules'],
                'permission_callback' => [$this, 'check_edit_post_permission'],
                'args' => [
                    'post_id' => [
                        'required' => true,
                        'type' => 'integer',
                        'sanitize_callback' => 'absint',
                    ],
                ],
            ],
        ]);

        // POST /seopulse/v1/analyze
        register_rest_route($this->namespace, '/' . $this->rest_base, [
            [
                'methods' => 'POST',
                'callback' => [$this, 'analyze_post'],
                'permission_callback' => [$this, 'check_permissions'],
                'args' => $this->get_analyze_args(),
            ],
        ]);

        // GET /seopulse/v1/analyze/{post_id}
        register_rest_route($this->namespace, '/' . $this->rest_base . '/(?P<post_id>\d+)', [
            [
                'methods' => 'GET',
                'callback' => [$this, 'get_cached_analysis'],
                'permission_callback' => [$this, 'check_permissions'],
                'args' => [
                    'post_id' => [
                        'required' => true,
                        'type' => 'integer',
                        'validate_callback' => function ($param) {
                            return is_numeric($param) && $param > 0;
                        },
                    ],
                ],
            ],
        ]);

        // GET /seopulse/v1/analyze/{post_id}/internal-links
        register_rest_route($this->namespace, '/' . $this->rest_base . '/(?P<post_id>\d+)/internal-links', [
            [
                'methods' => 'GET',
                'callback' => [$this, 'get_internal_link_suggestions'],
                'permission_callback' => [$this, 'check_permissions'],
                'args' => [
                    'post_id' => [
                        'required' => true,
                        'type' => 'integer',
                        'validate_callback' => function ($param) {
                            return is_numeric($param) && $param > 0;
                        },
                    ],
                    'keyword' => [
                        'required' => false,
                        'type' => 'string',
                        'default' => '',
                        'sanitize_callback' => 'sanitize_text_field',
                    ],
                    'keywords' => [
                        'required' => false,
                        'type' => 'array',
                        'items' => ['type' => 'string'],
                    ],
                    'types' => [
                        'required' => false,
                        'type' => 'array',
                        'items' => ['type' => 'string'],
                    ],
                    'per_type' => [
                        'required' => false,
                        'type' => 'integer',
                        'default' => 0,
                        'validate_callback' => function ($param) {
                            return is_numeric($param) && $param >= 0 && $param <= 20;
                        },
                    ],
                    'linked_urls' => [
                        'required' => false,
                        'type' => 'array',
                        'items' => ['type' => 'string'],
                    ],
                    'limit' => [
                        'required' => false,
                        'type' => 'integer',
                        'default' => 5,
                        'validate_callback' => function ($param) {
                            return is_numeric($param) && $param > 0 && $param <= 20;
                        },
                    ],
                ],
            ],
        ]);
    }

    /**
     * Arguments for the analyze endpoint
     *
     * @return array
     */
    private function get_analyze_args(): array
    {
        return [
            'post_id' => [
                'required' => true,
                'type' => 'integer',
                'validate_callback' => function ($param) {
                    return is_numeric($param) && $param > 0;
                },
            ],
            'force_refresh' => [
                'required' => false,
                'type' => 'boolean',
                'default' => false,
            ],
            'focus_keyword' => [
                'required' => false,
                'type' => 'string',
                'default' => '',
                'sanitize_callback' => 'sanitize_text_field',
                'description' =>
                    'Deprecated: use focus_keywords array instead (single keyword only, kept for backwards '
                        . 'compatibility)',
            ],
            'focus_keywords' => [
                'required' => false,
                'type' => 'array',
                'default' => [],
                'description' => 'Multi-keyword support (v3.0+): array of keywords to analyze',
                'items' => [
                    'type' => 'string',
                    'sanitize_callback' => 'sanitize_text_field',
                ],
            ],
            'content' => [
                'required' => false,
                'type' => 'string',
                'default' => '',
            ],
            'title' => [
                'required' => false,
                'type' => 'string',
                'default' => '',
                'sanitize_callback' => 'sanitize_text_field',
            ],
            'meta_description' => [
                'required' => false,
                'type' => 'string',
                'default' => '',
                'sanitize_callback' => 'sanitize_text_field',
            ],
            'slug' => [
                'required' => false,
                'type' => 'string',
                'default' => '',
                'sanitize_callback' => 'sanitize_title',
                'description' => 'Unsaved slug of the editor (the slug check reads it, like the instant analysis does)',
            ],
        ];
    }

    /**
     * Analyzes a post
     *
     * @param WP_REST_Request $request Request
     * @return WP_REST_Response|WP_Error
     */
    public function analyze_post(WP_REST_Request $request)
    {
        $post_id = $request->get_param('post_id');
        $force_refresh = $request->get_param('force_refresh');
        $focus_keyword = $request->get_param('focus_keyword'); // Legacy single keyword
        $focus_keywords = $request->get_param('focus_keywords'); // NEW: array of keywords
        $live_content = $request->get_param('content');
        $live_title = $request->get_param('title');
        $live_meta_description = $request->get_param('meta_description');
        $live_slug = $request->get_param('slug');

        // Retrieve the post
        $post = get_post($post_id);
        if (!$post) {
            return $this->error(__('Post not found.', 'seopulse'), 404);
        }

        // Check post-specific permissions
        if (!current_user_can('edit_post', $post_id)) {
            return $this->error(__('You do not have permission to analyze this post.', 'seopulse'), 403);
        }

        // Handle multi-keyword support (v3.0+) with backwards compatibility
        if (!empty($focus_keywords) && is_array($focus_keywords)) {
            // NEW: focus_keywords array provided
            $keywords_to_save = array_filter(array_map('sanitize_text_field', $focus_keywords));

            // Validate keyword format (min 2 chars, max 50 chars)
            foreach ($keywords_to_save as $kw) {
                $len = mb_strlen($kw);
                if ($len < 2 || $len > 50) {
                    return $this->error(__('Each focus keyword must be between 2 and 50 characters.', 'seopulse'), 400);
                }
            }

            // Remove duplicates (case-insensitive)
            $seen = [];
            $unique = [];
            foreach ($keywords_to_save as $kw) {
                $lower = mb_strtolower($kw);
                if (!isset($seen[$lower])) {
                    $seen[$lower] = true;
                    $unique[] = $kw;
                }
            }
            $keywords_to_save = $unique;

            if (!empty($keywords_to_save)) {
                FocusKeywordLocalization::save($post_id, array_values($keywords_to_save));
            }
        } elseif ($focus_keyword !== '' && $focus_keyword !== null) {
            // LEGACY: single keyword provided - convert to array
            $keywords_to_save = [sanitize_text_field($focus_keyword)];
            FocusKeywordLocalization::save($post_id, $keywords_to_save);
        }

        // Override post data with live editor content so analyzers
        // see the unsaved Gutenberg state instead of stale DB data.
        if (!empty($live_content)) {
            $post->post_content = wp_kses_post($live_content);
        }
        if (!empty($live_title)) {
            $post->post_title = $live_title;
        }
        if (is_string($live_slug) && $live_slug !== '') {
            $post->post_name = $live_slug;
        }

        // Persist live meta description so MetaAnalyzer picks it up.
        if ($live_meta_description !== '' && $live_meta_description !== null) {
            $meta_seo = get_post_meta($post_id, PostMeta::META_SEO, true);
            if (!is_array($meta_seo)) {
                $meta_seo = [];
            }
            $meta_seo['description'] = $live_meta_description;
            update_post_meta($post_id, PostMeta::META_SEO, $meta_seo);
        }

        // Check cache (unless force_refresh)
        if (!$force_refresh) {
            $cached = $this->cache->get_analysis($post_id);
            if ($cached !== null) {
                return $this->success([
                    'post_id' => $post_id,
                    'analysis' => $cached,
                    'cached' => true,
                    'timestamp' => time(),
                    'language' => LanguageDetector::for_post($post_id),
                ]);
            }
        }

        // Run the analysis
        try {
            $analysis = $this->score_calculator->calculate($post);

            // Cache the result
            $this->cache->set_analysis($post_id, $analysis);

            // Save in post meta for history
            $this->save_analysis_meta($post_id, $analysis);

            return $this->success([
                'post_id' => $post_id,
                'analysis' => $analysis,
                'cached' => false,
                'timestamp' => time(),
                'language' => LanguageDetector::for_post($post_id),
            ]);
        } catch (\Throwable $e) {
            // Throwable, not Exception: a PHP Error (TypeError...) would otherwise end as a bare HTTP 500.
            $logger = seopulse_get_service('Logger');
            if ($logger instanceof Logger) {
                $logger->error('Analysis failed', [
                    'post_id' => $post_id,
                    'error' => $e->getMessage(),
                    'where' => basename($e->getFile()) . ':' . $e->getLine(),
                ]);
            }

            return $this->error(
                sprintf(
                    /* translators: %s: error message */
                    __('Analysis failed: %s', 'seopulse'),
                    $e->getMessage(),
                ),
                500,
            );
        }
    }

    /**
     * Rules of the instant analysis for one content, as `AnalysisRules::export()` builds them.
     *
     * `rules` is null when the content analysis module is off or the role is blocked from it: the caller then
     * keeps the server analysis only.
     *
     * @param WP_REST_Request $request Request
     * @return WP_REST_Response|WP_Error
     */
    public function get_analysis_rules(WP_REST_Request $request)
    {
        // Post 0: a content not saved yet. The rules then carry no language, as for a new post in the editor.
        $post_id = (int) $request->get_param('post_id');
        $post = $post_id > 0 ? get_post($post_id) : null;
        $analyzer = \SEOPulse\seopulse()->get_module('content_analyzer');

        if ($post_id > 0 && !($post instanceof \WP_Post)) {
            return $this->error(__('Post not found.', 'seopulse'), 404);
        }

        if (!($analyzer instanceof \SEOPulse\Modules\Content\ContentAnalyzer)) {
            return $this->success(['rules' => null]);
        }

        return $this->success([
            'rules' => \SEOPulse\Modules\Content\AnalysisRules::export(
                $analyzer->getConfig(),
                $post instanceof \WP_Post ? $post : null,
            ),
        ]);
    }

    /**
     * Retrieves cached analysis
     *
     * @param WP_REST_Request $request Request
     * @return WP_REST_Response|WP_Error
     */
    public function get_cached_analysis(WP_REST_Request $request)
    {
        $post_id = $request->get_param('post_id');

        $post = get_post($post_id);
        if (!$post) {
            return $this->error(__('Post not found.', 'seopulse'), 404);
        }

        $cached = $this->cache->get_analysis($post_id);

        // No saved analysis yet is a normal state (first time the content is opened), not an error: answering 404
        // put a red "Not Found" line in the browser console every time. The editor reads `analysis: null` as "none".
        if ($cached === null) {
            return $this->success([
                'post_id' => $post_id,
                'analysis' => null,
                'cached' => false,
            ]);
        }

        return $this->success([
            'post_id' => $post_id,
            'analysis' => $cached,
            'cached' => true,
        ]);
    }

    /**
     * Returns internal link suggestions based on the focus keyword.
     *
     * Searches published posts/pages (excluding the current post) whose
     * title or content contain the keyword, ordered by relevance.
     *
     * @param WP_REST_Request $request Request
     * @return WP_REST_Response|WP_Error
     */
    public function get_internal_link_suggestions(WP_REST_Request $request)
    {
        $post_id = (int) $request->get_param('post_id');
        $post = get_post($post_id);

        if (!($post instanceof \WP_Post)) {
            return new WP_Error('seopulse_not_found', __('Content not found.', 'seopulse'), ['status' => 404]);
        }

        // Keywords: the `keywords` list, else the single `keyword` (one entry, commas are variants), else those saved
        // with the content.
        $keywords = KeywordUsageController::sanitizeKeywords($request->get_param('keywords'));
        if ($keywords === []) {
            $keywords = KeywordUsageController::sanitizeKeywords([(string) $request->get_param('keyword')]);
        }
        if ($keywords === []) {
            $saved = get_post_meta($post_id, PostMeta::FOCUS_KEYWORDS, true);
            $keywords = KeywordUsageController::sanitizeKeywords(
                is_array($saved) ? $saved : [(string) get_post_meta($post_id, PostMeta::FOCUS_KEYWORD, true)],
            );
        }

        if ($keywords === []) {
            return $this->success([
                'suggestions' => [],
                'keyword' => '',
                'keywords' => [],
            ]);
        }

        $limit = max(1, min(20, (int) $request->get_param('limit')));
        $linked = array_values(
            array_filter(
                array_map(
                    static fn($url): string => is_scalar($url) ? esc_url_raw((string) $url) : '',
                    (array) $request->get_param('linked_urls'),
                ),
            ),
        );

        $types = array_values(
            array_filter(
                array_map(
                    static fn($t): string => is_scalar($t) ? sanitize_key((string) $t) : '',
                    (array) $request->get_param('types'),
                ),
            ),
        );
        $suggester = LinkSuggester::forSite($types);
        $suggestions = $suggester->suggest(
            $post_id,
            $keywords,
            (string) $post->post_content,
            $linked,
            $limit,
            KeywordUsageFinder::translationsOf($post_id),
            KeywordStemming::languageFor($post),
            home_url(),
            (int) $request->get_param('per_type'),
        );

        $out = [];
        foreach ($suggestions as $row) {
            $out[] = [
                'id' => $row['id'],
                'title' => wp_strip_all_tags(html_entity_decode($row['title'], ENT_QUOTES | ENT_HTML5, 'UTF-8')),
                'url' => (string) get_permalink($row['id']),
                'post_type' => $row['type'],
                'edit_url' => (string) get_edit_post_link($row['id'], 'raw'),
                'score' => $row['score'],
                'reasons' => $row['reasons'],
                'matched' => $row['matched'],
                'anchors' => $row['anchors'],
            ];
        }

        return $this->success([
            'suggestions' => $out,
            'keyword' => $keywords[0],
            'keywords' => $keywords,
        ]);
    }

    /**
     * Saves the analysis in post meta
     *
     * @param int $post_id Post ID
     * @param array $analysis Analysis result
     * @return void
     */
    private function save_analysis_meta(int $post_id, array $analysis): void
    {
        // Save the main score
        update_post_meta($post_id, '_seopulse_score', $analysis['total_score']);

        // Keep why the score is capped (or that it is not), for the metabox, the list columns and the dashboard
        ScoreCap::persist($post_id, (array) ($analysis['score_cap'] ?? []));

        // Save the last analysis date
        update_post_meta($post_id, '_seopulse_last_analysis', time());

        // Save scores by category (MetaBox-compatible format)
        $scores_for_metabox = [];
        foreach ($analysis['scores'] as $module_name => $module_data) {
            // Store only the score (not the whole object)
            $scores_for_metabox[$module_name] = [
                'score' => $module_data['score'],
                'weight' => $module_data['weight'] ?? 1.0,
            ];
        }
        update_post_meta($post_id, '_seopulse_scores', $scores_for_metabox);

        // Save the number of actionable recommendations (blockers + quick wins)
        $blockers_count = count($analysis['recommendations']['blockers'] ?? []);
        $quick_wins_count = count($analysis['recommendations']['quick_wins'] ?? []);
        update_post_meta($post_id, '_seopulse_recommendations_count', $blockers_count + $quick_wins_count);

        // Save Image SEO signal for dashboard aggregation
        $content_data = $analysis['scores']['content']['data'] ?? [];
        $images_without_alt = (int) ($content_data['images']['images_without_alt'] ?? 0);
        update_post_meta($post_id, '_seopulse_images_without_alt', $images_without_alt);

        // Invalidate dashboard caches (React dashboard + PHP WP dashboard widget)
        DashboardSummary::invalidate();
        \SEOPulse\Core\Cache\ObjectCache::delete(
            \SEOPulse\Api\DashboardWidgetController::CACHE_KEY,
            \SEOPulse\Api\DashboardWidgetController::CACHE_GROUP,
        );
    }
}
