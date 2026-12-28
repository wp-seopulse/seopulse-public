<?php

/**
 * Readability profile: Italian (Gulpease index, Lucisano and Piemontese 1988).
 *
 * Gulpease counts letters, not syllables, and was made for Italian: it is the reference there. Syllables are
 * still counted for the "long words" test. Approximate: see docs/READABILITY-LANGUAGES.md.
 *
 * @package SEOPulse\Core\Text\Readability
 * @since   1.9.5
 */

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit();
}

return [
    'formula' => ['type' => 'gulpease', 'name' => 'Gulpease', 'base' => 89.0, 'sentences' => 300.0, 'letters' => 10.0],
    // Under 40 hard even for readers with a secondary education, 40-60 hard for lower secondary, over 80 easy for
    // primary school.
    'bands' => ['error' => 40, 'warning' => 50, 'target' => 60, 'optimal' => 70],
    'levels' => [[80, 'easy'], [60, 'standard'], [40, 'difficult'], [0, 'very_difficult']],
    'grades' => false,
    'approximate' => true,
    'syllables' => [
        'vowels' => 'aeiouàèéìíòóùú',
        'short' => 0,
        // Two strong vowels (a, e, o) are two syllables (po-e-ta), so is a strong vowel before an accented weak one
        // (co-sì).
        // Short words such as mia, tuo, zio, due are pronounced mi-a, tu-o, zi-o, du-e. Weak + strong stays one
        // syllable (ciao, gior-no).
        'rules' => [
            ['([aeoàèéòó])(?=[aeoàèéòó])', '$1·'],
            ['([aeoàèéòó])(?=[ìùíú])', '$1·'],
            ['^([mtsvzpdr][iu])(?=[aeo]$)', '$1·'],
        ],
        'clitics' => ['l', 'd', 'c', 'm', 't', 's', 'n', 'v'],
    ],
    'complex' => ['syllables' => 3, 'max_percent' => 20],
    'transitions' => [
        'tuttavia',
        'comunque',
        'ciononostante',
        'nondimeno',
        'anzi',
        'dunque',
        'quindi',
        'perciò',
        'pertanto',
        'di conseguenza',
        'per questo motivo',
        'inoltre',
        'in aggiunta',
        'altresì',
        'anche',
        'infatti',
        'in effetti',
        'cioè',
        'ovvero',
        'ossia',
        'ad esempio',
        'per esempio',
        'in primo luogo',
        'in secondo luogo',
        'innanzitutto',
        'prima di tutto',
        'infine',
        'in conclusione',
        'in sintesi',
        'in breve',
        'in definitiva',
        'nel frattempo',
        'intanto',
        'successivamente',
        'in seguito',
        "d'altra parte",
        "d'altro canto",
        'al contrario',
        'invece',
        'in particolare',
        'soprattutto',
        'naturalmente',
        'ovviamente',
        'certamente',
        'senza dubbio',
        'in realtà',
        'in ogni caso',
        'del resto',
        'per di più',
        'oltretutto',
        "tra l'altro",
        'a questo proposito',
        'in generale',
        'in altre parole',
    ],
    'passive' => [
        // essere/venire + participle ("è stato costruito", "viene usato"). "è stato" alone is not passive. With essere,
        // a perfect tense ("è arrivato") looks the same: this test is the least reliable of the language.
        '\b(?:è|sono|era|erano|fu|furono|sarà|saranno|sarebbe|sarebbero|essere|viene|vengono|veniva|venivano|venne|vennero|verrà|verranno)\s+' .
        '(?:(?:molto|già|anche|sempre|stat[oaie])\s+)?(?!stat[oaie]\b)\p{L}{2,}'
            . '(?:ato|ata|ati|ate|uto|uta|uti|ute|ito|ita|iti|ite)\b',
    ],
    'articles' => ['il', 'lo', 'la', 'i', 'gli', 'le', 'un', 'uno', 'una'],
];
