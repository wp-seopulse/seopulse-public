<?php

/**
 * Readability profile: Spanish (Flesch-Szigriszt "perspicuity" index, Szigriszt Pazos 1993; INFLESZ scale).
 *
 * Approximate: the syllable rules follow the usual vowel classes (diphthongs, hiatus) but ignore
 * stress outside accents; the limits are in docs/READABILITY-LANGUAGES.md.
 *
 * @package SEOPulse\Core\Text\Readability
 * @since   1.9.5
 */

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit();
}

return [
    'formula' => ['type' => 'flesch', 'name' => 'Szigriszt-Pazos', 'constant' => 206.835, 'asl' => 1.0, 'asw' => 62.3],
    // INFLESZ scale: under 40 very difficult, 40-55 somewhat difficult, 55-65 normal, 65-80 fairly easy, over 80 very
    // easy.
    'bands' => ['error' => 40, 'warning' => 55, 'target' => 55, 'optimal' => 65],
    'levels' => [
        [80, 'very_easy'],
        [65, 'fairly_easy'],
        [55, 'standard'],
        [40, 'fairly_difficult'],
        [0, 'very_difficult'],
    ],
    'grades' => false,
    'approximate' => true,
    'syllables' => [
        'vowels' => 'aeiouáéíóúü',
        'short' => 0,
        // y at the end of a word is a vowel (hoy, muy). Two strong vowels (a, e, o) are two syllables, and
        // so is an accented weak vowel (í, ú) next to another vowel: le-er, a-é-re-o, dí-a, con-ti-nú-a.
        // Weak + strong and weak + weak stay one syllable (diphthong): bien, cuido, ciudad.
        'rules' => [
            ['y$', 'i'],
            ['([aeoáéó])(?=[aeoáéó])', '$1·'],
            ['([íú])(?=[aeiouáéóü])', '$1·'],
            ['([aeiouáéóü])(?=[íú])', '$1·'],
        ],
        'clitics' => [],
    ],
    'complex' => ['syllables' => 3, 'max_percent' => 20],
    'transitions' => [
        'sin embargo',
        'no obstante',
        'por lo tanto',
        'por tanto',
        'por consiguiente',
        'en consecuencia',
        'así que',
        'así pues',
        'por eso',
        'por ello',
        'además',
        'asimismo',
        'también',
        'igualmente',
        'de hecho',
        'en efecto',
        'es decir',
        'o sea',
        'por ejemplo',
        'en primer lugar',
        'en segundo lugar',
        'por último',
        'finalmente',
        'en conclusión',
        'en resumen',
        'en definitiva',
        'en cambio',
        'por el contrario',
        'mientras tanto',
        'entonces',
        'por otra parte',
        'por otro lado',
        'sin duda',
        'evidentemente',
        'en realidad',
        'ahora bien',
        'por cierto',
        'primero',
        'segundo',
        'tercero',
        'en particular',
        'sobre todo',
        'en general',
        'de este modo',
        'de esta manera',
        'por lo general',
        'en otras palabras',
        'a continuación',
        'por supuesto',
        'concretamente',
        'específicamente',
    ],
    'passive' => [
        // ser + participle: "fue escrito", "es considerada", "puede ser utilizado". Irregular participles are listed
        // (a word like "cierto" or "justo" would give false positives). The reflexive passive ("se vende") is not
        // detected.
        '\b(?:es|son|era|eran|fue|fueron|será|serán|sería|serían|sido|siendo|ser)\s+(?:(?:muy|bien|ya|también|siempre|aún|todavía)\s+)?' .
        '(?:\p{L}{2,}'
            . '(?:ado|ada|ados|adas|ido|ida|idos|idas)|escrit[oa]s?|hech[oa]s?|dich[oa]s?|vist[oa]s?|puest[oa]s?|abiert[oa]s?|cubiert[oa]s?|rot[oa]s?|resuelt[oa]s?|vuelt[oa]s?|impres[oa]s?|propuest[oa]s?|descubiert[oa]s?|devuelt[oa]s?)\b',
    ],
    'articles' => ['el', 'la', 'los', 'las', 'un', 'una', 'unos', 'unas'],
];
