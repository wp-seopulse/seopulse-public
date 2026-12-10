<?php

/**
 * Meta tags analysis module (title, description) - Improved version
 *
 * Detailed analysis with precise pixel calculation, multi-plugin compatibility
 * Inspired by Yoast SEO, Rank Math and SEOPress
 *
 * @package SEOPulse\Modules\Content
 * @since 1.0.0
 * @version 1.1.0
 */

declare(strict_types=1);

namespace SEOPulse\Modules\Content;

use SEOPulse\Core\Abstracts\Module;
use SEOPulse\Core\Traits\FocusKeywordTrait;
use SEOPulse\Modules\Content\Checks\AnalysisContext;
use SEOPulse\Modules\MetaSeo\Engine\ContextBag;
use SEOPulse\Modules\MetaSeo\Engine\MetaEngine;

/**
 * MetaAnalyzer class
 */
class MetaAnalyzer extends Module
{
    use FocusKeywordTrait;

    /**
     * Recommended configuration (based on Google 2024)
     *
     * @var array
     */
    public const DEFAULT_CONFIG = [
        // Meta Title
        'title_min_length'     => 30,
        'title_max_length'     => 60,
        'title_optimal_min'    => 50,
        'title_optimal_max'    => 60,
        'title_max_pixels'     => 600,      // Max width in Google SERPs
        'title_optimal_pixels' => 580,   // Optimal width

        // Meta Description
        'desc_min_length'      => 120,
        'desc_max_length'      => 160,
        'desc_optimal_min'     => 140,
        'desc_optimal_max'     => 155,
        'desc_max_pixels'      => 920,        // Max width in SERPs
        'desc_optimal_pixels'  => 900,     // Optimal width

        // Open Graph
        'og_title_max'         => 95,
        'og_desc_max'          => 200,
    ];

    /** @var array<string,mixed> */
    private array $config = self::DEFAULT_CONFIG;

    /**
     * Focus keywords (multi-keyword support — see get_focus_keywords())
     *
     * @var array
     */
    private array $focus_keywords = [];

    /**
     * The thresholds in use (defaults after the `seopulse_meta_analyzer_config` filter).
     *
     * @return array<string, mixed>
     */
    public function getConfig(): array
    {
        return $this->config;
    }

    /**
     * Constructor
     */
    public function __construct()
    {
        $this->name   = 'meta';
        $this->weight = 0.25; // 25% of total score

        /**
         * Filters the MetaAnalyzer configuration
         *
         * @since 1.0.0
         * @param array $config Configuration
         */
        $this->config = apply_filters('seopulse_meta_analyzer_config', $this->config);
    }

    /**
     * Analyzes a post's meta tags
     *
     * @param \WP_Post $post WordPress post
     * @return array{score: int, issues: array, recommendations: array, data: array, checks: array}
     */
    public function analyze(\WP_Post $post): array
    {
        // The keyword checks compare words by their stem in the language of the content (see KeywordStemming).
        return \SEOPulse\Core\Text\KeywordMatcher::withStemLanguage(
            KeywordStemming::languageFor($post),
            fn (): array => $this->analyzeMeta($post),
        );
    }

