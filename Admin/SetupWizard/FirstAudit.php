<?php

/**
 * First audit shown on the last screen of the setup wizard.
 *
 * Scores the home page and the latest published content with the engine the editor
 * uses (ScoreCalculator), then boils the result down to an average score and the
 * few fixes that would help the most pages. Nothing is changed on the site: results
 * only go to the analysis cache, so opening a page in the editor afterwards is faster.
 *
 * `run()` talks to WordPress, `summarize()` is pure (rows in, summary out) and is the
 * part that is unit-tested.
 *
 * @package SEOPulse\Admin\SetupWizard
 * @since 2.1.0
 */

declare(strict_types=1);

namespace SEOPulse\Admin\SetupWizard;

use SEOPulse\Services\CacheManager;
use SEOPulse\Services\ScoreCalculator;

if (!defined('ABSPATH')) {
    exit;
}

final class FirstAudit
{
    /** Pages analysed, the home page included. Keeps the request short. */
    public const MAX_PAGES = 6;

    /** Fixes listed in the summary. */
    public const MAX_FIXES = 5;

    private const PRIORITY_RANK = ['critical' => 4, 'high' => 3, 'medium' => 2, 'low' => 1];

    /**
     * Analyses the pages and returns the summary.
     *
     * @param bool $refresh Ignore the cached analyses.
     * @return array<string, mixed> See summarize().
     */
    public static function run(bool $refresh = false): array
    {
        $ids        = self::page_ids(self::MAX_PAGES);
        $calculator = new ScoreCalculator();
        $cache      = new CacheManager();
        $front_id   = (int) get_option('page_on_front');
        $analyses   = [];

        foreach ($ids as $id) {
            $post = get_post($id);

            if (!$post instanceof \WP_Post) {
                continue;
            }

            try {
                $analysis = $refresh ? null : $cache->get_analysis($id);

                if ($analysis === null) {
                    $analysis = $calculator->calculate($post);
                    $cache->set_analysis($id, $analysis);
                }
            } catch (\Throwable $e) {
                continue; // One page that cannot be analysed must not hide the others.
            }

            $analyses[] = [
                'id'       => $id,
                'title'    => wp_strip_all_tags(get_the_title($post)) ?: __('(no title)', 'seopulse'),
                'url'      => (string) get_permalink($post),
                'editUrl'  => (string) get_edit_post_link($id, 'raw'),
                'isHome'   => $id === $front_id,
                'analysis' => $analysis,
            ];
        }

        $thresholds = apply_filters('seopulse_score_thresholds', ScoreCalculator::DEFAULT_THRESHOLDS);

        return self::summarize(
            $analyses,
            count($ids),
            is_array($thresholds) ? $thresholds : ScoreCalculator::DEFAULT_THRESHOLDS,
        );
    }

    /**
     * The home page (when it is a static page) then the most recently changed public content.
     *
     * @return list<int>
     */
    public static function page_ids(int $limit): array
    {
        $ids      = [];
        $front_id = (int) get_option('page_on_front');

        if ($front_id > 0 && get_post_status($front_id) === 'publish') {
            $ids[] = $front_id;
        }

        $types = array_values(array_diff(get_post_types(['public' => true]), ['attachment']));
        $posts = get_posts(
            [
                'post_type'        => $types,
                'post_status'      => 'publish',
                'posts_per_page'   => $limit,
                'orderby'          => 'modified',
                'order'            => 'DESC',
                'fields'           => 'ids',
                'post__not_in'     => $ids,
                'no_found_rows'    => true,
                'suppress_filters' => false,
            ],
        );

        return array_slice(array_merge($ids, array_map('intval', $posts)), 0, $limit);
    }

    /**
     * Turns the analyses into the summary the wizard shows.
     *
     * @param list<array<string, mixed>> $analyses Each: id, title, url, editUrl, isHome, analysis (ScoreCalculator result).
     * @param int                        $selected How many pages were meant to be analysed.
     * @param array<string, int|float>   $thresholds Minimum score of each level.
     * @return array{
     *     average: int|null, level: string, analyzed: int, selected: int,
     *     pages: list<array<string, mixed>>, fixes: list<array<string, mixed>>
     * }
     */
    public static function summarize(array $analyses, int $selected, array $thresholds): array
    {
        $pages   = [];
        $fixes   = [];
        $counted = []; // type => [page id => true]: a fix counts once per page.
        $sum     = 0;

        foreach ($analyses as $row) {
            $analysis = (array) ($row['analysis'] ?? []);
            $score    = max(0, min(100, (int) ($analysis['total_score'] ?? 0)));
            $sum     += $score;

            $pages[] = [
                'id'      => (int) $row['id'],
                'title'   => (string) $row['title'],
                'url'     => (string) $row['url'],
                'editUrl' => (string) $row['editUrl'],
                'isHome'  => !empty($row['isHome']),
                'score'   => $score,
                'level'   => ScoreCalculator::level_for($score, $thresholds),
            ];

            $recs = (array) ($analysis['recommendations'] ?? []);

            foreach (array_merge((array) ($recs['blockers'] ?? []), (array) ($recs['quick_wins'] ?? [])) as $rec) {
                if (!is_array($rec) || !isset($rec['type'], $rec['message'])) {
                    continue;
                }

                $type     = (string) $rec['type'];
                $priority = (string) ($rec['priority'] ?? 'low');
                $impact   = (int) ($rec['estimated_impact'] ?? 0);

                if (!isset($fixes[ $type ])) {
                    $fixes[ $type ] = [
                        'type'     => $type,
                        'message'  => wp_strip_all_tags((string) $rec['message']),
                        'action'   => wp_strip_all_tags((string) ($rec['action'] ?? '')),
                        'priority' => $priority,
                        'impact'   => $impact,
                        'pages'    => 0,
                    ];
                }

                if (!isset($counted[ $type ][ (int) $row['id'] ])) {
                    $counted[ $type ][ (int) $row['id'] ] = true;
                    ++$fixes[ $type ]['pages'];
                }

                $fixes[ $type ]['impact'] = max($fixes[ $type ]['impact'], $impact);

                if ((self::PRIORITY_RANK[ $priority ] ?? 0) > (self::PRIORITY_RANK[ $fixes[ $type ]['priority'] ] ?? 0)) {
                    $fixes[ $type ]['priority'] = $priority;
                }
            }
        }

        $analyzed = count($pages);
        $average  = $analyzed > 0 ? (int) round($sum / $analyzed) : null;

        $fixes = array_values($fixes);
        usort(
            $fixes,
            static fn (array $a, array $b): int => [
                self::PRIORITY_RANK[ $b['priority'] ] ?? 0,
                $b['pages'] * $b['impact'],
            ] <=> [
                self::PRIORITY_RANK[ $a['priority'] ] ?? 0,
                $a['pages'] * $a['impact'],
            ],
        );

        return [
            'average'  => $average,
            'level'    => $average === null ? 'poor' : ScoreCalculator::level_for((float) $average, $thresholds),
            'analyzed' => $analyzed,
            'selected' => $selected,
            'pages'    => $pages,
            'fixes'    => array_slice($fixes, 0, self::MAX_FIXES),
        ];
    }
}
