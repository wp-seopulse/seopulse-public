<?php

/**
 * Keyword matching used by every content check (title, description, slug, headings, density…).
 *
 * The same algorithm exists in JavaScript (assets/src/shared/keywordMatcher.ts). Keep both in step:
 * the test suites share the same cases.
 *
 * normalize():
 *  1. lower case;
 *  2. Unicode NFD, then removal of the combining marks U+0300–U+036F ("été" → "ete");
 *  3. letters that do not decompose: œ→oe, æ→ae, ß→ss, ø→o, đ/ð→d, þ→th, ł→l, ı→i, ĳ→ij, final sigma→sigma;
 *  4. soft hyphens and zero-width characters removed;
 *  5. everything that is not a letter, a combining mark or a digit becomes a space, which covers
 *     typographic apostrophes, every kind of dash and no-break spaces ("l’été" → "l ete").
 *
 * Matching works on whole words: the normalised text and keyword are split on spaces and the
 * keyword must appear as a run of consecutive words ("ski" is not found in "skiing"). Scripts
 * written without spaces (Chinese, Japanese, Korean, Thai…) use a plain substring match.
 *
 * By default a word only equals itself. The filter `seopulse_keyword_soft_match` turns on a
 * tolerance for simple plural endings (s, x, es).
 *
 * Keyword matching can also compare words by their stem ("vélos" = "vélo", "optimisation" = "optimiser", see
 * Stemmer): the analysers set the language of the content with setStemLanguage() / withStemLanguage(), and
 * the keyword checks ask for it with the `$stem` argument. Word lists (power words, tone) never use it.
 *
 * @package SEOPulse
 * @since   1.9.5
 */

declare(strict_types=1);

namespace SEOPulse\Core\Text;

if (!defined('ABSPATH')) {
    exit();
}

final class KeywordMatcher
{
    /** Scripts without spaces between words. */
    private const UNSPACED = '/[\p{Han}\p{Hiragana}\p{Katakana}\p{Hangul}\p{Thai}\p{Lao}\p{Khmer}\p{Myanmar}]/u';

    /** Letters that Unicode does not decompose. */
    private const SPECIAL = [
        "\u{153}" => 'oe',
        "\u{E6}" => 'ae',
        "\u{DF}" => 'ss',
        "\u{F8}" => 'o',
        "\u{111}" => 'd',
        "\u{F0}" => 'd',
        "\u{FE}" => 'th',
        "\u{142}" => 'l',
        "\u{131}" => 'i',
        "\u{133}" => 'ij',
        "\u{3C2}" => "\u{3C3}",
    ];

    /** @var array<string, string>|null Fallback table when the intl extension is missing. */
    private static ?array $diacritics = null;

    /** Stemming language of the content being analysed ('fr', 'en' or '' for none). */
    private static string $stemLanguage = '';

    /** @var array<string, array<string, string>> Stem of each word seen, by language. */
    private static array $stemCache = [];

    /**
     * Normalised form used for every comparison.
     */
    public static function normalize(string $text): string
    {
        if ($text === '') {
            return '';
        }

        $text = mb_strtolower($text, 'UTF-8');
        $text = self::decompose($text);
        $text = (string) preg_replace('/[\x{0300}-\x{036F}]/u', '', $text);
        $text = strtr($text, self::SPECIAL);
        $text = (string) preg_replace('/[\x{00AD}\x{200B}-\x{200D}\x{2060}\x{FEFF}]/u', '', $text);
        $text = (string) preg_replace('/[^\p{L}\p{M}\p{N}]+/u', ' ', $text);

        return trim($text);
    }

    /**
     * Whether soft matching (simple plurals) is on. Off by default.
     */
    public static function isSoft(): bool
    {
        /**
         * Turns on tolerant keyword matching: "chaussure" also matches "chaussures", "dress" matches "dresses".
         *
         * @since 1.9.5
         * @param bool $soft Default false (exact whole words).
         */
        return (bool) apply_filters('seopulse_keyword_soft_match', false);
    }

    /**
     * Sets the language whose stems the keyword checks compare ('fr', 'en', or '' for exact words).
     *
     * @return string The previous language, to restore it.
     */
    public static function setStemLanguage(string $lang): string
    {
        $previous = self::$stemLanguage;
        self::$stemLanguage = in_array($lang, ['fr', 'en'], true) ? $lang : '';

        return $previous;
    }

    public static function stemLanguage(): string
    {
        return self::$stemLanguage;
    }

    /**
     * Runs a callback with a stemming language, then puts the previous one back.
     *
     * @template T
     * @param callable():T $callback
     * @return T
     */
    public static function withStemLanguage(string $lang, callable $callback): mixed
    {
        $previous = self::setStemLanguage($lang);
        try {
            return $callback();
        } finally {
            self::setStemLanguage($previous);
        }
    }

