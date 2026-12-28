<?php

/**
 * Readability profile of one language: formula, syllable rules, thresholds and word lists.
 *
 * A profile is plain data (see `data/*.php`), so the browser gets the same rules as PHP
 * (`export()`), and a theme or an add-on can add a language with the `seopulse_readability_profiles`
 * filter without touching the plugin.
 *
 * @package SEOPulse\Core\Text\Readability
 * @since   1.9.5
 */

declare(strict_types=1);

namespace SEOPulse\Core\Text\Readability;

if (!defined('ABSPATH')) {
    exit();
}

final class Profile
{
    /** Score limits used when a profile does not give its own: error below 30, warning below 50, target 60, optimal 70. */
    public const DEFAULT_BANDS = ['error' => 30, 'warning' => 50, 'target' => 60, 'optimal' => 70];

    /**
     * @param string                                      $code        Two-letter language code.
     * @param array<string, mixed>                        $formula     `type` 'flesch' (constant, asl, asw) or
     *     'gulpease' (base, sentences, letters), `name`.
     * @param array{error: int, warning: int, target: int, optimal: int} $bands Score limits.
     * @param list<array{0: int, 1: string}>              $levels      [minimum score, level key], highest first.
     * @param array{vowels: string, short: int, rules: list<array{0: string, 1: string}>, clitics: list<string>}
     *     $syllables
     * @param array{syllables: int, max_percent: int|float} $complex   A word is complex above this many syllables.
     * @param list<string>                                $transitions Transition words and phrases, lower case.
     * @param list<string>                                $passive     Passive voice patterns (PCRE bodies, applied
     *     with /iu).
     * @param list<string>                                $articles    Words a sentence may start with without
     *     counting as a repeat.
     */
    public function __construct(
        public readonly string $code,
        public readonly array $formula,
        public readonly array $bands,
        public readonly array $levels,
        public readonly array $syllables,
        public readonly array $complex,
        public readonly array $transitions,
        public readonly array $passive,
        public readonly array $articles,
        public readonly bool $grades,
        public readonly bool $approximate,
    ) {
    }

    /**
     * Builds a profile from its definition, or null when the definition cannot work (no formula or no vowels).
     *
     * @param array<string, mixed> $d
     */
    public static function fromArray(string $code, array $d): ?self
    {
        $code = strtolower(trim($code));
        $formula = isset($d['formula']) && is_array($d['formula']) ? $d['formula'] : [];
        $type = (string) ($formula['type'] ?? '');
        $syl = isset($d['syllables']) && is_array($d['syllables']) ? $d['syllables'] : [];

        if (
            1 !== preg_match('/^[a-z]{2,3}$/', $code) ||
            !in_array($type, ['flesch', 'gulpease'], true) ||
            '' === (string) ($syl['vowels'] ?? '')
        ) {
            return null;
        }

        $formula =
            'gulpease' === $type
                ? [
                    'type' => 'gulpease',
                    'name' => (string) ($formula['name'] ?? 'Gulpease'),
                    'base' => (float) ($formula['base'] ?? 89),
                    'sentences' => (float) ($formula['sentences'] ?? 300),
                    'letters' => (float) ($formula['letters'] ?? 10),
                ]
                : [
                    'type' => 'flesch',
                    'name' => (string) ($formula['name'] ?? 'Flesch'),
                    'constant' => (float) ($formula['constant'] ?? 206.835),
                    'asl' => (float) ($formula['asl'] ?? 1.015),
                    'asw' => (float) ($formula['asw'] ?? 84.6),
                ];

        $rules = [];
        foreach ((array) ($syl['rules'] ?? []) as $rule) {
            if (
                is_array($rule) &&
                isset($rule[0]) &&
                is_string($rule[0]) &&
                '' !== $rule[0] &&
                @preg_match(self::regex($rule[0]), '') !== false
            ) {
                $rules[] = [$rule[0], (string) ($rule[1] ?? '')];
            }
        }

        $bands = array_map(
            'intval',
            array_merge(self::DEFAULT_BANDS, array_intersect_key((array) ($d['bands'] ?? []), self::DEFAULT_BANDS)),
        );
        $levels = [];
        foreach ((array) ($d['levels'] ?? []) as $level) {
            if (is_array($level) && isset($level[0], $level[1])) {
                $levels[] = [(int) $level[0], (string) $level[1]];
            }
        }
        usort($levels, static fn(array $a, array $b): int => $b[0] <=> $a[0]);

        $passive = [];
        foreach ((array) ($d['passive'] ?? []) as $pattern) {
            if (is_string($pattern) && '' !== $pattern && @preg_match('/' . $pattern . '/iu', '') !== false) {
                $passive[] = $pattern;
            }
        }

        $complex = (array) ($d['complex'] ?? []);

        return new self(
            $code,
            $formula,
            $bands,
            $levels,
            [
                'vowels' => (string) $syl['vowels'],
                'short' => max(0, (int) ($syl['short'] ?? 0)),
                'rules' => $rules,
                'clitics' => array_values(array_map('strval', (array) ($syl['clitics'] ?? []))),
            ],
            [
                'syllables' => max(1, (int) ($complex['syllables'] ?? 3)),
                'max_percent' => (float) ($complex['max_percent'] ?? 15),
            ],
            array_values(array_unique(array_map('strval', (array) ($d['transitions'] ?? [])))),
            $passive,
            array_values(array_map('strval', (array) ($d['articles'] ?? []))),
            !empty($d['grades']),
            !empty($d['approximate']),
        );
    }

    /**
     * PCRE of a pattern body (the same bodies run in JavaScript with the `u` flag).
     */
    public static function regex(string $body): string
    {
        return '/' . str_replace('/', '\/', $body) . '/u';
    }

    /**
     * Formula name shown in the messages ("Flesch", "Gulpease"...).
     */
    public function formulaName(): string
    {
        return (string) $this->formula['name'];
    }

    /**
     * Score from which the text counts as comfortable for a general audience.
     */
    public function target(): int
    {
        return (int) $this->bands['target'];
    }

    /**
     * What the editor needs to compute the same score as PHP (formula, syllable rules, thresholds).
     *
     * @return array<string, mixed>
     */
    public function export(): array
    {
        return [
            'code' => $this->code,
            'formula' => $this->formula,
            'bands' => $this->bands,
            'syllables' => $this->syllables,
        ];
    }
}
