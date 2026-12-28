<?php

/**
 * Readability profile: French (Flesch adapted by Kandel and Moles, 1958).
 *
 * @package SEOPulse\Core\Text\Readability
 * @since   1.9.5
 */

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit();
}

return [
    'formula' => [
        'type' => 'flesch',
        'name' => 'Flesch (Kandel-Moles)',
        'constant' => 207.0,
        'asl' => 1.015,
        'asw' => 73.6,
    ],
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
    'grades' => true,
    'approximate' => false,
    'syllables' => [
        'vowels' => 'aeiouyàâäéèêëîïôöùûüÿœæ',
        'short' => 3,
        // Silent endings: -que(s) ("chaque", "pratique": the u is not a syllable), -e, -es and the verb ending -ent
        // ("mangent"). -ment stays: "gouvernement", "moment".
        'rules' => [['ques?$', 'k'], ['(?:es|e|[^m]ent)$', '']],
        // l', d', j', n', s', c', m', t', qu': elided words that add no syllable ("l'homme" has one).
        'clitics' => ['l', 'd', 'j', 'n', 's', 'c', 'm', 't', 'qu'],
    ],
    'complex' => ['syllables' => 3, 'max_percent' => 15],
    'transitions' => [
        'donc',
        'ainsi',
        'alors',
        'ensuite',
        'enfin',
        'cependant',
        'néanmoins',
        'toutefois',
        'pourtant',
        'en effet',
        'par conséquent',
        'autrement dit',
        'en outre',
        'de plus',
        'également',
        'aussi',
        "d'ailleurs",
        'par ailleurs',
        'premièrement',
        'deuxièmement',
        'finalement',
        'en conclusion',
        'bref',
        'en somme',
        'en résumé',
        'notamment',
        'par exemple',
        "c'est-à-dire",
    ],
    'passive' => [
        // être (present, imperfect, future, "a été") + past participle (-é, -i, -u, -it, -is, -ert...).
        // Words that end like a participle but are not ("aussi", "plus", "ainsi"...) are excluded.
        '\b(?:est|sont|était|étaient|sera|seront|serait|été|être|étant)\s+(?:(?:très|bien|déjà|souvent|toujours|également|ensuite)\s+)?' .
        '(?!(?:aussi|ainsi|parmi|celui|plus|puis|jamais|surtout|depuis|ensuite|ici)\b)' .
        '\p{L}{2,}(?:é|ée|és|ées|ie|ies|ues?|us|ite|its|ites|ertes?|erts?|is|it|i|u)\b',
    ],
    'articles' => ['le', 'la', 'les', 'un', 'une', 'des'],
];
