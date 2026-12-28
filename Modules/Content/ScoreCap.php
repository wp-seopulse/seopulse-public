<?php

/**
 * Cap of the global score when essential tests cannot be evaluated.
 *
 * The score is 100 minus penalties: a test that stays silent (no focus keyword) or that has little to
 * say (a very short text) costs nothing, so a poor article could reach "excellent". Here, while an
 * essential test is not evaluable, the global score cannot go above the "excellent" threshold: the
 * level stops at "good" and the sidebar says why. Tests that do not apply to a post (images when there
 * are none, the length of an attachment) stay out of the picture, as before.
 *
 * Only the global score is capped; the module scores are unchanged. Pure logic, no database call.
 *
 * @package SEOPulse\Modules\Content
 * @since 1.9.5
 */

declare(strict_types=1);

namespace SEOPulse\Modules\Content;

if (!defined('ABSPATH')) {
    exit();
}

use SEOPulse\Core\Constants\PostMeta;

final class ScoreCap
{
    /** Option: 'on' (default) or 'off', to go back to the scores of version 1.9.4 and earlier. */
    public const OPTION = 'seopulse_score_cap_mode';

    public const NO_KEYWORD = 'no_keyword';
    public const SHORT_CONTENT = 'short_content';

    /** Readability is not evaluated under this many words, whatever the filters say. */
    public const MIN_WORDS_FLOOR = 100;

    /**
     * The rules in force.
     *
     * @param \WP_Post|null       $post          The analysed post.
     * @param array<string,int>   $thresholds    Level thresholds (the cap is just under "excellent").
     * @param array<string,mixed> $contentConfig ContentAnalyzer config (the first length tier is the minimum size).
     * @return array{enabled: bool, max_score: int, min_words: int, require_keyword: bool, length_irrelevant: bool}
     */
    public static function config(?\WP_Post $post, array $thresholds, array $contentConfig): array
    {
        $tiers = ContentLengthScale::fromConfig($contentConfig)['tiers'];

        $defaults = [
            'enabled' => get_option(self::OPTION, 'on') !== 'off',
            'max_score' => max(0, (int) ($thresholds['excellent'] ?? 80) - 1),
            'min_words' => (int) ($tiers[0] ?? 300),
            'require_keyword' => true,
            // Attachments and the like: the length means little, so a short text is no reason to cap.
            'length_irrelevant' => $post !== null && Checks\ContentLengthCheck::isIrrelevantFor($post),
        ];

        /**
         * Filters the cap of the global score.
         *
         * Keys: `enabled` (false switches the cap off), `max_score` (highest score while capped),
         * `min_words` (under this size a text is too short to be evaluated), `require_keyword`
         * (a focus keyword is needed to reach "excellent"), `length_irrelevant`.
         *
         * @since 1.9.5
         * @param array<string,mixed> $config Default rules.
         * @param \WP_Post|null       $post   The analysed post.
         */
        $filtered = apply_filters('seopulse_score_cap', $defaults, $post);
        $config = is_array($filtered) ? array_merge($defaults, $filtered) : $defaults;

        return [
            'enabled' => (bool) $config['enabled'],
            'max_score' => max(0, min(100, (int) $config['max_score'])),
            'min_words' => max(self::MIN_WORDS_FLOOR, (int) $config['min_words']),
            'require_keyword' => (bool) $config['require_keyword'],
            'length_irrelevant' => (bool) $config['length_irrelevant'],
        ];
    }

    /**
     * Essential tests that cannot be evaluated.
     *
     * @param int                 $keywords Number of focus keywords.
     * @param int                 $words    Word count of the content.
     * @param array<string,mixed> $config   Result of config().
     * @return list<string>
     */
    public static function reasons(int $keywords, int $words, array $config): array
    {
        if (empty($config['enabled'])) {
            return [];
        }

        $reasons = [];
        if (!empty($config['require_keyword']) && $keywords < 1) {
            $reasons[] = self::NO_KEYWORD;
        }
        if (empty($config['length_irrelevant']) && $words < (int) $config['min_words']) {
            $reasons[] = self::SHORT_CONTENT;
        }

        return $reasons;
    }

    /**
     * Keyword and word counts out of the module results of the score calculation.
     *
     * @param array<string,mixed> $moduleResults Results by module (as ScoreCalculator builds them).
     * @return array{int,int}|null null when the content module did not run (nothing to judge).
     */
    public static function countsFrom(array $moduleResults): ?array
    {
        $data = $moduleResults['content']['data'] ?? null;
        if (!is_array($data) || !isset($data['length']['word_count'])) {
            return null;
        }
        $keywords = $data['keywords']['focus_keywords'] ?? [];

        return [is_array($keywords) ? count($keywords) : 0, (int) $data['length']['word_count']];
    }