    /**
     * @return array{score: int, issues: array, recommendations: array, data: array, checks: array}
     */
    private function analyzeMeta(\WP_Post $post): array
    {
        $score           = 100;
        $issues          = [];
        $recommendations = [];
        $data            = [];
        $checks          = [];

        // Retrieve the focus keywords (multi-keyword support)
        $this->focus_keywords = $this->get_focus_keywords($post);

        // Retrieve meta (compatibility with Yoast, RankMath, etc.)
        // Resolve dynamic variables (e.g. %%post.title%%, %%post.excerpt%%) so
        // length/score/checks are based on the actual rendered text, not the
        // literal template syntax.
        $meta_title       = $this->resolve_variables($this->get_meta_title($post), $post);
        $meta_description = $this->resolve_variables($this->get_meta_description($post), $post);

        // 1. Meta title analysis
        $title_analysis     = $this->analyze_meta_title($meta_title, $post->post_title);
        $score             -= $title_analysis['penalty'];
        $issues             = array_merge($issues, $title_analysis['issues']);
        $recommendations    = array_merge($recommendations, $title_analysis['recommendations']);
        $data['meta_title'] = $title_analysis['data'];
        $checks             = array_merge($checks, $title_analysis['checks']);

        // 2. Meta description analysis
        $desc_analysis            = $this->analyze_meta_description($meta_description);
        $score                   -= $desc_analysis['penalty'];
        $issues                   = array_merge($issues, $desc_analysis['issues']);
        $recommendations          = array_merge($recommendations, $desc_analysis['recommendations']);
        $data['meta_description'] = $desc_analysis['data'];
        $checks                   = array_merge($checks, $desc_analysis['checks']);

        // 3. Open Graph analysis
        $og_analysis        = $this->analyze_open_graph($post);
        $score             -= $og_analysis['penalty'];
        $recommendations    = array_merge($recommendations, $og_analysis['recommendations']);
        $data['open_graph'] = $og_analysis['data'];
        $checks             = array_merge($checks, $og_analysis['checks']);

        // 4. Twitter Cards analysis
        $twitter_analysis = $this->analyze_twitter_cards($post);
        $score           -= $twitter_analysis['penalty'];
        $recommendations  = array_merge($recommendations, $twitter_analysis['recommendations']);
        $data['twitter']  = $twitter_analysis['data'];
        $checks           = array_merge($checks, $twitter_analysis['checks']);

        return [
            'score'           => max(0, min(100, $score)),
            'issues'          => $issues,
            'recommendations' => $recommendations,
            'data'            => $data,
            'checks'          => $checks,
        ];
    }

    /**
     * Retrieves the meta title
     *
     * @param \WP_Post $post WordPress post
     * @return string
     */
    private function get_meta_title(\WP_Post $post): string
    {
        // Priority order: custom meta > Yoast > RankMath > SEOPress > post title

        // SEOPulse custom meta
        $custom_meta = get_post_meta($post->ID, '_seopulse_meta_title', true);
        if (!empty($custom_meta)) {
            return $custom_meta;
        }

        // Module MetaSeo
        $meta_seo = get_post_meta($post->ID, '_seopulse_meta_seo', true);
        if (is_array($meta_seo) && !empty($meta_seo['title'])) {
            return $meta_seo['title'];
        }

        // Yoast SEO
        $yoast_title = get_post_meta($post->ID, '_yoast_wpseo_title', true);
        if (!empty($yoast_title)) {
            return $yoast_title;
        }

        // Rank Math
        $rankmath_title = get_post_meta($post->ID, 'rank_math_title', true);
        if (!empty($rankmath_title)) {
            return $rankmath_title;
        }

        // SEOPress
        $seopress_title = get_post_meta($post->ID, '_seopress_titles_title', true);
        if (!empty($seopress_title)) {
            return $seopress_title;
        }

        // Default: post title
        return $post->post_title;
    }

    /**
     * Retrieves the meta description
     *
     * @param \WP_Post $post WordPress post
     * @return string
     */
    private function get_meta_description(\WP_Post $post): string
    {
        // SEOPulse custom meta
        $custom_meta = get_post_meta($post->ID, '_seopulse_meta_description', true);
        if (!empty($custom_meta)) {
            return $custom_meta;
        }

        // Module MetaSeo
        $meta_seo = get_post_meta($post->ID, '_seopulse_meta_seo', true);
        if (is_array($meta_seo) && !empty($meta_seo['description'])) {
            return $meta_seo['description'];
        }

        // Yoast SEO
        $yoast_desc = get_post_meta($post->ID, '_yoast_wpseo_metadesc', true);
        if (!empty($yoast_desc)) {
            return $yoast_desc;
        }

        // Rank Math
        $rankmath_desc = get_post_meta($post->ID, 'rank_math_description', true);
        if (!empty($rankmath_desc)) {
            return $rankmath_desc;
        }

        // SEOPress
        $seopress_desc = get_post_meta($post->ID, '_seopress_titles_desc', true);
        if (!empty($seopress_desc)) {
            return $seopress_desc;
        }

        // Default: excerpt or beginning of content
        if (!empty($post->post_excerpt)) {
            return $post->post_excerpt;
        }

        return wp_trim_words(wp_strip_all_tags(AnalysisContext::resolveContent($post)), 30);
    }

