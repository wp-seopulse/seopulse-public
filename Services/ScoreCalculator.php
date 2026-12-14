<?php

/**
 * Global SEO score calculation service
 *
 * Aggregates results from all modules and calculates the final score
 * Enhanced scoring system inspired by Yoast, Rank Math and SEOPress
 *
 * @package SEOPulse\Services
 * @since 1.0.0
 */

declare(strict_types=1);

namespace SEOPulse\Services;

use SEOPulse\Core\Logger;

use function SEOPulse\seopulse_get_service;

use SEOPulse\Modules\Content\ScoreCap;
use WP_Post;

/**
 * ScoreCalculator class
 */
class ScoreCalculator
{
    /**
     * Version of the result format and of the scoring rules. Cached analyses of another version are
     * dropped (1.2.0: the global score is capped when essential tests cannot be evaluated; 1.3.0: a module
     * that cannot be run, such as readability in a language without a profile, is left out of the score).
     */
    public const VERSION = '1.3.0';

    /**
     * Weights of the score modules (also sent to the editor, see AnalysisRules::export()).
     */
    public const DEFAULT_WEIGHTS = [
        'content'     => 0.35, // 35% - Content analysis
        'meta'        => 0.25, // 25% - Meta tags
        'readability' => 0.20, // 20% - Readability
        'technical'   => 0.20, // 20% - Technical aspects (images, links, etc.)
    ];

    /**
     * Score levels: minimum score of each (also sent to the editor).
     */
    public const DEFAULT_THRESHOLDS = [
        'excellent'         => 80, // 80-100
        'good'              => 60, // 60-79
        'needs_improvement' => 40, // 40-59
        'poor'              => 0,  // 0-39
    ];

    /**
     * Analysis modules
     *
     * @var array
     */
    private array $modules = [];

    /**
     * Weight configuration by category (modifiable via filters)
     *
     * @var array
     */
    private array $weights = self::DEFAULT_WEIGHTS;

    /**
     * Score thresholds for levels
     *
     * @var array
     */
    private array $score_thresholds = self::DEFAULT_THRESHOLDS;

    /**
     * Constructor
     */
    public function __construct()
    {
        $this->load_modules();
        $this->apply_filters();
    }

    /**
     * Loads analysis modules
     *
     * @return void
     */
    private function load_modules(): void
    {
        // Retrieving modules from the main plugin
        // get_module() returns null if the module is disabled
        $plugin = \SEOPulse\seopulse();

        $candidates = [
            'content'     => $plugin->get_module('content_analyzer'),
            'meta'        => $plugin->get_module('meta_analyzer'),
            'readability' => $plugin->get_module('readability_analyzer'),
        ];

        // Exclude disabled modules (null)
        $this->modules = array_filter(
            $candidates,
            function ($module) {
                return $module !== null;
            },
        );

        /**
         * Filter to modify modules used for calculation
         *
         * @since 1.0.0
         * @param array $modules List of modules
         */
        $this->modules = apply_filters('seopulse_score_modules', $this->modules);
    }

    /**
     * Applies WordPress filters to the configuration
     *
     * @return void
     */
    private function apply_filters(): void
    {
        /**
         * Filters category weights
         *
         * @since 1.0.0
         * @param array $weights Category weights
         */
        $this->weights = apply_filters('seopulse_score_weights', $this->weights);

        /**
         * Filters score thresholds
         *
         * @since 1.0.0
         * @param array $thresholds Score thresholds
         */
        $this->score_thresholds = apply_filters('seopulse_score_thresholds', $this->score_thresholds);
    }

