<?php

/**
 * Light stemmer for keyword matching: "vélos" and "vélo", "optimiser" and "optimisation", "bikes" and "biking".
 *
 * It works on a word already normalised by KeywordMatcher::normalize() (lower case, no accents) and only
 * knows French and English; any other language, and any word with a character outside a-z, comes back
 * unchanged. It is deliberately cautious: every rule has a minimum length for what is left, so that
 * different words stay different ("vent" and "vente", "port" and "porte", "station" and "stat").
 *
 * French:  plurals (x, s, aux→al, eaux→eau; a final s stays after ais/ois: français, chinois), feminine endings
 * (e, ée, euse→eur, trice→teur, ive→if, ère→er,
 *          ienne→ien, enne→en), then one of: ation, ateur, ement, ez, er, ant, ent.
 * English: Porter's steps 1a, 1b, 1c and 5a (plurals, -ed, -ing, final y and e), without the derivational steps;
 *          a final y after a consonant becomes i even without a vowel before it (try/tries).
 *
 * The same algorithm exists in JavaScript (assets/src/shared/keywordMatcher/stemmer.ts). Keep both in step:
 * the test suites share the same words (tests/fixtures/stem-corpus.json).
 *
 * @package SEOPulse
 * @since   1.9.5
 */

declare(strict_types=1);

namespace SEOPulse\Core\Text;

if (!defined('ABSPATH')) {
    exit();
}

final class Stemmer
{
    /** English words the plural rule must leave alone. */
    private const EN_INVARIANT = [
        'news',
        'series',
        'species',
        'means',
        'lens',
        'gas',
        'bus',
        'always',
        'perhaps',
        'its',
        'this',
        'has',
        'was',
        'does',
        'yes',
    ];

    /** French feminine / verb endings tried in this order: [suffix, replacement, minimum length of the result]. */
    private const FR_FEMININE = [
        ['ienne', 'ien', 5],
        ['enne', 'en', 5],
        ['euse', 'eur', 5],
        ['trice', 'teur', 5],
        ['ive', 'if', 4],
        ['ere', 'er', 5],
        ['ee', '', 4],
        ['e', '', 5],
    ];

    /** French derivational and verb endings: [suffix, minimum length of what is left]. */
    private const FR_SUFFIXES = [
        ['ation', 4],
        ['ateur', 4],
        ['ement', 4],
        ['ez', 4],
        ['er', 4],
        ['ant', 5],
        ['ent', 5],
    ];

    /**
     * Stemming language for a locale ("fr_FR", "en-US", "fr"): 'fr', 'en', or '' when it has no stemmer.
     */
    public static function languageFor(string $locale): string
    {
        $lang = strtolower(substr($locale, 0, 2));

        return in_array($lang, ['fr', 'en'], true) && (strlen($locale) === 2 || in_array($locale[2], ['_', '-'], true))
            ? $lang
            : '';
    }

    /**
     * Stem of every word of a normalised phrase.
     */
    public static function stemPhrase(string $normPhrase, string $lang): string
    {
        if ($lang === '' || $normPhrase === '') {
            return $normPhrase;
        }

        return implode(
            ' ',
            array_map(static fn(string $w): string => self::stem($w, $lang), explode(' ', $normPhrase)),
        );
    }

    /**
     * Stem of one normalised word.
     */
    public static function stem(string $word, string $lang): string
    {
        // Words of up to 3 letters are left alone in French ("vent", "mur"); English also stems "try", "sky".
        if (strlen($word) < ($lang === 'en' ? 3 : 4) || preg_match('/^[a-z]+$/D', $word) !== 1) {
            return $word;
        }

        return match ($lang) {
            'fr' => self::french($word),
            'en' => self::english($word),
            default => $word,
        };
    }

    private static function endsWith(string $w, string $suffix): bool
    {
        return str_ends_with($w, $suffix);
    }

    private static function french(string $w): string
    {
        $n = strlen($w);

        // Plurals.
        if (self::endsWith($w, 'eaux') && $n > 5) {
            $w = substr($w, 0, -1);
        } elseif (self::endsWith($w, 'aux') && $n > 5) {
            $w = substr($w, 0, -3) . 'al';
        } elseif (self::endsWith($w, 'oux') && $n > 4) {
            $w = substr($w, 0, -1);
        } elseif (self::endsWith($w, 'eux') && $n <= 5) {
            $w = substr($w, 0, -1);
        } elseif (
            self::endsWith($w, 's') &&
            !self::endsWith($w, 'ss') &&
            !($n >= 6 && (self::endsWith($w, 'ais') || self::endsWith($w, 'ois')))
        ) {
            // ("francais", "chinois" are the same in the singular and the plural: they keep their s, like "francaise")
            $w = substr($w, 0, -1);
        }

        // Feminine endings: the first rule that fits.
        foreach (self::FR_FEMININE as [$suffix, $replacement, $min]) {
            if (self::endsWith($w, $suffix) && strlen($w) - strlen($suffix) + strlen($replacement) >= $min) {
                $w = substr($w, 0, strlen($w) - strlen($suffix)) . $replacement;
                break;
            }
        }

        // Derivational and verb endings: the first rule that fits.
        foreach (self::FR_SUFFIXES as [$suffix, $min]) {
            if (self::endsWith($w, $suffix) && strlen($w) - strlen($suffix) >= $min) {
                return substr($w, 0, strlen($w) - strlen($suffix));
            }
        }

        return $w;
    }

