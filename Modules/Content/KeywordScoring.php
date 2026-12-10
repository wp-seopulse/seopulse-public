<?php

/**
 * How the focus keywords add up in a check
 *
 * Each keyword is checked on its own (see KeywordBreakdown). The check then shows the worst outcome
 * (an error before a warning before a success, then the higher penalty, then the first keyword) and
 * costs the weighted average of the keywords' penalties: the primary keyword counts `primary_weight`
 * times (2 by default), each secondary keyword once. With a single keyword, the penalty is the check's own.
 *
 * Filters:
 *  - `seopulse_keyword_scoring`: 'each' (default) or 'any', the behaviour before 1.9.5: a check passes
 *    when any of the keywords passes it, and the first keyword stands for all.
 *  - `seopulse_keyword_primary_weight`: weight of the primary keyword (integer, 1 or more; 1 = all equal).
 *
 * The browser has the same rules (assets/src/shared/analysis/keywordScoring.ts).
 *
 * @package SEOPulse\Modules\Content
 * @since 1.9.5
 */

declare(strict_types=1);

namespace SEOPulse\Modules\Content;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * KeywordScoring class
 */
final class KeywordScoring
{
    /** Checks the primary keyword alone stands for: they do not cost points, only the primary's position matters. */
    public const PRIMARY_ONLY = ['keyword_title_position'];

    private const SEVERITY = ['error' => 2, 'warning' => 1, 'success' => 0];

    /**
     * 'each' (every keyword counts) or 'any' (legacy).
     */
    public static function mode(): string
    {
        /**
         * Filters how several focus keywords add up in the checks.
         *
         * @since 1.9.5
         * @param string $mode 'each' or 'any'.
         */
        return 'any' === apply_filters('seopulse_keyword_scoring', 'each') ? 'any' : 'each';
    }

    public static function perKeyword(): bool
    {
        return 'each' === self::mode();
    }

    /**
     * Weight of the primary keyword; every secondary keyword weighs 1.
     */
    public static function primaryWeight(): int
    {
        /**
         * Filters the weight of the primary focus keyword against each secondary one.
         *
         * @since 1.9.5
         * @param int $weight Default 2. 1 makes all the keywords count the same.
         */
        return max(1, (int) apply_filters('seopulse_keyword_primary_weight', 2));
    }

    /** Checks whose message names the keyword. */
    private const NAMED = ['keyword_in_title', 'keyword_in_content'];

    /**
     * The result of a presence / position check for every keyword. Null when it does not apply
     * (no first paragraph, for example): the check then stays silent.
     */
    public static function presence(Checks\AnalysisContext $context, string $check): ?CheckResult
    {
        $r = self::resolve($check, KeywordBreakdown::codesFor($context, $check));
        if (null === $r) {
            return null;
        }

        $vars = in_array($check, self::NAMED, true) ? [(string) ($context->focusKeywords[ $r['index'] ] ?? '')] : [];

        return AnalysisRules::result($check, $r['code'], $vars, ['penalty' => $r['penalty']]);
    }

    /**
     * The keyword density check for every keyword: the worst one is shown, with its own density.
     */
    public static function density(Checks\AnalysisContext $context): ?CheckResult
    {
        $r = self::resolve('keyword_density', KeywordBreakdown::codesFor($context, 'keyword_density'));
        if (null === $r) {
            return null;
        }

        $density = KeywordBreakdown::densities($context)[ $r['index'] ] ?? 0.0;

        return AnalysisRules::result(
            'keyword_density',
            $r['code'],
            [$density],
            ['penalty' => $r['penalty']],
            'low' === $r['code'] ? [$density, $context->config['keyword_density_min']] : null,
        );
    }

    /**
     * What a check shows and costs, from the outcome code of each keyword.
     *
     * @param string                $check Check name.
     * @param array<int, ?string>   $codes Outcome code per keyword (same order as the keywords); null: does not apply.
     * @return array{code: string, index: int, penalty: int}|null Null when no keyword has an outcome.
     */
    public static function resolve(string $check, array $codes): ?array
    {
        $table = AnalysisRules::outcomes()[ $check ];
        $rows  = [];
        foreach ($codes as $i => $code) {
            if (null === $code || !isset($table[ $code ])) {
                continue;
            }
            if (in_array($check, self::PRIMARY_ONLY, true) && 0 !== $i) {
                continue;
            }
            $rows[ $i ] = $code;
        }

        if ($rows === []) {
            return null;
        }

        $pw        = self::primaryWeight();
        $sum       = 0.0;
        $weights   = 0;
        $bestIndex = null;
        $bestKey   = null;
        foreach ($rows as $i => $code) {
            $spec   = $table[ $code ];
            $weight = 0 === $i ? $pw : 1;
            $sum   += $weight * (int) $spec['p'];
            $weights += $weight;

            $key = [self::SEVERITY[ $spec['s'] ] ?? 0, (int) $spec['p']];
            if (null === $bestKey || $key > $bestKey) {
                $bestKey   = $key;
                $bestIndex = $i;
            }
        }

        return [
            'code'    => $rows[ $bestIndex ],
            'index'   => (int) $bestIndex,
            'penalty' => (int) round($sum / $weights),
        ];
    }
}