    /**
     * Calculates the complete SEO score for a post
     *
     * @param WP_Post $post WordPress post
     * @return array Analysis result
     */
    public function calculate(WP_Post $post): array
    {
        $start_time = microtime(true);

        $module_results      = [];
        $all_issues          = [];
        $all_recommendations = [];
        $weighted_scores     = [];
        $total_weight        = 0;
        $detailed_checks     = [];
        $skipped_modules     = [];

        // Execute each module
        foreach ($this->modules as $module_name => $module) {
            if (!$module || !method_exists($module, 'analyze')) {
                continue;
            }

            try {
                $result = $module->analyze($post);

                // A module that says it cannot be run (readability in a language it has no rules for) is not scored:
                // neither a 0 nor a free 100. Its note is still shown.
                if (false === ($result['applicable'] ?? true)) {
                    $skipped_modules[] = (string) $module_name;

                    if (isset($result['checks'])) {
                        $detailed_checks[ $module_name ] = $result['checks'];
                    }

                    continue;
                }

                $weight = method_exists($module, 'get_weight') ? $module->get_weight() : ($this->weights[ $module_name ] ?? 1.0);

                $module_results[ $module_name ] = [
                    'score'  => $result['score'],
                    'weight' => $weight,
                    'data'   => $result['data'] ?? [],
                    'level'  => $this->get_score_level($result['score']),
                ];

                $all_issues          = array_merge($all_issues, $result['issues'] ?? []);
                $all_recommendations = array_merge($all_recommendations, $result['recommendations'] ?? []);

                $weighted_scores[] = $result['score'] * $weight;
                $total_weight     += $weight;

                // Add detailed checks if available
                if (isset($result['checks'])) {
                    $detailed_checks[ $module_name ] = $result['checks'];
                }
            } catch (\Throwable $e) {
                // Log the error but continue with other modules. Throwable, not Exception: a TypeError or
                // an undefined variable in one module must not take the whole analysis down.
                $logger = seopulse_get_service('Logger');
                if ($logger instanceof Logger) {
                    $logger->error(
                        'Error in analysis module',
                        [
                            'module' => $module_name,
                            'error'  => $e->getMessage(),
                            'where'  => basename($e->getFile()) . ':' . $e->getLine(),
                        ],
                    );
                }

                // Module in error = score 0
                $module_results[ $module_name ] = [
                    'score'  => 0,
                    'weight' => $this->weights[ $module_name ] ?? 0,
                    'data'   => ['error' => $e->getMessage()],
                    'level'  => 'poor',
                ];
            }
        }

        // Weighted global score calculation
        $total_score = $total_weight > 0
            ? array_sum($weighted_scores) / $total_weight
            : 0;

        // Score rounding
        $total_score = round($total_score);

        // Essential tests that cannot be evaluated (no focus keyword, text too short) keep the score
        // under "excellent": a silent test must not count as a passed one.
        $score_cap = $this->cap_score((int) $total_score, $module_results, $post);
        $total_score = $score_cap['score'];

        // Recommendation prioritization
        $prioritizer                 = new RecommendationPrioritizer();
        $prioritized_recommendations = $prioritizer->prioritize($all_recommendations);

        // Global level determination
        $level = $this->get_score_level($total_score);

        // Performance statistics
        $execution_time = round((microtime(true) - $start_time) * 1000, 2);

        // Detailed analysis by criteria
        $criteria_breakdown = $this->build_criteria_breakdown($module_results, $all_issues);

        // Building the final result
        $analysis = [
            'total_score'        => (int) $total_score,
            'level'              => $level,
            'scores'             => $module_results,
            'issues'             => $this->categorize_issues($all_issues),
            'recommendations'    => $prioritized_recommendations,
            'summary'            => $this->generate_summary($total_score, $module_results, $prioritized_recommendations, $score_cap),
            'score_cap'          => $score_cap,
            'criteria_breakdown' => $criteria_breakdown,
            'detailed_checks'    => $detailed_checks,
            'skipped_modules'    => $skipped_modules,
            'analyzed_at'        => current_time('mysql'),
            'post_modified'      => $post->post_modified,
            'execution_time_ms'  => $execution_time,
            'version'            => self::VERSION,
        ];

        /**
         * Filters the analysis result before returning it
         *
         * @since 1.0.0
         * @param array $analysis Analysis result
         * @param WP_Post $post Analyzed post
         */
        return apply_filters('seopulse_analysis_result', $analysis, $post);
    }

