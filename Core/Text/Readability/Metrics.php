<?php

/**
 * Readability measures of a text for a language profile: counts, score, level, transition words, passive voice.
 *
 * @package SEOPulse\Core\Text\Readability
 * @since   1.9.5
 */

declare(strict_types=1);

namespace SEOPulse\Core\Text\Readability;

use SEOPulse\Core\Text\Words;

if (!defined('ABSPATH')) {
    exit();
}

final class Metrics
{
    /** @var array<string, string> Compiled transition patterns, by profile. */
    private static array $transitionPatterns = [];

    /**
     * The sentences of a text: what lies between . ! ? and holds at least one word.
     *
     * Abbreviations and decimals ("z. B.", "3.5") also end a sentence here, like in the other
     * length checks: the same text gives the same sentence count everywhere.
     *
     * @return list<string>
     */
    public static function sentences(string $text): array
    {
        $parts = preg_split('/[.!?]+/', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_values(array_filter($parts, static fn(string $part): bool => Words::count($part) > 0));
    }

    /**
     * Counts a text needs for the formula of its profile.
     *
     * @return array{words: int, sentences: int, syllables: int, letters: int}
     */
    public static function stats(string $text, Profile $profile): array
    {
        $words = Words::list(mb_strtolower($text));

        return [
            'words' => count($words),
            'sentences' => count(self::sentences($text)),
            // Gulpease counts letters, the others syllables: only what the formula uses is computed.
            'syllables' => 'flesch' === $profile->formula['type'] ? Syllables::total($words, $profile) : 0,
            'letters' =>
                'gulpease' === $profile->formula['type']
                    ? (int) preg_match_all('/[\p{L}\p{N}]/u', implode('', $words))
                    : 0,
        ];
    }

    /**
     * Readability score, 0 (hardest) to 100 (easiest); null when the text has no word or no sentence.
     *
     * @param array{words: int, sentences: int, syllables: int, letters: int} $stats
     */
    public static function score(array $stats, Profile $profile): ?float
    {
        if ($stats['words'] < 1 || $stats['sentences'] < 1) {
            return null;
        }

        $f = $profile->formula;
        $words = (float) $stats['words'];

        $score =
            'gulpease' === $f['type']
                ? $f['base'] +
                    $f['sentences'] * ($stats['sentences'] / $words) -
                    $f['letters'] * ($stats['letters'] / $words)
                : $f['constant'] -
                    $f['asl'] * ($words / $stats['sentences']) -
                    $f['asw'] * ($stats['syllables'] / $words);

        return max(0.0, min(100.0, $score));
    }

    /**
     * Where a score stands against the limits of the profile.
     *
     * @return string 'very_difficult' | 'difficult' | 'acceptable' | 'good' | 'optimal'
     */
    public static function band(float $score, Profile $profile, ?int $target = null, ?int $optimal = null): string
    {
        $b = $profile->bands;

        if ($score < $b['error']) {
            return 'very_difficult';
        }

        if ($score < $b['warning']) {
            return 'difficult';
        }

        if ($score < ($target ?? $b['target'])) {
            return 'acceptable';
        }

        return $score >= ($optimal ?? $b['optimal']) ? 'optimal' : 'good';
    }

    /**
     * Reading level of a score, in words ("Standard", "Difficult"...), on the scale of the profile.
     */
    public static function level(float $score, Profile $profile): string
    {
        foreach ($profile->levels as [$min, $key]) {
            if ($score >= $min) {
                return self::levelLabel($key);
            }
        }

        return self::levelLabel('very_difficult');
    }

    /**
     * Translated name of a level key.
     */
    public static function levelLabel(string $key): string
    {
        switch ($key) {
            case 'very_easy':
                return __('Very Easy', 'seopulse');
            case 'easy':
                return __('Easy', 'seopulse');
            case 'fairly_easy':
                return __('Fairly Easy', 'seopulse');
            case 'standard':
                return __('Standard', 'seopulse');
            case 'fairly_difficult':
                return __('Fairly Difficult', 'seopulse');
            case 'difficult':
                return __('Difficult', 'seopulse');
            default:
                return __('Very Difficult', 'seopulse');
        }
    }

    /**
     * Whether a sentence holds a transition word or phrase of the list (whole words only).
     *
     * @param list<string>|null $transitions The words to look for (default: the list of the profile).
     */
    public static function hasTransition(string $sentence, Profile $profile, ?array $transitions = null): bool
    {
        $list = $transitions ?? $profile->transitions;

        if ([] === $list) {
            return false;
        }

        $key = $profile->code . ':' . md5(implode("\n", $list));

        if (!isset(self::$transitionPatterns[$key])) {
            // Longest first, so "en effet" wins over "en"; whole words, so "thus" is not in "enthusiasm".
            usort($list, static fn(string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));
            $alternatives = implode(
                '|',
                array_map(
                    static fn(string $word): string => preg_quote(str_replace('’', "'", mb_strtolower($word)), '/'),
                    $list,
                ),
            );

            self::$transitionPatterns[$key] = '/(?<![\p{L}\p{N}])(?:' . $alternatives . ')(?![\p{L}\p{N}])/u';
        }

        return 1 === preg_match(self::$transitionPatterns[$key], str_replace('’', "'", mb_strtolower($sentence)));
    }

    /**
     * Whether a sentence looks like passive voice (an approximation: see the limits of each language).
     */
    public static function isPassive(string $sentence, Profile $profile): bool
    {
        foreach ($profile->passive as $pattern) {
            if (1 === preg_match('/' . str_replace('/', '\/', $pattern) . '/iu', $sentence)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Forgets the compiled patterns (tests, or a filter that changes the lists).
     */
    public static function reset(): void
    {
        self::$transitionPatterns = [];
    }
}
