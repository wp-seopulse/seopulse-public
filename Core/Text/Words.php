<?php

/**
 * UTF-8 aware word helpers (I18N-01).
 *
 * PHP's str_word_count() only knows ASCII letters in the default locale, so "été" counts as one
 * word, "néanmoins" as two and a French text is measured with the wrong length. Same rules as
 * str_word_count for ASCII (apostrophes and hyphens inside a word stay in it), correct for every
 * script written with letters.
 *
 * @package SEOPulse
 * @since   1.10.0
 */

declare(strict_types=1);

namespace SEOPulse\Core\Text;

if (!defined('ABSPATH')) {
    exit;
}

final class Words
{
    private const PATTERN = "/[\\p{L}\\p{N}]+(?:['’\\-][\\p{L}\\p{N}]+)*/u";

    /**
     * The words of a text, in order.
     *
     * @return list<string>
     */
    public static function list(string $text): array
    {
        preg_match_all(self::PATTERN, $text, $matches);

        return $matches[0];
    }

    public static function count(string $text): int
    {
        return (int) preg_match_all(self::PATTERN, $text);
    }
}