    /**
     * Resolves dynamic template variables (e.g. %%post.title%%, %%post.excerpt%%)
     * in a meta value using the live post data, so length/score/checks reflect
     * the actual rendered text rather than the literal template syntax.
     *
     * Values without any %%...%% syntax are returned unchanged.
     *
     * @param string $value Raw meta value (may contain %%variable%% tokens).
     * @param \WP_Post $post Post used to resolve post.* variables (may hold
     *                       unsaved live editor data such as post_title/post_content).
     * @return string Resolved value.
     */
    private function resolve_variables(string $value, \WP_Post $post): string
    {
        if ($value === '' || !str_contains($value, '%%')) {
            return $value;
        }

        try {
            $author  = get_userdata((int) $post->post_author);
            $context = new ContextBag(
                type: 'singular',
                post: $post,
                author: ($author instanceof \WP_User) ? $author : null,
            );

            return MetaEngine::shared()->resolve($value, $context, 'raw');
        } catch (\Throwable $e) {
            return $value;
        }
    }

    /**
     * Analyzes the meta title.
     *
     * @param string $meta_title Meta title
     * @param string $post_title Post title (fallback)
     * @return array{penalty: int, issues: array, recommendations: array, data: array, checks: array}
     */
    private function analyze_meta_title(string $meta_title, string $post_title): array
    {
        return self::analyzeTitleText($meta_title, $post_title, $this->focus_keywords, $this->config);
    }

    /**
     * Meta title checks on a text: pure (no post, no database), so the editor's JavaScript twin can be
     * compared with it. Messages, penalties and recommendations come from AnalysisRules.
     *
     * @param list<string>        $keywords Focus keywords.
     * @param array<string,mixed> $config   Thresholds (title_*).
     * @return array{penalty: int, issues: array, recommendations: array, data: array, checks: array}
     */
    public static function analyzeTitleText(string $meta_title, string $post_title, array $keywords, array $config): array
    {
        $length      = mb_strlen($meta_title);
        $pixel_width = self::estimatePixelWidth($meta_title);

        $data = [
            'value'            => $meta_title,
            'length'           => $length,
            'pixel_width'      => $pixel_width,
            'word_count'       => \SEOPulse\Core\Text\Words::count($meta_title),
            'is_custom'        => $meta_title !== $post_title,
            'has_keyword'      => false,
            'keyword_position' => -1,
            'keywords_found'   => array_map(static fn ($kw): bool => self::hasKeywordIn($meta_title, (string) $kw), array_values($keywords)),
        ];

        // Any of the focus keywords, and where the one that matched starts.
        if (!empty($keywords) && self::hasAnyKeywordIn($meta_title, $keywords)) {
            $data['has_keyword']      = true;
            $data['keyword_position'] = 0;
            $normTitle                = self::normalizeForMatch($meta_title);
            foreach ($keywords as $kw) {
                $normKw = self::normalizeForMatch(trim(explode(',', $kw)[0]));
                if ($normKw === '') {
                    continue;
                }
                $pos = \SEOPulse\Core\Text\KeywordMatcher::positionOf($normTitle, $normKw, true);
                if ($pos >= 0) {
                    $data['keyword_position'] = $pos;
                    break;
                }
            }
        }

        $parts = [];
        $add   = static function (string $check, string $code, array $vars = [], ?array $recVars = null, array $extra = []) use (&$parts): void {
            $parts[] = AnalysisRules::result($check, $code, $vars, $extra, $recVars);
        };

        $add('meta_title_present', empty($meta_title) ? 'missing' : 'ok');

        if ($length > 0) {
            if ($length < $config['title_min_length']) {
                $code = 'short';
            } elseif ($length >= $config['title_optimal_min'] && $length <= $config['title_optimal_max']) {
                $code = 'optimal';
            } elseif ($length > $config['title_max_length']) {
                $code = 'long';
            } else {
                $code = 'good';
            }
            $add('meta_title_length', $code, [$length]);
        }

        if ($pixel_width > $config['title_max_pixels']) {
            $code = 'wide';
        } elseif ($pixel_width > $config['title_optimal_pixels']) {
            $code = 'acceptable';
        } else {
            $code = 'optimal';
        }
        $add('meta_title_pixel_width', $code, [$pixel_width]);

        if (!empty($keywords)) {
            if (KeywordScoring::perKeyword()) {
                // Each keyword on its own: it costs the weighted average of the keywords' penalties.
                $codes   = array_map(static fn (bool $f): string => $f ? 'found' : 'missing', $data['keywords_found']);
                $r       = KeywordScoring::resolve('keyword_in_meta_title', $codes);
                $missing = array_values(array_filter(array_values($keywords), static fn ($kw, $i): bool => !$data['keywords_found'][ $i ], ARRAY_FILTER_USE_BOTH));
                if ('found' === $r['code']) {
                    $add('keyword_in_meta_title', 'found');
                } else {
                    $add('keyword_in_meta_title', 'missing', [], [implode(', ', $missing)], ['penalty' => $r['penalty']]);
                }
                if ($data['has_keyword'] && $data['keyword_position'] < 10) {
                    $add('keyword_meta_title_position', 'start');
                }
            } elseif ($data['has_keyword']) {
                $add('keyword_in_meta_title', 'found');
                if ($data['keyword_position'] < 10) {
                    $add('keyword_meta_title_position', 'start');
                }
            } else {
                $add('keyword_in_meta_title', 'missing', [], [implode(', ', $keywords)]);
            }
        }

        return self::collect($parts, $data);
    }

