<?php

/**
 * Title tone from a small word list (English and French).
 *
 * Method, deliberately simple: the title is normalised (KeywordMatcher), each word is looked up
 * in a positive and a negative list, and a negator (not, never, without, pas, jamais, sans…) within
 * the two words before flips the word ("sans risque" counts as positive). The tone is "positive"
 * or "negative" when one side wins, "mixed" when both sides are present in equal number, and
 * "neutral" when no word is found.
 *
 * Limits, on purpose: no grammar, no irony, no context, and only these two languages. A negative
 * tone is not an error ("mistakes to avoid" works well); the point is that a title with no
 * emotional signal at all is easier to scroll past. Lists can be changed with the
 * `seopulse_sentiment_words` filter.
 *
 * @package SEOPulse
 * @since   1.9.5
 */

declare(strict_types=1);

namespace SEOPulse\Core\Text;

if (!defined('ABSPATH')) {
    exit();
}

final class SentimentLexicon
{
    /** @var array<string, array{positive: list<string>, negative: list<string>, negators: list<string>}> */
    private const LISTS = [
        'en' => [
            'positive' => [
                'best',
                'better',
                'great',
                'good',
                'easy',
                'amazing',
                'awesome',
                'perfect',
                'love',
                'loved',
                'beautiful',
                'happy',
                'success',
                'successful',
                'win',
                'wins',
                'winning',
                'benefit',
                'benefits',
                'safe',
                'free',
                'fast',
                'simple',
                'proven',
                'powerful',
                'effective',
                'improve',
                'boost',
                'enjoy',
                'wonderful',
                'excellent',
                'ultimate',
                'smart',
                'healthy',
                'gain',
                'save',
                'reliable',
                'brilliant',
                'stunning',
                'inspiring',
                'favorite',
                'favourite',
                'delicious',
                'fun',
                'secure',
            ],
            'negative' => [
                'worst',
                'worse',
                'bad',
                'terrible',
                'awful',
                'mistake',
                'mistakes',
                'fail',
                'fails',
                'failure',
                'avoid',
                'danger',
                'dangerous',
                'risk',
                'risks',
                'risky',
                'problem',
                'problems',
                'pain',
                'painful',
                'hate',
                'ugly',
                'scam',
                'fake',
                'wrong',
                'broken',
                'warning',
                'stop',
                'ruin',
                'disaster',
                'costly',
                'difficult',
                'fear',
                'toxic',
                'deadly',
                'harmful',
                'useless',
                'lose',
                'loss',
                'losing',
                'crisis',
                'death',
                'trap',
                'traps',
                'nightmare',
            ],
            'negators' => ['not', 'no', 'never', 'without', 'cannot', 'don', 'doesn', 'didn', 'isn', 'aren', 'wasn'],
        ],
        'fr' => [
            'positive' => [
                'meilleur',
                'meilleure',
                'meilleurs',
                'meilleures',
                'super',
                'genial',
                'geniale',
                'excellent',
                'excellente',
                'facile',
                'parfait',
                'parfaite',
                'magnifique',
                'heureux',
                'reussite',
                'reussir',
                'gagner',
                'gain',
                'gratuit',
                'gratuite',
                'rapide',
                'simple',
                'efficace',
                'puissant',
                'prouve',
                'bienfait',
                'bienfaits',
                'sain',
                'saine',
                'ideal',
                'ideale',
                'formidable',
                'incroyable',
                'merveilleux',
                'superbe',
                'agreable',
                'utile',
                'fiable',
                'economiser',
                'ameliorer',
                'booster',
                'profiter',
                'plaisir',
                'inspirant',
                'exceptionnel',
                'delicieux',
            ],
            'negative' => [
                'pire',
                'mauvais',
                'mauvaise',
                'mauvaises',
                'terrible',
                'horrible',
                'erreur',
                'erreurs',
                'echec',
                'eviter',
                'danger',
                'dangereux',
                'dangereuse',
                'risque',
                'risques',
                'probleme',
                'problemes',
                'douleur',
                'arnaque',
                'faux',
                'fausse',
                'casse',
                'attention',
                'stop',
                'ruiner',
                'catastrophe',
                'couteux',
                'difficile',
                'peur',
                'toxique',
                'mortel',
                'nocif',
                'inutile',
                'perdre',
                'perte',
                'crise',
                'mort',
                'piege',
                'pieges',
                'cauchemar',
            ],
            'negators' => ['pas', 'jamais', 'sans', 'aucun', 'aucune'],
        ],
    ];

    public static function supports(string $language): bool
    {
        return self::lists($language) !== null;
    }

    /**
     * @return array{tone: string, positive: list<string>, negative: list<string>}
     */
    public static function analyze(string $title, string $language): array
    {
        $result = ['tone' => 'neutral', 'positive' => [], 'negative' => []];
        $lists = self::lists($language);
        if ($lists === null) {
            return $result;
        }

        $tokens = explode(' ', KeywordMatcher::normalize($title));

        foreach ($tokens as $i => $token) {
            $isPositive = in_array($token, $lists['positive'], true);
            $isNegative = in_array($token, $lists['negative'], true);
            if (!$isPositive && !$isNegative) {
                continue;
            }

            $negated =
                in_array($tokens[$i - 1] ?? '', $lists['negators'], true) ||
                in_array($tokens[$i - 2] ?? '', $lists['negators'], true);

            if ($isPositive xor $negated) {
                $result['positive'][] = $token;
            } else {
                $result['negative'][] = $token;
            }
        }

        $p = count($result['positive']);
        $n = count($result['negative']);

        if ($p > $n) {
            $result['tone'] = 'positive';
        } elseif ($n > $p) {
            $result['tone'] = 'negative';
        } elseif ($p > 0) {
            $result['tone'] = 'mixed';
        }

        return $result;
    }

    /**
     * @return array{positive: list<string>, negative: list<string>, negators: list<string>}|null
     */
    /**
     * The lists in use for a language (after the filter), or null when it is not supported. For the editor.
     *
     * @return array{positive: list<string>, negative: list<string>, negators: list<string>}|null
     */
    public static function listsFor(string $language): ?array
    {
        return self::lists($language);
    }

    private static function lists(string $language): ?array
    {
        $code = strtolower(substr($language, 0, 2));
        $lists = self::LISTS[$code] ?? null;
        if ($lists === null) {
            return null;
        }

        /**
         * Filters the sentiment word lists used by the title tone check.
         *
         * @since 1.9.5
         * @param array{positive: string[], negative: string[], negators: string[]} $lists Words without accents,
         *     lower case.
         * @param string $language Two-letter language code.
         */
        $filtered = apply_filters('seopulse_sentiment_words', $lists, $code);
        if (!is_array($filtered)) {
            return $lists;
        }

        $clean = static fn($list): array => is_array($list)
            ? array_values(
                array_filter(array_map(static fn($w): string => KeywordMatcher::normalize((string) $w), $list)),
            )
            : [];

        return [
            'positive' => $clean($filtered['positive'] ?? []),
            'negative' => $clean($filtered['negative'] ?? []),
            'negators' => $clean($filtered['negators'] ?? []),
        ];
    }
}