    /**
     * Builds a detailed analysis by criteria
     *
     * @param array $module_results Results per module
     * @param array $all_issues All detected issues
     * @return array
     */
    private function build_criteria_breakdown(array $module_results, array $all_issues): array
    {
        $breakdown = [
            'total_checks'          => 0,
            'passed_checks'         => 0,
            'warnings'              => 0,
            'errors'                => 0,
            'critical_errors'       => 0,
            'completion_percentage' => 0,
        ];

        // Count issues by severity
        foreach ($all_issues as $issue) {
            $severity = $issue['severity'] ?? 'low';

            switch ($severity) {
                case 'critical':
                    ++$breakdown['critical_errors'];
                    ++$breakdown['errors'];
                    break;
                case 'high':
                    ++$breakdown['errors'];
                    break;
                case 'medium':
                    ++$breakdown['warnings'];
                    break;
                case 'low':
                    ++$breakdown['warnings'];
                    break;
            }

            ++$breakdown['total_checks'];
        }

        // Calculate the number of successful checks (estimate)
        // We assume approximately 10-15 checks per module
        $estimated_total_checks     = count($module_results) * 12;
        $breakdown['passed_checks'] = max(0, $estimated_total_checks - $breakdown['total_checks']);
        $breakdown['total_checks']  = $estimated_total_checks;

        // Completion percentage
        if ($breakdown['total_checks'] > 0) {
            $breakdown['completion_percentage'] = round(
                ($breakdown['passed_checks'] / $breakdown['total_checks']) * 100,
            );
        }

        return $breakdown;
    }

    /**
     * Determines the level based on the score
     *
     * @param float $score Score (0-100)
     * @return string Level (excellent, good, needs_improvement, poor)
     */
    private function get_score_level(float $score): string
    {
        return self::level_for($score, $this->score_thresholds);
    }

    /**
     * Level of a score.
     *
     * @param float             $score      Score, 0-100.
     * @param array<string,int> $thresholds Minimum score of each level.
     * @return string excellent|good|needs_improvement|poor
     */
    public static function level_for(float $score, array $thresholds): string
    {
        $thresholds += self::DEFAULT_THRESHOLDS;

        if ($score >= $thresholds['excellent']) {
            return 'excellent';
        } elseif ($score >= $thresholds['good']) {
            return 'good';
        } elseif ($score >= $thresholds['needs_improvement']) {
            return 'needs_improvement';
        }

        return 'poor';
    }

    /**
     * Applies the evaluability cap to the global score (see ScoreCap).
     *
     * @param int                 $score          Weighted score, rounded.
     * @param array<string,mixed> $module_results Results by module.
     * @param WP_Post             $post           Analysed post.
     * @return array{score: int, applied: bool, max_score: int, uncapped_score: int, reasons: list<string>, notes: list<string>, mode: string}
     */
    private function cap_score(int $score, array $module_results, WP_Post $post): array
    {
        $content = $this->modules['content'] ?? null;
        $config  = ScoreCap::config(
            $post,
            $this->score_thresholds,
            is_object($content) && method_exists($content, 'getConfig') ? (array) $content->getConfig() : [],
        );

        $counts  = ScoreCap::countsFrom($module_results);
        $reasons = $counts === null ? [] : ScoreCap::reasons($counts[0], $counts[1], $config);

        return ScoreCap::apply($score, $reasons, $config);
    }

    /**
     * Categorizes issues by severity
     *
     * @param array $issues List of issues
     * @return array Categorized issues
     */
    private function categorize_issues(array $issues): array
    {
        $categorized = [
            'critical' => [],
            'high'     => [],
            'medium'   => [],
            'low'      => [],
        ];

        foreach ($issues as $issue) {
            $severity = $issue['severity'] ?? 'low';
            if (isset($categorized[ $severity ])) {
                $categorized[ $severity ][] = $issue;
            }
        }

        return $categorized;
    }