    /**
     * Gathers CheckResults into the array shape the analyzer returns.
     *
     * @param list<CheckResult>   $parts
     * @param array<string,mixed> $data
     * @return array{penalty: int, issues: array, recommendations: array, data: array, checks: array}
     */
    private static function collect(array $parts, array $data): array
    {
        $out = ['penalty' => 0, 'issues' => [], 'recommendations' => [], 'data' => $data, 'checks' => []];
        foreach ($parts as $part) {
            $out['penalty']        += $part->penalty;
            $out['issues']          = array_merge($out['issues'], $part->issues);
            $out['recommendations'] = array_merge($out['recommendations'], $part->recommendations);
            $out['checks'][]        = ['name' => $part->name, 'status' => $part->status, 'message' => $part->message];
        }

        return $out;
    }

    /**
     * Analyzes the meta description.
     *
     * @param string $meta_description Meta description
     * @return array{penalty: int, issues: array, recommendations: array, data: array, checks: array}
     */
    private function analyze_meta_description(string $meta_description): array
    {
        return self::analyzeDescriptionText($meta_description, $this->focus_keywords, $this->config);
    }

    /**
     * Meta description checks on a text: pure, like analyzeTitleText().
     *
     * @param list<string>        $keywords Focus keywords.
     * @param array<string,mixed> $config   Thresholds (desc_*).
     * @return array{penalty: int, issues: array, recommendations: array, data: array, checks: array}
     */
    public static function analyzeDescriptionText(string $meta_description, array $keywords, array $config): array
    {
        $length  = mb_strlen($meta_description);
        $has_cta = self::hasCallToAction($meta_description);

        $data = [
            'value'       => $meta_description,
            'length'      => $length,
            'word_count'  => \SEOPulse\Core\Text\Words::count($meta_description),
            'has_cta'     => $has_cta,
            'has_keyword' => !empty($keywords) && self::hasAnyKeywordIn($meta_description, $keywords),
            'keywords_found' => array_map(static fn ($kw): bool => self::hasKeywordIn($meta_description, (string) $kw), array_values($keywords)),
        ];

        $parts = [];
        $add   = static function (string $check, string $code, array $vars = [], array $extra = []) use (&$parts): void {
            $parts[] = AnalysisRules::result($check, $code, $vars, $extra);
        };

        $add('meta_description_present', empty($meta_description) ? 'missing' : 'ok');

        if ($length > 0) {
            if ($length < $config['desc_min_length']) {
                $code = 'short';
            } elseif ($length > $config['desc_max_length']) {
                $code = 'long';
            } elseif ($length >= $config['desc_optimal_min'] && $length <= $config['desc_optimal_max']) {
                $code = 'optimal';
            } else {
                $code = 'good';
            }
            $add('meta_description_length', $code, [$length]);
        }

        if (!empty($keywords)) {
            if (KeywordScoring::perKeyword()) {
                $codes = array_map(static fn (bool $f): string => $f ? 'found' : 'missing', $data['keywords_found']);
                $r     = KeywordScoring::resolve('keyword_in_meta_description', $codes);
                $add('keyword_in_meta_description', $r['code'], [], ['penalty' => $r['penalty']]);
            } else {
                $add('keyword_in_meta_description', $data['has_keyword'] ? 'found' : 'missing');
            }
        }

        if ($length > 0 && !$has_cta) {
            $add('meta_description_cta', 'missing');
        } elseif ($has_cta) {
            $add('meta_description_cta', 'ok');
        }

        return self::collect($parts, $data);
    }

