<?php

/**
 * Numbers in a title: digits and numbers written out in French or English.
 *
 * A year on its own ("Guide 2026") is reported separately: it says "recent", not "list" or
 * "quantity", so the check does not treat it as the engaging signal a number like "7 tips" is.
 *
 * The words "one" and "un/une" are not counted: they are mostly pronouns and articles.
 * Written numbers are matched on normalised words (accents folded), see KeywordMatcher.
 *
 * @package SEOPulse
 * @since   1.9.5
 */

declare(strict_types=1);

namespace SEOPulse\Core\Text;

if (!defined('ABSPATH')) {
    exit;
}

final class TitleNumbers
{
    /** @var array<string, list<string>> Written numbers, normalised (no accents, lower case). */
    private const WORDS = [
        'en' => [
            'two', 'three', 'four', 'five', 'six', 'seven', 'eight', 'nine', 'ten', 'eleven', 'twelve',
            'thirteen', 'fourteen', 'fifteen', 'sixteen', 'seventeen', 'eighteen', 'nineteen', 'twenty',
            'thirty', 'forty', 'fifty', 'sixty', 'seventy', 'eighty', 'ninety', 'hundred', 'hundreds',
            'thousand', 'thousands', 'million', 'millions', 'billion', 'dozen', 'dozens',
        ],
        'fr' => [
            'deux', 'trois', 'quatre', 'cinq', 'six', 'sept', 'huit', 'neuf', 'dix', 'onze', 'douze',
            'treize', 'quatorze', 'quinze', 'seize', 'vingt', 'vingts', 'trente', 'quarante', 'cinquante',
            'soixante', 'cent', 'cents', 'mille', 'milles', 'million', 'millions', 'milliard', 'milliards',
            'dizaine', 'dizaines', 'douzaine', 'douzaines', 'centaine', 'centaines',
        ],
    ];

    /**
     * @return array{found: bool, digits: list<string>, words: list<string>, yearOnly: bool}
     */
    /**
     * Number words of a language (empty when not supported), for the editor.
     *
     * @return list<string>
     */
    public static function wordsFor(string $language): array
    {
        return self::WORDS[ strtolower(substr($language, 0, 2)) ] ?? [];
    }

    public static function analyze(string $title, string $language): array
    {
        preg_match_all('/\p{Nd}+(?:[.,\x{202F}\x{00A0}]\p{Nd}+)*/u', $title, $m);
        $digits = $m[0];

        $years = array_filter($digits, static fn (string $d): bool => preg_match('/^(?:19|20)\d{2}$/', $d) === 1);

        $words = [];
        $list  = self::WORDS[ strtolower(substr($language, 0, 2)) ] ?? [];
        if ($list !== []) {
            $normTitle = KeywordMatcher::normalize($title);
            foreach ($list as $word) {
                if (KeywordMatcher::containsPhrase($normTitle, $word)) {
                    $words[] = $word;
                }
            }
        }

        return [
            'found'    => $digits !== [] || $words !== [],
            'digits'   => array_values($digits),
            'words'    => $words,
            'yearOnly' => $digits !== [] && $words === [] && count($years) === count($digits),
        ];
    }
}