    private static function isConsonant(string $w, int $i): bool
    {
        $c = $w[$i];
        if ($c === 'a' || $c === 'e' || $c === 'i' || $c === 'o' || $c === 'u') {
            return false;
        }
        if ($c === 'y') {
            return $i === 0 || !self::isConsonant($w, $i - 1);
        }

        return true;
    }

    /** Porter's measure: the number of vowel-consonant sequences. */
    private static function measure(string $stem): int
    {
        $m = 0;
        $prev = null;
        for ($i = 0, $len = strlen($stem); $i < $len; $i++) {
            $cons = self::isConsonant($stem, $i);
            if ($prev === false && $cons) {
                ++$m;
            }
            $prev = $cons;
        }

        return $m;
    }

    private static function hasVowel(string $stem): bool
    {
        for ($i = 0, $len = strlen($stem); $i < $len; $i++) {
            if (!self::isConsonant($stem, $i)) {
                return true;
            }
        }

        return false;
    }

    private static function endsDoubleConsonant(string $w): bool
    {
        $len = strlen($w);

        return $len >= 2 && $w[$len - 1] === $w[$len - 2] && self::isConsonant($w, $len - 1);
    }

    /** Consonant, vowel, consonant, the last one not w, x or y. */
    private static function endsCvc(string $w): bool
    {
        $len = strlen($w);
        if ($len < 3) {
            return false;
        }

        return self::isConsonant($w, $len - 3) &&
            !self::isConsonant($w, $len - 2) &&
            self::isConsonant($w, $len - 1) &&
            !in_array($w[$len - 1], ['w', 'x', 'y'], true);
    }

    private static function english(string $w): string
    {
        if (in_array($w, self::EN_INVARIANT, true)) {
            return $w;
        }

        // Step 1a: plurals.
        if (self::endsWith($w, 'sses')) {
            $w = substr($w, 0, -2);
        } elseif (self::endsWith($w, 'ies')) {
            $w = substr($w, 0, -2);
        } elseif (self::endsWith($w, 'ss') || self::endsWith($w, 'us') || self::endsWith($w, 'is')) {
            // kept: "class", "status", "analysis"
        } elseif (self::endsWith($w, 's')) {
            $w = substr($w, 0, -1);
        }

        // Step 1b: -eed, -ed, -ing.
        $stripped = false;
        if (self::endsWith($w, 'eed')) {
            if (self::measure(substr($w, 0, -3)) > 0) {
                $w = substr($w, 0, -1);
            }
        } elseif (self::endsWith($w, 'ed') && self::hasVowel(substr($w, 0, -2))) {
            $w = substr($w, 0, -2);
            $stripped = true;
        } elseif (self::endsWith($w, 'ing') && self::hasVowel(substr($w, 0, -3))) {
            $w = substr($w, 0, -3);
            $stripped = true;
        }
        if ($stripped) {
            if (self::endsWith($w, 'at') || self::endsWith($w, 'bl') || self::endsWith($w, 'iz')) {
                $w .= 'e';
            } elseif (self::endsDoubleConsonant($w) && !in_array($w[strlen($w) - 1], ['l', 's', 'z'], true)) {
                $w = substr($w, 0, -1);
            } elseif (self::measure($w) === 1 && self::endsCvc($w)) {
                $w .= 'e';
            }
        }

        // Step 1c: a final y after a consonant becomes i (study/studies, try/tries; Porter also asks for a vowel
        // before).
        if (self::endsWith($w, 'y') && strlen($w) >= 3 && self::isConsonant($w, strlen($w) - 2)) {
            $w = substr($w, 0, -1) . 'i';
        }

        // Step 5a: final e.
        if (self::endsWith($w, 'e')) {
            $stem = substr($w, 0, -1);
            $m = self::measure($stem);
            if ($m > 1 || ($m === 1 && !self::endsCvc($stem))) {
                $w = $stem;
            }
        }

        return $w;
    }
}