    /**
     * Open Graph analysis - New feature
     *
     * @param \WP_Post $post Post
     * @return array{penalty: int, recommendations: array, data: array, checks: array}
     */
    private function analyze_open_graph(\WP_Post $post): array
    {
        $penalty         = 0;
        $recommendations = [];
        $checks          = [];

        // Retrieve OG data — stored as sub-keys of the single _seopulse_meta_seo
        // array meta (see MetaSeoController), not as individual postmeta keys.
        $meta_seo       = get_post_meta($post->ID, '_seopulse_meta_seo', true);
        $meta_seo       = is_array($meta_seo) ? $meta_seo : [];
        $og_title       = $meta_seo['og_title'] ?? '';
        $og_description = $meta_seo['og_description'] ?? '';
        $og_image       = $meta_seo['og_image'] ?? '';

        // Also check other plugins
        if (empty($og_title)) {
            $og_title = get_post_meta($post->ID, '_yoast_wpseo_opengraph-title', true);
        }
        if (empty($og_description)) {
            $og_description = get_post_meta($post->ID, '_yoast_wpseo_opengraph-description', true);
        }

        $has_featured_image = has_post_thumbnail($post->ID);

        $data = [
            'og_title'           => $og_title,
            'og_description'     => $og_description,
            'og_image'           => $og_image,
            'has_featured_image' => $has_featured_image,
        ];

        // Check: OG image or featured image
        if (empty($og_image) && !$has_featured_image) {
            $penalty          += 8;
            $recommendations[] = [
                'type'             => 'og_image',
                'priority'         => 'medium',
                'message'          => __('No Open Graph image set and no featured image.', 'seopulse'),
                'action'           => __('Add a featured image or set a custom Open Graph image for better social sharing', 'seopulse'),
                'estimated_impact' => 8,
            ];
            $checks[]          = [
                'name'    => 'og_image',
                'status'  => 'warning',
                'message' => __('No OG image or featured image', 'seopulse'),
            ];
        } else {
            $checks[] = [
                'name'    => 'og_image',
                'status'  => 'success',
                'message' => __('Social sharing image available', 'seopulse'),
            ];
        }

        // Basic check for OG meta tag presence
        $has_og_tags = !empty($og_title) || !empty($og_description) || !empty($og_image) || $has_featured_image;
        if ($has_og_tags) {
            $checks[] = [
                'name'    => 'og_tags_present',
                'status'  => 'success',
                'message' => __('Open Graph tags configured', 'seopulse'),
            ];
        } else {
            $penalty          += 5;
            $recommendations[] = [
                'type'             => 'og_tags',
                'priority'         => 'low',
                'message'          => __('Open Graph tags are not configured.', 'seopulse'),
                'action'           => __('Configure Open Graph tags for better control over social media sharing', 'seopulse'),
                'estimated_impact' => 5,
            ];
            $checks[]          = [
                'name'    => 'og_tags_present',
                'status'  => 'warning',
                'message' => __('Open Graph tags not configured', 'seopulse'),
            ];
        }

        return [
            'penalty'         => $penalty,
            'recommendations' => $recommendations,
            'data'            => $data,
            'checks'          => $checks,
        ];
    }

