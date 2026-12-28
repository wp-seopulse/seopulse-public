<?php

/**
 * Readability profile: German (Flesch-Amstad, Amstad 1978).
 *
 * Approximate: German compounds make long words, and some endings (-ee, -ia, -io) are
 * pronounced in more than one way; the limits are in docs/READABILITY-LANGUAGES.md.
 *
 * @package SEOPulse\Core\Text\Readability
 * @since   1.9.5
 */

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit();
}

return [
    'formula' => ['type' => 'flesch', 'name' => 'Flesch-Amstad', 'constant' => 180.0, 'asl' => 1.0, 'asw' => 58.5],
    // Amstad scale (the same limits as Flesch's): under 30 very difficult, 30-50 difficult, 50-60 fairly difficult,
    // 60-70 standard.
    'bands' => ['error' => 30, 'warning' => 50, 'target' => 60, 'optimal' => 70],
    'levels' => [
        [90, 'very_easy'],
        [80, 'easy'],
        [70, 'fairly_easy'],
        [60, 'standard'],
        [50, 'fairly_difficult'],
        [30, 'difficult'],
        [0, 'very_difficult'],
    ],
    'grades' => false,
    'approximate' => true,
    'syllables' => [
        'vowels' => 'aeiouyäöü',
        'short' => 0,
        // Every vowel group is a syllable (the final -e is pronounced in German). Vowels pronounced apart:
        // -ia/-io/-iu (Material, Station), u before a/e/o except after q (aktuell, neue, Frauen), -ea/-eo (Ideal,
        // Video),
        // ei/ai/oi before e (Eier), the plural -een (Ideen).
        'rules' => [
            ['i(?=[aou])', 'i·'],
            ['([^q])u(?=[aeo])', '$1u·'],
            ['e(?=[ao])', 'e·'],
            ['(ei|ai|oi)(?=e)', '$1·'],
            ['e(?=en$)', 'e·'],
        ],
        'clitics' => [],
    ],
    'complex' => ['syllables' => 3, 'max_percent' => 18],
    'transitions' => [
        'jedoch',
        'dennoch',
        'trotzdem',
        'deshalb',
        'daher',
        'darum',
        'deswegen',
        'außerdem',
        'ausserdem',
        'zudem',
        'überdies',
        'ferner',
        'ebenfalls',
        'ebenso',
        'also',
        'folglich',
        'somit',
        'demnach',
        'infolgedessen',
        'allerdings',
        'hingegen',
        'dagegen',
        'andererseits',
        'einerseits',
        'zunächst',
        'anschließend',
        'schließlich',
        'abschließend',
        'zuletzt',
        'letztlich',
        'endlich',
        'nämlich',
        'beispielsweise',
        'zum beispiel',
        'das heißt',
        'insbesondere',
        'besonders',
        'vor allem',
        'tatsächlich',
        'in der tat',
        'übrigens',
        'immerhin',
        'indessen',
        'inzwischen',
        'mittlerweile',
        'gleichzeitig',
        'zusammenfassend',
        'kurz gesagt',
        'im gegensatz dazu',
        'aus diesem grund',
        'im übrigen',
        'erstens',
        'zweitens',
        'drittens',
        'danach',
        'darüber hinaus',
        'außerdem',
        'dementsprechend',
        'nichtsdestotrotz',
        'unterdessen',
    ],
    'passive' => [
        // werden + a participle within four words ("wird von den Arbeitern gebaut"), or the participle before "werden"
        // ("gebaut werden"). Participles: ge-...-t/-en (also after a prefix: angeboten) and -iert (kontrolliert).
        '\b(?:wird|werden|wurde|wurden|worden|würde|würden|wirst|werdet|werde)\b(?:\s+\p{L}+){0,4}?\s+(?:\p{L}'
            . '*ge\p{L}{2,}(?:t|en)|\p{L}{3,}iert)\b',
        '\b(?:\p{L}*ge\p{L}{2,}(?:t|en)|\p{L}{3,}iert)\s+(?:werden|worden|wurde|wurden|wird)\b',
    ],
    'articles' => ['der', 'die', 'das', 'ein', 'eine', 'einen', 'einem', 'einer', 'dem', 'den', 'des'],
];