    /**
     * Applies the cap.
     *
     * @param int                 $score   Score before the cap.
     * @param list<string>        $reasons Result of reasons().
     * @param array<string,mixed> $config  Result of config().
     * @return array{score: int, applied: bool, max_score: int, uncapped_score: int, reasons: list<string>, notes:
     *     list<string>, mode: string}
     */
    public static function apply(int $score, array $reasons, array $config): array
    {
        $max = (int) $config['max_score'];
        $applied = $reasons !== [] && $score > $max;

        return [
            'score' => $applied ? $max : $score,
            'applied' => $applied,
            'max_score' => $max,
            'uncapped_score' => $score,
            'reasons' => $reasons,
            'notes' => array_map(static fn(string $r): string => self::message($r, $config), $reasons),
            'mode' => !empty($config['enabled']) ? 'on' : 'off',
            'min_words' => (int) ($config['min_words'] ?? 300),
        ];
    }

    /**
     * Keeps, with the post, what the metabox, the list columns and the dashboard need to explain a capped
     * score; removes it when the score is not capped. Reasons are stored, not sentences: the text is
     * written in the language of whoever reads it.
     *
     * @param array<string,mixed> $cap The `score_cap` of an analysis (see apply()).
     */
    public static function persist(int $postId, array $cap): void
    {
        if (empty($cap['applied'])) {
            delete_post_meta($postId, PostMeta::SCORE_CAP);

            return;
        }

        update_post_meta($postId, PostMeta::SCORE_CAP, [
            'max_score' => (int) ($cap['max_score'] ?? 0),
            'uncapped_score' => (int) ($cap['uncapped_score'] ?? 0),
            'reasons' => array_values(array_map('strval', (array) ($cap['reasons'] ?? []))),
            'min_words' => (int) ($cap['min_words'] ?? 300),
        ]);
    }

    /**
     * The cap kept with a post, with its sentences, or null when its score is not capped.
     *
     * @return array{applied: true, max_score: int, uncapped_score: int, reasons: list<string>, notes:
     *     list<string>}|null
     */
    public static function stored(int $postId): ?array
    {
        $raw = get_post_meta($postId, PostMeta::SCORE_CAP, true);
        if (!is_array($raw) || empty($raw['reasons']) || !is_array($raw['reasons'])) {
            return null;
        }

        $reasons = array_values(
            array_filter(
                array_map('strval', $raw['reasons']),
                static fn(string $r): bool => in_array($r, [self::NO_KEYWORD, self::SHORT_CONTENT], true),
            ),
        );
        if ($reasons === []) {
            return null;
        }

        $config = ['min_words' => (int) ($raw['min_words'] ?? 300)];

        return [
            'applied' => true,
            'max_score' => (int) ($raw['max_score'] ?? 0),
            'uncapped_score' => (int) ($raw['uncapped_score'] ?? 0),
            'reasons' => $reasons,
            'notes' => array_map(static fn(string $r): string => self::message($r, $config), $reasons),
        ];
    }

    /**
     * One plain sentence for a capped score: the limit, then each reason.
     *
     * @param array<string,mixed> $cap Result of stored() or the `score_cap` of an analysis.
     */
    public static function explanation(array $cap): string
    {
        return trim(
            sprintf(
                /* translators: %d: highest score while capped */
                __('Score limited to %d.', 'seopulse'),
                (int) ($cap['max_score'] ?? 0),
            ) .
                ' ' .
                implode(' ', array_map('strval', (array) ($cap['notes'] ?? []))),
        );
    }

    /**
     * Sentence explaining a reason (translated, sent to the editor too).
     *
     * @param array<string,mixed> $config
     */
    public static function message(string $reason, array $config): string
    {
        if ($reason === self::NO_KEYWORD) {
            return __(
                'No focus keyword: the keyword tests cannot be evaluated, so the score stays below "excellent". Add a focus keyword.',
                'seopulse',
            );
        }

        return sprintf(
            /* translators: %d: minimum number of words */
            __(
                'Content under %d words: too short for the tests to be meaningful, so the score stays below "excellent".',
                'seopulse',
            ),
            (int) ($config['min_words'] ?? 300),
        );
    }

    /**
     * What the editor needs to apply the same cap to its instant score.
     *
     * @param array<string,mixed> $config Result of config().
     * @return array<string,mixed>
     */
    public static function export(array $config): array
    {
        return $config + [
            'messages' => [
                self::NO_KEYWORD => self::message(self::NO_KEYWORD, $config),
                self::SHORT_CONTENT => self::message(self::SHORT_CONTENT, $config),
            ],
        ];
    }
}