    /**
     * Twitter Cards analysis - New feature
     *
     * @param \WP_Post $post Post
     * @return array{penalty: int, recommendations: array, data: array, checks: array}
     */
    private function analyze_twitter_cards(\WP_Post $post): array
    {
        $penalty         = 0;
        $recommendations = [];
        $checks          = [];

        // Retrieve Twitter data — stored as sub-keys of the single
        // _seopulse_meta_seo array meta (see MetaSeoController), not as
        // individual postmeta keys (those were never written anywhere).
        $meta_seo            = get_post_meta($post->ID, '_seopulse_meta_seo', true);
        $meta_seo            = is_array($meta_seo) ? $meta_seo : [];
        $twitter_title       = $meta_seo['twitter_title'] ?? '';
        $twitter_description = $meta_seo['twitter_description'] ?? '';
        $twitter_image       = $meta_seo['twitter_image'] ?? '';

        $data = [
            'twitter_title'       => $twitter_title,
            'twitter_description' => $twitter_description,
            'twitter_image'       => $twitter_image,
        ];

        // Basic check
        $has_twitter_tags = !empty($twitter_title) || !empty($twitter_description) || !empty($twitter_image);

        if ($has_twitter_tags) {
            $checks[] = [
                'name'    => 'twitter_cards_present',
                'status'  => 'success',
                'message' => __('Twitter Cards configured', 'seopulse'),
            ];
        } else {
            // Light penalty since OG tags can serve as fallback
            $penalty          += 3;
            $recommendations[] = [
                'type'             => 'twitter_cards',
                'priority'         => 'low',
                'message'          => __('Twitter Cards are not configured.', 'seopulse'),
                'action'           => __('Configure Twitter Cards for optimized sharing on Twitter/X', 'seopulse'),
                'estimated_impact' => 3,
            ];
            $checks[]          = [
                'name'    => 'twitter_cards_present',
                'status'  => 'info',
                'message' => __('Twitter Cards not configured (OG fallback may apply)', 'seopulse'),
            ];
        }

        return [
            'penalty'         => $penalty,
            'recommendations' => $recommendations,
            'data'            => $data,
            'checks'          => $checks,
        ];
    }

    /**
     * Estimates the pixel width of a text (approximation for Google)
     *
     * Based on the font used by Google (Arial/system)
     * Improved calculation with more precise character widths
     *
     * @param string $text Text to measure
     * @return int Estimated width in pixels
     */
    public static function estimatePixelWidth(string $text): int
    {
        $width  = 0;
        $length = mb_strlen($text);

        for ($i = 0; $i < $length; $i++) {
            $char = mb_substr($text, $i, 1);

            // Very wide characters (wide uppercase + W, M)
            if (in_array($char, ['W', 'M'], true)) {
                $width += 14;
            }
            // Medium uppercase
            elseif (preg_match('/[A-HJ-VX-Z]/', $char)) {
                $width += 11;
            }
            // Wide lowercase
            elseif (in_array($char, ['w', 'm'], true)) {
                $width += 10;
            }
            // Standard lowercase
            elseif (preg_match('/[a-z]/', $char)) {
                $width += 7;
            }
            // Narrow characters (i, l, t, j, etc.)
            elseif (in_array($char, ['i', 'l', 't', 'j', 'I', '!', '|'], true)) {
                $width += 4;
            }
            // Digits
            elseif (preg_match('/[0-9]/', $char)) {
                $width += 8;
            }
            // Space
            elseif ($char === ' ') {
                $width += 4;
            }
            // Punctuation
            elseif (preg_match('/[.,;:!?]/', $char)) {
                $width += 4;
            }
            // Other characters (default)
            else {
                $width += 8;
            }
        }

        return $width;
    }

    /**
     * Detects the presence of a call-to-action
     *
     * @param string $text Text to analyze
     * @return bool
     */
    public static function hasCallToAction(string $text): bool
    {
        $text_lower = mb_strtolower($text);

        foreach (self::ctaPhrases() as $phrase) {
            if (strpos($text_lower, $phrase) !== false) {
                return true;
            }
        }

        return false;
    }

    /**
     * Phrases that make a meta description read as a call to action (English and French).
     *
     * @return list<string>
     */
    public static function ctaPhrases(): array
    {
        return [
            // English
            'learn more',
            'read more',
            'discover',
            'find out',
            'click here',
            'get started',
            'sign up',
            'try now',
            'download',
            'buy now',
            'shop now',
            'contact us',
            'subscribe',
            'join us',
            'register',

            // French
            'en savoir plus',
            'découvrez',
            'cliquez ici',
            'lire la suite',
            'commencer',
            'inscrivez-vous',
            'essayez',
            'téléchargez',
            'achetez',
            'contactez-nous',
            'abonnez-vous',
            'rejoignez',
        ];
    }

}