    /**
     * Generates a text summary of the analysis
     *
     * @param float $total_score Total score
     * @param array $module_results Results per module
     * @param array $recommendations Recommendations
     * @return string Summary
     */
    private function generate_summary(float $total_score, array $module_results, array $recommendations, array $score_cap = []): string
    {
        $level = $this->get_score_level($total_score);

        $summary_parts = [];

        // Main message based on score with emoji
        switch ($level) {
            case 'excellent':
                $summary_parts[] = '🎉 ' . __('Excellent work! Your content is highly optimized for SEO.', 'seopulse');
                break;
            case 'good':
                $summary_parts[] = '👍 ' . __('Good job! Your content is well-optimized, but there are some improvements you can make.', 'seopulse');
                break;
            case 'needs_improvement':
                $summary_parts[] = '⚠️ ' . __('Your content needs significant SEO improvements to perform well.', 'seopulse');
                break;
            case 'poor':
                $summary_parts[] = '❌ ' . __('Your content requires major SEO work. Let\'s start with the priority recommendations.', 'seopulse');
                break;
        }

        // Identification of the weakest module
        $weakest_module   = null;
        $weakest_score    = 100;
        $strongest_module = null;
        $strongest_score  = 0;

        foreach ($module_results as $module_name => $result) {
            if ($result['score'] < $weakest_score) {
                $weakest_score  = $result['score'];
                $weakest_module = $module_name;
            }
            if ($result['score'] > $strongest_score) {
                $strongest_score  = $result['score'];
                $strongest_module = $module_name;
            }
        }

        // Strength if score > 80
        if ($strongest_module && $strongest_score >= 80) {
            $module_labels = [
                'content'     => __('content structure', 'seopulse'),
                'meta'        => __('meta tags', 'seopulse'),
                'readability' => __('readability', 'seopulse'),
            ];

            $summary_parts[] = sprintf(
                /* translators: %s: module name */
                __('Your %s is excellent.', 'seopulse'),
                $module_labels[ $strongest_module ] ?? $strongest_module,
            );
        }

        // Weakness if score < 70
        if ($weakest_module && $weakest_score < 70) {
            $module_labels = [
                'content'     => __('content structure', 'seopulse'),
                'meta'        => __('meta tags', 'seopulse'),
                'readability' => __('readability', 'seopulse'),
            ];

            $summary_parts[] = sprintf(
                /* translators: %s: module name */
                __('Focus on improving your %s first.', 'seopulse'),
                $module_labels[ $weakest_module ] ?? $weakest_module,
            );
        }

        // Number of priority recommendations
        $blockers      = $recommendations['blockers'] ?? [];
        $quick_wins    = $recommendations['quick_wins'] ?? [];
        $high_priority = array_merge($blockers, $quick_wins);

        if (count($high_priority) > 0) {
            $summary_parts[] = sprintf(
                /* translators: %d: number of high-priority recommendations */
                _n(
                    'You have %d high-priority recommendation to address.',
                    'You have %d high-priority recommendations to address.',
                    count($high_priority),
                    'seopulse',
                ),
                count($high_priority),
            );
        }

        // Encouragement message if score is high but not excellent
        if (!empty($score_cap['applied'])) {
            // The score is held under "excellent": say why instead of promising it is a few points away.
            $summary_parts[] = implode(' ', $score_cap['notes']);
        } elseif ($level === 'good' && $total_score >= 70) {
            $points_to_excellent = $this->score_thresholds['excellent'] - $total_score;
            $summary_parts[]     = sprintf(
                /* translators: %d: points needed */
                __('You\'re just %d points away from an excellent score!', 'seopulse'),
                (int) $points_to_excellent,
            );
        }

        return implode(' ', $summary_parts);
    }

    /**
     * Calculates the potential impact of implementing all recommendations
     *
     * @param array $recommendations Recommendations
     * @return int Maximum potential score
     */
    private function calculate_potential_score(array $recommendations): int
    {
        $total_impact = 0;

        $actionable = array_merge(
            $recommendations['blockers'] ?? [],
            $recommendations['quick_wins'] ?? [],
        );

        foreach ($actionable as $rec) {
            $total_impact += $rec['estimated_impact'] ?? 0;
        }

        return $total_impact;
    }

    /**
     * Gets the weight of a category
     *
     * @param string $category Category
     * @return float Weight
     */
    public function get_category_weight(string $category): float
    {
        return $this->weights[ $category ] ?? 0.0;
    }

    /**
     * Gets all weights
     *
     * @return array Weights
     */
    public function get_all_weights(): array
    {
        return $this->weights;
    }

    /**
     * Gets the score thresholds
     *
     * @return array Thresholds
     */
    public function get_score_thresholds(): array
    {
        return $this->score_thresholds;
    }
}
