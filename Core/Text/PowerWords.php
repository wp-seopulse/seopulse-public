<?php

/**
 * Power words for title checks: words copywriters use to attract clicks.
 *
 * Short curated lists for English and French. Other languages have no list, so the check is
 * skipped instead of giving advice that would be wrong. Lists can be extended or replaced with
 * the `seopulse_power_words` filter.
 *
 * @package SEOPulse
 * @since   1.9.5
 */

declare(strict_types=1);

namespace SEOPulse\Core\Text;

if (!defined('ABSPATH')) {
    exit;
}

final class PowerWords
{
    /** @var array<string, list<string>> Words, already without accents and in lower case. */
    private const LISTS = [
        'en' => [
            'amazing', 'best', 'complete', 'definitive', 'easy', 'effective', 'essential', 'exclusive',
            'expert', 'fast', 'free', 'guaranteed', 'guide', 'hidden', 'ideal', 'instant', 'powerful',
            'proven', 'quick', 'secret', 'simple', 'smart', 'surprising', 'ultimate', 'unique',
            'useful', 'wonderful', 'worst', 'avoid', 'mistake', 'mistakes', 'tips', 'tricks', 'now',
            'new', 'top', 'checklist', 'beginner', 'beginners', 'practical', 'remarkable',
            'incredible', 'must', 'discover', 'boost', 'save', 'improve', 'step by step', 'proven method',
        ],
        'fr' => [
            'incroyable', 'meilleur', 'meilleure', 'meilleurs', 'meilleures', 'complet', 'complete',
            'definitif', 'definitive', 'facile', 'efficace', 'essentiel', 'essentiels', 'exclusif',
            'exclusive', 'expert', 'rapide', 'gratuit', 'gratuite', 'garanti', 'garantie', 'guide',
            'secret', 'secrets', 'ideal', 'ideale', 'instantane', 'puissant', 'prouve', 'simple',
            'astuce', 'astuces', 'surprenant', 'ultime', 'unique', 'utile', 'pire', 'eviter', 'erreur',
            'erreurs', 'conseils', 'maintenant', 'nouveau', 'nouvelle', 'top', 'etape', 'etapes',
            'debutant', 'debutants', 'pratique', 'decouvrez', 'decouvrir', 'booster', 'economiser',
            'ameliorer', 'indispensable', 'infaillible', 'imbattable', 'pas a pas', 'methode eprouvee',
        ],
    ];

    /**
     * Whether a list exists for the language (two-letter code).
     */
    public static function supports(string $language): bool
    {
        return self::words($language) !== [];
    }

    /**
     * Power words found in a title.
     *
     * @return list<string>
     */
    public static function findIn(string $title, string $language): array
    {
        $words = self::words($language);
        if ($words === []) {
            return [];
        }

        // Same matching as the keyword checks: accents folded, whole words, phrases allowed.
        $normTitle = KeywordMatcher::normalize($title);
        $found     = [];
        foreach ($words as $word) {
            if ($word !== '' && !in_array($word, $found, true) && KeywordMatcher::containsPhrase($normTitle, $word)) {
                $found[] = $word;
            }
        }

        return $found;
    }

    /**
     * @return list<string>
     */
    /**
     * The normalised list in use for a language (after the filter), for the editor.
     *
     * @return list<string>
     */
    public static function listFor(string $language): array
    {
        return self::words($language);
    }

    private static function words(string $language): array
    {
        $words = self::LISTS[ strtolower(substr($language, 0, 2)) ] ?? [];

        /**
         * Filters the power words used by the title check.
         *
         * @since 1.9.5
         * @param list<string> $words    Words without accents, in lower case.
         * @param string       $language Two-letter language code.
         */
        $words = apply_filters('seopulse_power_words', $words, strtolower(substr($language, 0, 2)));

        return is_array($words) ? array_values(array_map(
            static fn ($w): string => KeywordMatcher::normalize((string) $w),
            $words,
        )) : [];
    }
}