    private static function stemOf(string $word, string $lang): string
    {
        if (isset(self::$stemCache[$lang][$word])) {
            return self::$stemCache[$lang][$word];
        }
        if (count(self::$stemCache[$lang] ?? []) > 50000) {
            self::$stemCache[$lang] = [];
        }

        return self::$stemCache[$lang][$word] = Stemmer::stem($word, $lang);
    }

    /**
     * Whether a normalised text contains a normalised keyword.
     *
     * @param bool $stem Compare words by their stem, in the language set by setStemLanguage() (keyword checks only).
     */
    public static function containsPhrase(string $normText, string $normKeyword, bool $stem = false): bool
    {
        return self::positionOf($normText, $normKeyword, $stem) >= 0;
    }

    /**
     * Number of non-overlapping occurrences.
     *
     * @param bool $stem Compare words by their stem (keyword checks only).
     */
    public static function countPhrase(string $normText, string $normKeyword, bool $stem = false): int
    {
        if ($normKeyword === '' || $normText === '') {
            return 0;
        }

        if (preg_match(self::UNSPACED, $normKeyword) === 1) {
            return mb_substr_count($normText, $normKeyword);
        }

        $words = explode(' ', $normText);
        $kw = explode(' ', $normKeyword);
        $soft = self::isSoft();
        $lang = $stem ? self::$stemLanguage : '';
        $stems = $lang !== '' ? array_map(static fn(string $w): string => self::stemOf($w, $lang), $kw) : [];
        $n = count($kw);
        $count = 0;

        for ($i = 0, $max = count($words) - $n; $i <= $max; $i++) {
            if (self::matchesAt($words, $kw, $i, $soft, $lang, $stems)) {
                ++$count;
                $i += $n - 1;
            }
        }

        return $count;
    }

    /**
     * Character offset of the first occurrence in a normalised text, or -1.
     *
     * @param bool $stem Compare words by their stem (keyword checks only).
     */
    public static function positionOf(string $normText, string $normKeyword, bool $stem = false): int
    {
        if ($normKeyword === '' || $normText === '') {
            return -1;
        }

        if (preg_match(self::UNSPACED, $normKeyword) === 1) {
            $pos = mb_strpos($normText, $normKeyword);

            return $pos === false ? -1 : $pos;
        }

        $words = explode(' ', $normText);
        $kw = explode(' ', $normKeyword);
        $soft = self::isSoft();
        $lang = $stem ? self::$stemLanguage : '';
        $stems = $lang !== '' ? array_map(static fn(string $w): string => self::stemOf($w, $lang), $kw) : [];
        $offset = 0;

        for ($i = 0, $max = count($words) - count($kw); $i <= $max; $i++) {
            if (self::matchesAt($words, $kw, $i, $soft, $lang, $stems)) {
                return $offset;
            }
            $offset += mb_strlen($words[$i]) + 1;
        }

        return -1;
    }

    /**
     * @param list<string> $words
     * @param list<string> $kw
     * @param list<string> $kwStems Stem of each keyword word (empty when stems are not compared).
     */
    private static function matchesAt(
        array $words,
        array $kw,
        int $at,
        bool $soft,
        string $lang = '',
        array $kwStems = [],
    ): bool {
        foreach ($kw as $j => $word) {
            $candidate = $words[$at + $j];
            if ($candidate === $word) {
                continue;
            }
            if ($soft && self::softEquals($candidate, $word)) {
                continue;
            }
            if ($lang !== '' && self::stemOf($candidate, $lang) === $kwStems[$j]) {
                continue;
            }

            return false;
        }

        return true;
    }

    /**
     * Simple plural tolerance: the word, the word with s/x/es added, or the word with one of those removed.
     */
    private static function softEquals(string $candidate, string $word): bool
    {
        if (mb_strlen($word) < 3) {
            return false;
        }

        if (in_array($candidate, [$word . 's', $word . 'x', $word . 'es'], true)) {
            return true;
        }

        foreach (['es', 's', 'x'] as $ending) {
            $len = mb_strlen($ending);
            if (
                mb_substr($word, -$len) === $ending &&
                mb_strlen($word) - $len >= 3 &&
                $candidate === mb_substr($word, 0, mb_strlen($word) - $len)
            ) {
                return true;
            }
        }

        return false;
    }

    private static function decompose(string $text): string
    {
        if (function_exists('normalizer_normalize')) {
            // 4 = Normalizer::FORM_D (the constant is not available without intl).
            $out = normalizer_normalize($text, 4);
            if (is_string($out)) {
                return $out;
            }
        }

        if (self::$diacritics === null) {
            $map = require __DIR__ . '/diacritics-map.php';
            self::$diacritics = is_array($map) ? $map : [];
        }

        return strtr($text, self::$diacritics);
    }
}
