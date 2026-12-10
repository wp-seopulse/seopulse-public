<?php

/**
 * Syllable counting by rules, one rule set per language profile.
 *
 * It counts groups of vowels after a few language rules (silent endings, vowel pairs that are
 * pronounced apart). That is the usual approach for readability formulas: it is right for most
 * words and wrong for some, and the error is small once averaged over a text. The limits of each
 * language are in docs/READABILITY-LANGUAGES.md.
 *
 * The same algorithm exists in JavaScript (assets/src/shared/analysis/readability.ts) and gives
 * the same counts: tests/tools/compare-readability.mjs checks it.
 *
 * @package SEOPulse\Core\Text\Readability
 * @since   1.9.5
 */

declare(strict_types=1);

namespace SEOPulse\Core\Text\Readability;

if (!defined('ABSPATH')) {
    exit;
}

final class Syllables
{
    /**
     * Syllables of a word (at least 1).
     *
     * Hyphens and apostrophes join words ("c'est-à-dire"): each part is counted, and a bare
     * contraction ("l'", "d'", "don't"'s "t") adds none.
     */
    public static function count(string $word, Profile $profile): int
    {
        $word = mb_strtolower(trim($word));

        if (1 === preg_match('/[\'’\-]/u', $word)) {
            $apostrophe = 1 === preg_match('/[\'’]/u', $word);
            $total      = 0;

            foreach (preg_split('/[\'’\-]+/u', $word, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $part) {
                if ($apostrophe && in_array($part, $profile->syllables['clitics'], true)) {
                    continue;
                }

                $total += self::part($part, $profile);
            }

            return max(1, $total);
        }

        return self::part($word, $profile);
    }

    /**
     * Syllables of the words of a text.
     *
     * @param list<string> $words
     */
    public static function total(array $words, Profile $profile): int
    {
        $total = 0;

        foreach ($words as $word) {
            $total += self::count($word, $profile);
        }

        return $total;
    }

    /**
     * Syllables of a word without separators.
     */
    private static function part(string $word, Profile $profile): int
    {
        $s = $profile->syllables;

        if ($s['short'] > 0 && mb_strlen($word) <= $s['short']) {
            return 1;
        }

        foreach ($s['rules'] as [$pattern, $replacement]) {
            $word = (string) preg_replace(Profile::regex($pattern), $replacement, $word);
        }

        return max(1, (int) preg_match_all('/[' . $s['vowels'] . ']+/u', $word));
    }
}
