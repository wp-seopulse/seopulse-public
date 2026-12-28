<?php

/**
 * Checks content word count against a five-tier scale with a progressive penalty.
 *
 * Default tiers: 300 / 600 / 1000 / 1500 / 2500 words (config keys `length_tiers` and
 * `length_penalties`, filter `seopulse_content_analyzer_config`). The penalty is interpolated
 * between tiers, so every added paragraph moves the score a little instead of at three thresholds.
 *
 * @package SEOPulse\Modules\Content\Checks
 * @since 1.0.0
 */

declare(strict_types=1);

namespace SEOPulse\Modules\Content\Checks;

if (!defined('ABSPATH')) {
    exit();
}

use SEOPulse\Modules\Content\AnalysisRules;
use SEOPulse\Modules\Content\CheckResult;
use SEOPulse\Modules\Content\ContentLengthScale;

/**
 * ContentLengthCheck class
 */
class ContentLengthCheck implements ContentCheck
{
    public function getName(): string
    {
        return 'content_length';
    }

    public function run(AnalysisContext $context): CheckResult
    {
        $words = $context->wordCount;
        $scale = ContentLengthScale::fromConfig($context->config);
        $tiers = $scale['tiers'];

        $tier = ContentLengthScale::tierReached($words, $tiers);
        $next = ContentLengthScale::nextTier($words, $tiers);
        $remaining = $next !== null ? $next - $words : 0;
        $penalty = ContentLengthScale::penalty($words, $tiers, $scale['penalties']);

        $data = [
            'length_tier' => $tier,
            'tier_count' => count($tiers),
            'next_tier' => $next,
            'words_to_next' => $remaining,
        ];

        // Outcome of the rules table: the level reached, or "top" past the last level.
        $code = $next === null ? 'top' : 'tier' . min($tier, 4);
        $vars =
            $next === null
                ? [$words]
                : [$words, AnalysisRules::fill(AnalysisRules::plurals()['more_words'], [$remaining, $next])];

        // Post types where length means little (media pages…): shown for information, never penalised.
        if ($this->isLengthIrrelevant($context->post)) {
            $data['tier'] = 'secondary';

            return new CheckResult(
                $this->getName(),
                'success',
                AnalysisRules::line($this->getName(), $code, $vars)['message'],
                0,
                [],
                [],
                $data,
            );
        }

        // The recommendation's impact is what the next level would win back.
        $nextPenalty = $next !== null ? ContentLengthScale::penalty($next, $tiers, $scale['penalties']) : $penalty;
        $data['penalty'] = $penalty;
        $data['impact'] = max(1, $penalty - $nextPenalty);

        return AnalysisRules::result($this->getName(), $code, $vars, $data, [$words, $remaining, (int) $next]);
    }

    /**
     * Whether the post type is one where word count is not a quality signal.
     */
    private function isLengthIrrelevant(\WP_Post $post): bool
    {
        return self::isIrrelevantFor($post);
    }

    /**
     * Whether the length of this post means little (also used by the score cap).
     */
    public static function isIrrelevantFor(\WP_Post $post): bool
    {
        /**
         * Post types for which the content length check is informative only (no penalty, secondary).
         *
         * @since 1.9.5
         * @param string[] $post_types Default: attachment.
         * @param \WP_Post $post       The analysed post.
         */
        $types = apply_filters('seopulse_content_length_secondary_post_types', ['attachment'], $post);

        return is_array($types) && in_array($post->post_type, $types, true);
    }
}
