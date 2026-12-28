<?php

/**
 * Content length scale: five tiers and a progressive penalty.
 *
 * Pure logic (no WordPress call besides the config it receives), so it is easy to test.
 *
 * Tiers are word counts, strictly increasing. With the defaults 300 / 600 / 1000 / 1500 / 2500 the
 * tier reached by a text is the number of tiers it has passed: 0 (under 300) to 5 (2500 and more).
 * The penalty is interpolated linearly between points: one at 0 words and one per tier.
 *
 * @package SEOPulse\Modules\Content
 * @since 1.9.5
 */

declare(strict_types=1);

namespace SEOPulse\Modules\Content;

if (!defined('ABSPATH')) {
    exit();
}

final class ContentLengthScale
{
    public const DEFAULT_TIERS = [300, 600, 1000, 1500, 2500];
    public const DEFAULT_PENALTIES = [20, 8, 3, 1, 0, 0];

    /** Legacy config keys of versions before 1.9.5. */
    private const LEGACY_DEFAULTS = [
        'min_word_count' => 300,
        'optimal_word_count' => 600,
        'excellent_word_count' => 1500,
    ];

    /**
     * Tiers and penalties from the analyzer config, validated.
     *
     * `length_tiers` and `length_penalties` are the current keys. A site that only changed the old
     * `min_word_count` / `optimal_word_count` / `excellent_word_count` keys through the
     * `seopulse_content_analyzer_config` filter keeps working: the tiers are derived from them.
     *
     * @param array<string,mixed> $config
     * @return array{tiers: list<int>, penalties: list<int>}
     */
    public static function fromConfig(array $config): array
    {
        $tiers = self::validTiers($config['length_tiers'] ?? null);

        if ($tiers === null || $tiers === self::DEFAULT_TIERS) {
            $legacy = self::legacyTiers($config);
            $tiers = $legacy ?? ($tiers ?? self::DEFAULT_TIERS);
        }

        $penalties = self::validPenalties($config['length_penalties'] ?? null, count($tiers));
        if ($penalties === null) {
            $penalties = self::defaultPenalties(count($tiers));
        }

        return ['tiers' => $tiers, 'penalties' => $penalties];
    }

    /**
     * Number of tiers reached (0 = under the first tier).
     *
     * @param list<int> $tiers
     */
    public static function tierReached(int $words, array $tiers): int
    {
        $reached = 0;
        foreach ($tiers as $tier) {
            if ($words >= $tier) {
                ++$reached;
            }
        }

        return $reached;
    }

    /**
     * Penalty for a word count, interpolated between the points of the scale.
     *
     * @param list<int> $tiers
     * @param list<int> $penalties One value at 0 words, then one per tier.
     */
    public static function penalty(int $words, array $tiers, array $penalties): int
    {
        $words = max(0, $words);
        $from = 0;

        foreach ($tiers as $i => $to) {
            if ($words < $to) {
                $span = $to - $from;
                $gap = $penalties[$i + 1] - $penalties[$i];

                return (int) round($penalties[$i] + $gap * (($words - $from) / $span));
            }
            $from = $to;
        }

        return $penalties[count($tiers)];
    }

    /**
     * Next tier above a word count, or null at the top.
     *
     * @param list<int> $tiers
     */
    public static function nextTier(int $words, array $tiers): ?int
    {
        foreach ($tiers as $tier) {
            if ($words < $tier) {
                return $tier;
            }
        }

        return null;
    }

    /**
     * @return list<int>|null
     */
    private static function validTiers(mixed $value): ?array
    {
        if (!is_array($value) || count($value) < 2 || count($value) > 8) {
            return null;
        }

        $tiers = [];
        foreach ($value as $v) {
            if (!is_numeric($v) || (int) $v <= 0) {
                return null;
            }
            $tiers[] = (int) $v;
        }

        for ($i = 1, $n = count($tiers); $i < $n; $i++) {
            if ($tiers[$i] <= $tiers[$i - 1]) {
                return null;
            }
        }

        return $tiers;
    }

    /**
     * @return list<int>|null
     */
    private static function validPenalties(mixed $value, int $tierCount): ?array
    {
        if (!is_array($value) || count($value) !== $tierCount + 1) {
            return null;
        }

        $penalties = [];
        foreach ($value as $v) {
            if (!is_numeric($v) || (int) $v < 0 || (int) $v > 50) {
                return null;
            }
            $penalties[] = (int) $v;
        }

        return $penalties;
    }

    /**
     * Penalties for a custom number of tiers: the default curve, stretched over the tiers.
     *
     * @return list<int>
     */
    private static function defaultPenalties(int $tierCount): array
    {
        if ($tierCount === count(self::DEFAULT_TIERS)) {
            return self::DEFAULT_PENALTIES;
        }

        $penalties = [];
        $last = count(self::DEFAULT_PENALTIES) - 1;
        for ($i = 0; $i <= $tierCount; $i++) {
            $penalties[] = self::DEFAULT_PENALTIES[(int) round(($i / $tierCount) * $last)];
        }

        return $penalties;
    }

    /**
     * Tiers derived from the pre-1.9.5 keys, only when one of them was changed.
     *
     * @param array<string,mixed> $config
     * @return list<int>|null
     */
    private static function legacyTiers(array $config): ?array
    {
        $min = (int) ($config['min_word_count'] ?? self::LEGACY_DEFAULTS['min_word_count']);
        $opt = (int) ($config['optimal_word_count'] ?? self::LEGACY_DEFAULTS['optimal_word_count']);
        $best = (int) ($config['excellent_word_count'] ?? self::LEGACY_DEFAULTS['excellent_word_count']);

        if ([$min, $opt, $best] === array_values(self::LEGACY_DEFAULTS) || $min <= 0 || $opt <= $min || $best <= $opt) {
            return null;
        }

        return [$min, $opt, (int) round(($opt + $best) / 2), $best, (int) round(($best * 5) / 3)];
    }
}
