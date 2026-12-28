<?php

/**
 * Readability profile: English (Flesch Reading Ease, Flesch 1948).
 *
 * @package SEOPulse\Core\Text\Readability
 * @since   1.9.5
 */

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit();
}

return [
    'formula' => ['type' => 'flesch', 'name' => 'Flesch', 'constant' => 206.835, 'asl' => 1.015, 'asw' => 84.6],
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
        'vowels' => 'aeiouy',
        'short' => 3,
        // Silent endings: -es after a consonant that does not need it (makes, bikes; not "boxes", "houses"),
        // -ed after a consonant other than t/d ("walked"; not "wanted"), a final -e ("make"; not "table").
        // Then a leading y is a consonant ("yes").
        'rules' => [['(?:[^aeiouylsxzcgh]es|[^aeiouytd]ed|[^laeiouy]e)$', ''], ['^y', '']],
        'clitics' => ['t', 's', 'd', 'm', 'll', 're', 've'],
    ],
    'complex' => ['syllables' => 3, 'max_percent' => 15],
    'transitions' => [
        'however',
        'therefore',
        'thus',
        'hence',
        'consequently',
        'nevertheless',
        'moreover',
        'furthermore',
        'additionally',
        'besides',
        'meanwhile',
        'first',
        'second',
        'third',
        'finally',
        'lastly',
        'in conclusion',
        'in summary',
        'for example',
        'for instance',
        'namely',
        'specifically',
        'indeed',
        'in fact',
        'actually',
        'certainly',
        'obviously',
    ],
    'passive' => [
        // is/are/was/were/be/being/been + a word ending like a past participle.
        '\b(is|are|was|were|be|being|been)\s+\w+(ed|en)\b',
    ],
    'articles' => ['the', 'a', 'an'],
];
