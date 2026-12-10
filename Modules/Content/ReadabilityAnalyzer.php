<?php

/**
 * Readability analysis module
 *
 * Analyzes the reading-ease score, sentence length, word complexity, paragraphs, transitions,
 * passive voice. The formula, the syllable rules, the word lists and the thresholds belong to the
 * language of the content (French, English, Spanish, German, Italian: see Core/Text/Readability).
 * A language without a profile has no readability test: the module says so and is left out of the
 * score, instead of applying the rules of another language.
 *
 * Inspired by Yoast SEO, Rank Math and SEOPress
 *
 * @package SEOPulse\Modules\Content
 * @since 1.0.0
 * @version 1.2.0
 */

declare(strict_types=1);

namespace SEOPulse\Modules\Content;

use SEOPulse\Core\Abstracts\Module;
use SEOPulse\Core\Text\Readability\Metrics;
use SEOPulse\Core\Text\Readability\Profile;
use SEOPulse\Core\Text\Readability\Profiles;
use SEOPulse\Core\Text\Readability\Syllables;
use SEOPulse\Core\Text\Words;
use SEOPulse\Modules\Content\Checks\AnalysisContext;

/**
 * ReadabilityAnalyzer class
 */
class ReadabilityAnalyzer extends Module
{
    /**
     * Check visibility tiers for Phase 1 surface
     *
     * core      — always visible in the metabox
     * secondary — visible in expanded "Detailed Checks" view
     */
    public const CHECK_TIERS = [
        'flesch_score'          => 'core',
        'sentence_length'       => 'core',
        'paragraph_length'      => 'core',

        'word_complexity'       => 'secondary',
        'transition_words'      => 'secondary',

        'passive_voice'         => 'secondary',
        'consecutive_sentences' => 'secondary',

        // Shown when the language has no readability profile.
        'readability_unavailable' => 'core',
    ];

    /**
     * Recommended configuration (the thresholds of the score are those of the language profile; a value changed
     * through the `seopulse_readability_analyzer_config` filter wins over the profile for every language).
     */
    private const DEFAULTS = [
        // Flesch Reading Ease
        'flesch_target_min'         => 60,     // Minimum recommended score
        'flesch_optimal_min'        => 70,    // Minimum optimal score

        // Sentences
        'max_sentence_length'       => 25,    // Max words per sentence
        'optimal_sentence_length'   => 20, // Optimal words per sentence
        'long_sentence_threshold'   => 25, // Long sentence threshold
        'long_sentence_max_percent' => 25, // Max % of long sentences

        // Complex words
        'complex_word_syllables'    => 3,  // 3+ syllables = complex
        'max_complex_percentage'    => 15, // Max % of complex words

        // Paragraphs
        'max_paragraph_length'      => 150,  // Max words per paragraph
        'optimal_paragraph_length'  => 100, // Optimal

        // Transitions
        'min_transition_percentage' => 20, // Min % of sentences with transitions
    ];

    /**
     * Configuration in use
     *
     * @var array
     */
    private array $config = self::DEFAULTS;

    /**
     * Transition words of the language being analysed (the profile's list after the `seopulse_transition_words`
     * filter), set by analyze().
     *
     * @var array
     */
    private array $transition_words = [];

    /**
     * Language of the text being analysed ("fr", "en"...), set by analyze().
     */
    private string $language = 'en';

    /**
     * Constructor
     */
    public function __construct()
    {
        $this->name   = 'readability';
        $this->weight = 0.20; // 20% of total score

        /**
         * Filters the ReadabilityAnalyzer configuration
         *
         * @since 1.0.0
         * @param array $config Configuration
         */
        $this->config = apply_filters('seopulse_readability_analyzer_config', $this->config);
    }

    /**
     * Analyzes a post's readability
     *
     * @param \WP_Post $post WordPress post
     * @return array{score: int, issues: array, recommendations: array, data: array, checks: array}
     */
    public function analyze(\WP_Post $post): array
    {
        // Polylang / WPML, else the language chosen in Tools > Preferences, else the site locale; then the filter.
        $this->language = ReadabilityLanguage::forPost($post);
        $profile        = $this->profile();

        if (null === $profile) {
            return $this->unavailable();
        }

        /**
         * Filters the transition words of the language being analysed.
         *
         * @since 1.0.0
         * @since 1.9.5 The list is the one of the language (it was one list for French and English); the second argument is the language.
         * @param array  $words    Transition words
         * @param string $language Two-letter language code
         */
        $this->transition_words = (array) apply_filters('seopulse_transition_words', $profile->transitions, $this->language);

        $score           = 100;
        $issues          = [];
        $recommendations = [];
        $data            = [];
        $checks          = [];

        $html_content = AnalysisContext::resolveContent($post);
        $content      = wp_strip_all_tags($html_content);

        // Check if the content is sufficient for analysis
        if (Words::count($content) < 100) {
            return [
                'score'           => 100, // No penalty for short content
                'issues'          => [],
                'recommendations' => [],
                'data'            => ['insufficient_content' => true],
                'checks'          => [
                    [
                        'name'    => 'content_length',
                        'status'  => 'info',
                        'message' => __('Content too short for readability analysis', 'seopulse'),
                    ],
                ],
            ];
        }

        // 1. Flesch Reading Ease calculation
        $flesch_score    = $this->calculate_flesch_reading_ease($content);
        $flesch_analysis = $this->analyze_flesch_score($flesch_score);

        $score          -= $flesch_analysis['penalty'];
        $issues          = array_merge($issues, $flesch_analysis['issues']);
        $recommendations = array_merge($recommendations, $flesch_analysis['recommendations']);
        $data['flesch']  = $flesch_analysis['data'];
        $checks          = array_merge($checks, $flesch_analysis['checks']);

        // 2. Sentence length analysis
        $sentence_analysis = $this->analyze_sentence_length($content);
        $score            -= $sentence_analysis['penalty'];
        $issues            = array_merge($issues, $sentence_analysis['issues']);
        $recommendations   = array_merge($recommendations, $sentence_analysis['recommendations']);
        $data['sentences'] = $sentence_analysis['data'];
        $checks            = array_merge($checks, $sentence_analysis['checks']);

        // 3. Word complexity analysis
        $word_analysis   = $this->analyze_word_complexity($content);
        $score          -= $word_analysis['penalty'];
        $recommendations = array_merge($recommendations, $word_analysis['recommendations']);
        $data['words']   = $word_analysis['data'];
        $checks          = array_merge($checks, $word_analysis['checks']);

        // 4. Paragraph analysis
        $paragraph_analysis = $this->analyze_paragraphs($html_content);
        $score             -= $paragraph_analysis['penalty'];
        $recommendations    = array_merge($recommendations, $paragraph_analysis['recommendations']);
        $data['paragraphs'] = $paragraph_analysis['data'];
        $checks             = array_merge($checks, $paragraph_analysis['checks']);

        // 5. **Transition words analysis (NEW)**
        $transition_analysis = $this->analyze_transition_words($content);
        $score              -= $transition_analysis['penalty'];
        $recommendations     = array_merge($recommendations, $transition_analysis['recommendations']);
        $data['transitions'] = $transition_analysis['data'];
        $checks              = array_merge($checks, $transition_analysis['checks']);

        // 6. **Passive voice analysis (NEW)**
        $passive_analysis      = $this->analyze_passive_voice($content);
        $score                -= $passive_analysis['penalty'];
        $recommendations       = array_merge($recommendations, $passive_analysis['recommendations']);
        $data['passive_voice'] = $passive_analysis['data'];
        $checks                = array_merge($checks, $passive_analysis['checks']);

        // 7. **Consecutive sentences analysis (NEW)**
        $consecutive_analysis          = $this->analyze_consecutive_sentences($content);
        $score                        -= $consecutive_analysis['penalty'];
        $recommendations               = array_merge($recommendations, $consecutive_analysis['recommendations']);
        $data['consecutive_sentences'] = $consecutive_analysis['data'];
        $checks                        = array_merge($checks, $consecutive_analysis['checks']);

        $data['language'] = $this->language;

        return [
            'score'           => max(0, min(100, $score)),
            'issues'          => $issues,
            'recommendations' => $recommendations,
            'data'            => $data,
            'checks'          => self::tag_checks($checks),
        ];
    }

    /**
     * Result for a language that has no readability profile: no score, a single note, and `applicable` false so
     * ScoreCalculator leaves the module out of the weighted average (a test that cannot be run is not a passed test).
     *
     * @return array{score: int, applicable: bool, issues: array, recommendations: array, data: array, checks: array}
     */
    private function unavailable(): array
    {
        return [
            'score'           => 0,
            'applicable'      => false,
            'issues'          => [],
            'recommendations' => [],
            'data'            => ['unavailable' => true, 'language' => $this->language],
            'checks'          => self::tag_checks([
                [
                    'name'    => 'readability_unavailable',
                    'status'  => 'info',
                    'message' => sprintf(
                        /* translators: %s: language code, for example PT */
                        __('Readability is not available for this language (%s). It is left out of the score.', 'seopulse'),
                        '' !== $this->language ? strtoupper($this->language) : '?',
                    ),
                ],
            ]),
        ];
    }

    /**
     * Profile of the language being analysed, or null when there is none.
     */
    private function profile(): ?Profile
    {
        return Profiles::get($this->language);
    }

    /**
     * A threshold: the value of the configuration when a site changed it, else the one of the language profile.
     *
     * @param string $key     Configuration key.
     * @param mixed  $profile Value given by the profile of the language.
     * @return mixed
     */
    private function threshold(string $key, mixed $profile): mixed
    {
        return ($this->config[ $key ] ?? null) !== (self::DEFAULTS[ $key ] ?? null) ? $this->config[ $key ] : $profile;
    }

    /**
     * Enriches each check with its visibility tier.
     *
     * @param array $checks Raw checks array
     * @return array Checks with 'tier' key added
     */
    private static function tag_checks(array $checks): array
    {
        foreach ($checks as &$check) {
            $check['tier'] = self::CHECK_TIERS[ $check['name'] ?? '' ] ?? 'secondary';
        }
        unset($check);

        return $checks;
    }

    /**
     * Calculates the reading-ease score of the language (Flesch for English; the adaptation of the language
     * for the others: see the profiles)
     *
     * @param string $text Text to analyze
     * @return float Score (0-100, higher = easier to read)
     */
    private function calculate_flesch_reading_ease(string $text): float
    {
        $profile = $this->profile();

        if (null === $profile || '' === trim($text)) {
            return 0.0;
        }

        return Metrics::score(Metrics::stats($text, $profile), $profile) ?? 0.0;
    }

    /**
     * Counts the number of sentences
     *
     * @param string $text Text
     * @return int Number of sentences
     */
    private function count_sentences(string $text): int
    {
        return count(Metrics::sentences($text));
    }

    /**
     * Counts the syllables of a word, with the rules of the language
     *
     * @param string $word Word
     * @return int Number of syllables
     */
    private function count_word_syllables(string $word): int
    {
        $profile = $this->profile();

        return null === $profile ? 1 : Syllables::count($word, $profile);
    }

    /**
     * Analyzes the reading-ease score of the language
     *
     * @param float $score Score of the formula of the language (0-100)
     * @return array{penalty: int, issues: array, recommendations: array, data: array, checks: array}
     */
    private function analyze_flesch_score(float $score): array
    {
        $profile = $this->profile();

        if (null === $profile) {
            return ['penalty' => 0, 'issues' => [], 'recommendations' => [], 'data' => [], 'checks' => []];
        }

        $penalty         = 0;
        $issues          = [];
        $recommendations = [];
        $checks          = [];
        $name            = $profile->formulaName();
        $level           = Metrics::level($score, $profile);
        $band            = Metrics::band(
            $score,
            $profile,
            (int) $this->threshold('flesch_target_min', $profile->bands['target']),
            (int) $this->threshold('flesch_optimal_min', $profile->bands['optimal']),
        );

        $data = [
            'score'         => round($score, 1),
            'level'         => $level,
            // School grades are the American reading of the English scale: the other languages have none.
            'reading_grade' => $profile->grades ? $this->get_reading_grade($score) : null,
            'formula'       => $name,
            'language'      => $profile->code,
        ];

        // Check: reading-ease score
        if ('very_difficult' === $band) {
            $penalty          += 20;
            $issues[]          = [
                'type'     => 'readability_very_difficult',
                'severity' => 'high',
                'message'  => __('Content is very difficult to read', 'seopulse'),
            ];
            $recommendations[] = [
                'type'             => 'readability',
                'priority'         => 'high',
                'message'          => sprintf(
                    /* translators: 1: name of the readability formula (Flesch, Gulpease...), 2: score, 3: reading level */
                    __('Your content has a %1$s readability score of %2$.1f (%3$s). This is very difficult for most readers.', 'seopulse'),
                    $name,
                    $score,
                    $level,
                ),
                'action'           => __('Simplify your sentences, use shorter words, and break down complex ideas', 'seopulse'),
                'estimated_impact' => 20,
            ];
            $checks[]          = [
                'name'    => 'flesch_score',
                'status'  => 'error',
                'message' => sprintf(
                    /* translators: 1: name of the readability formula (Flesch, Gulpease...), 2: score */
                    __('%1$s score: %2$.1f (very difficult)', 'seopulse'),
                    $name,
                    $score,
                ),
            ];
        } elseif ('difficult' === $band) {
            $penalty          += 10;
            $recommendations[] = [
                'type'             => 'readability',
                'priority'         => 'medium',
                'message'          => sprintf(
                    /* translators: 1: name of the readability formula (Flesch, Gulpease...), 2: score, 3: reading level */
                    __('Your content has a %1$s readability score of %2$.1f (%3$s). Consider simplifying for better engagement.', 'seopulse'),
                    $name,
                    $score,
                    $level,
                ),
                'action'           => __('Use shorter sentences and simpler vocabulary where possible', 'seopulse'),
                'estimated_impact' => 10,
            ];
            $checks[]          = [
                'name'    => 'flesch_score',
                'status'  => 'warning',
                'message' => sprintf(
                    /* translators: 1: name of the readability formula (Flesch, Gulpease...), 2: score */
                    __('%1$s score: %2$.1f (difficult)', 'seopulse'),
                    $name,
                    $score,
                ),
            ];
        } elseif ('acceptable' === $band) {
            $penalty          += 5;
            $recommendations[] = [
                'type'             => 'readability',
                'priority'         => 'low',
                'message'          => sprintf(
                    /* translators: 1: name of the readability formula (Flesch, Gulpease...), 2: score */
                    __('Your content has a %1$s readability score of %2$.1f. Try to make it slightly easier to read.', 'seopulse'),
                    $name,
                    $score,
                ),
                'action'           => __('Shorten some sentences and use simpler words where appropriate', 'seopulse'),
                'estimated_impact' => 5,
            ];
            $checks[]          = [
                'name'    => 'flesch_score',
                'status'  => 'warning',
                /* translators: 1: name of the readability formula (Flesch, Gulpease...), 2: score */
                'message' => sprintf(__('%1$s score: %2$.1f (acceptable)', 'seopulse'), $name, $score),
            ];
        } elseif ('optimal' === $band) {
            $checks[] = [
                'name'    => 'flesch_score',
                'status'  => 'success',
                /* translators: 1: name of the readability formula (Flesch, Gulpease...), 2: score */
                'message' => sprintf(__('%1$s score: %2$.1f (optimal)', 'seopulse'), $name, $score),
            ];
        } else {
            $checks[] = [
                'name'    => 'flesch_score',
                'status'  => 'success',
                /* translators: 1: name of the readability formula (Flesch, Gulpease...), 2: score */
                'message' => sprintf(__('%1$s score: %2$.1f (good)', 'seopulse'), $name, $score),
            ];
        }

        return [
            'penalty'         => $penalty,
            'issues'          => $issues,
            'recommendations' => $recommendations,
            'data'            => $data,
            'checks'          => $checks,
        ];
    }

    /**
     * Returns the reading level based on the Flesch score
     *
     * @param float $score Flesch score
     * @return string Reading level
     */
    private function get_flesch_level(float $score): string
    {
        $profile = $this->profile();

        return null === $profile ? Metrics::levelLabel('very_difficult') : Metrics::level($score, $profile);
    }

    /**
     * Returns the corresponding school grade level
     *
     * @param float $score Flesch score
     * @return string School grade level
     */
    private function get_reading_grade(float $score): string
    {
        if ($score >= 90) {
            return __('5th grade', 'seopulse');
        } elseif ($score >= 80) {
            return __('6th grade', 'seopulse');
        } elseif ($score >= 70) {
            return __('7th grade', 'seopulse');
        } elseif ($score >= 60) {
            return __('8th-9th grade', 'seopulse');
        } elseif ($score >= 50) {
            return __('10th-12th grade', 'seopulse');
        } elseif ($score >= 30) {
            return __('College', 'seopulse');
        } else {
            return __('College graduate', 'seopulse');
        }
    }

    /**
     * Analyzes sentence length - Improved version
     *
     * @param string $text Text
     * @return array{penalty: int, issues: array, recommendations: array, data: array, checks: array}
     */
    private function analyze_sentence_length(string $text): array
    {
        $penalty         = 0;
        $issues          = [];
        $recommendations = [];
        $checks          = [];

        $sentences           = preg_split('/[.!?]+/', $text, -1, PREG_SPLIT_NO_EMPTY);
        $sentence_lengths    = [];
        $long_sentences      = 0;
        $very_long_sentences = 0;
        $short_sentences     = 0;

        foreach ($sentences as $sentence) {
            $word_count         = Words::count(trim($sentence));
            $sentence_lengths[] = $word_count;

            if ($word_count > $this->config['long_sentence_threshold']) {
                ++$long_sentences;

                if ($word_count > 35) {
                    ++$very_long_sentences;
                }
            }

            if ($word_count < 5) {
                ++$short_sentences;
            }
        }

        $total_sentences = count($sentence_lengths);
        $avg_length      = $total_sentences > 0
            ? array_sum($sentence_lengths) / $total_sentences
            : 0;

        $long_sentence_percentage = $total_sentences > 0
            ? ($long_sentences / $total_sentences) * 100
            : 0;

        $data = [
            'average_length'            => round($avg_length, 1),
            'long_sentences_count'      => $long_sentences,
            'very_long_sentences_count' => $very_long_sentences,
            'short_sentences_count'     => $short_sentences,
            'total_sentences'           => $total_sentences,
            'long_sentence_percentage'  => round($long_sentence_percentage, 1),
        ];

        // Check: Sentences too long
        if ($very_long_sentences > 0) {
            $penalty          += 8;
            $issues[]          = [
                'type'     => 'very_long_sentences',
                'severity' => 'medium',
                'message'  => __('Some sentences are very long', 'seopulse'),
            ];
            $recommendations[] = [
                'type'             => 'sentence_length',
                'priority'         => 'medium',
                'message'          => sprintf(
                    /* translators: %d: number of very long sentences */
                    _n(
                        '%d sentence is longer than 35 words. This can be very hard to read.',
                        '%d sentences are longer than 35 words. These can be very hard to read.',
                        $very_long_sentences,
                        'seopulse',
                    ),
                    $very_long_sentences,
                ),
                'action'           => __('Split very long sentences into multiple shorter ones', 'seopulse'),
                'estimated_impact' => 8,
            ];
            $checks[]          = [
                'name'    => 'sentence_length',
                'status'  => 'warning',
                'message' => sprintf(
                    /* translators: %d: number of very long sentences */
                    __('%d very long sentence(s) (>35 words)', 'seopulse'),
                    $very_long_sentences,
                ),
            ];
        } elseif ($long_sentence_percentage > $this->config['long_sentence_max_percent']) {
            $penalty          += 10;
            $recommendations[] = [
                'type'             => 'sentence_length',
                'priority'         => 'medium',
                'message'          => sprintf(
                    /* translators: 1: percentage of long sentences, 2: word threshold */
                    __('%1$d%% of your sentences are longer than %2$d words. Long sentences are harder to read.', 'seopulse'),
                    round($long_sentence_percentage),
                    $this->config['long_sentence_threshold'],
                ),
                'action'           => __('Break long sentences into shorter ones for better readability', 'seopulse'),
                'estimated_impact' => 10,
            ];
            $checks[]          = [
                'name'    => 'sentence_length',
                'status'  => 'warning',
                'message' => sprintf(
                    /* translators: %f: percentage of long sentences */
                    __('%.1f%% long sentences', 'seopulse'),
                    $long_sentence_percentage,
                ),
            ];
        } elseif ($avg_length <= $this->config['optimal_sentence_length']) {
            $checks[] = [
                'name'    => 'sentence_length',
                'status'  => 'success',
                /* translators: %.1f: average number of words per sentence */
                'message' => sprintf(__('Avg sentence length: %.1f words (optimal)', 'seopulse'), $avg_length),
            ];
        } else {
            $checks[] = [
                'name'    => 'sentence_length',
                'status'  => 'success',
                /* translators: %.1f: average number of words per sentence */
                'message' => sprintf(__('Avg sentence length: %.1f words (good)', 'seopulse'), $avg_length),
            ];
        }

        return [
            'penalty'         => $penalty,
            'issues'          => $issues,
            'recommendations' => $recommendations,
            'data'            => $data,
            'checks'          => $checks,
        ];
    }

    /**
     * Analyzes word complexity - Improved version
     *
     * @param string $text Text
     * @return array{penalty: int, recommendations: array, data: array, checks: array}
     */
    private function analyze_word_complexity(string $text): array
    {
        $penalty         = 0;
        $recommendations = [];
        $checks          = [];

        $profile       = $this->profile();
        $min_syllables = (int) $this->threshold('complex_word_syllables', $profile->complex['syllables'] ?? 3);
        $max_percent   = (float) $this->threshold('max_complex_percentage', $profile->complex['max_percent'] ?? 15);
        $words         = Words::list(mb_strtolower($text));
        $complex_words = 0;

        foreach ($words as $word) {
            if ($this->count_word_syllables($word) > $min_syllables) {
                ++$complex_words;
            }
        }

        $total_words           = count($words);
        $complexity_percentage = $total_words > 0
            ? ($complex_words / $total_words) * 100
            : 0;

        $data = [
            'complex_words_count'   => $complex_words,
            'total_words'           => $total_words,
            'complexity_percentage' => round($complexity_percentage, 1),
        ];

        // Check: Complex words
        if ($complexity_percentage > $max_percent) {
            $penalty          += 5;
            $recommendations[] = [
                'type'             => 'word_complexity',
                'priority'         => 'low',
                'message'          => sprintf(
                    /* translators: %d: percentage of complex words */
                    __('%.1f%% of your words have 4+ syllables. Consider using simpler alternatives where appropriate.', 'seopulse'),
                    $complexity_percentage,
                ),
                'action'           => __('Replace complex words with simpler synonyms when possible', 'seopulse'),
                'estimated_impact' => 5,
            ];
            $checks[]          = [
                'name'    => 'word_complexity',
                'status'  => 'warning',
                /* translators: %.1f: percentage of complex words */
                'message' => sprintf(__('%.1f%% complex words', 'seopulse'), $complexity_percentage),
            ];
        } else {
            $checks[] = [
                'name'    => 'word_complexity',
                'status'  => 'success',
                /* translators: %.1f: percentage of complex words */
                'message' => sprintf(__('Word complexity: %.1f%% (good)', 'seopulse'), $complexity_percentage),
            ];
        }

        return [
            'penalty'         => $penalty,
            'recommendations' => $recommendations,
            'data'            => $data,
            'checks'          => $checks,
        ];
    }

    /**
     * Analyzes paragraphs - Improved version
     *
     * @param string $html_content HTML content
     * @return array{penalty: int, recommendations: array, data: array, checks: array}
     */
    private function analyze_paragraphs(string $html_content): array
    {
        $penalty         = 0;
        $recommendations = [];
        $checks          = [];

        // Extract paragraphs
        preg_match_all('/<p[^>]*>(.*?)<\/p>/is', $html_content, $matches);
        $paragraphs = $matches[1];

        $long_paragraphs      = 0;
        $very_long_paragraphs = 0;
        $paragraph_lengths    = [];

        foreach ($paragraphs as $paragraph) {
            $text       = wp_strip_all_tags($paragraph);
            $word_count = Words::count($text);

            // Ignore empty or very short paragraphs
            if ($word_count < 5) {
                continue;
            }

            $paragraph_lengths[] = $word_count;

            if ($word_count > $this->config['max_paragraph_length']) {
                ++$long_paragraphs;

                if ($word_count > 200) {
                    ++$very_long_paragraphs;
                }
            }
        }

        $total_paragraphs = count($paragraph_lengths);
        $avg_length       = $total_paragraphs > 0
            ? array_sum($paragraph_lengths) / $total_paragraphs
            : 0;

        $data = [
            'total_paragraphs'           => $total_paragraphs,
            'average_length'             => round($avg_length, 1),
            'long_paragraphs_count'      => $long_paragraphs,
            'very_long_paragraphs_count' => $very_long_paragraphs,
        ];

        // Check: Paragraphs too long
        if ($very_long_paragraphs > 0) {
            $penalty          += 8;
            $recommendations[] = [
                'type'             => 'paragraph_length',
                'priority'         => 'medium',
                'message'          => sprintf(
                    /* translators: %d: number of very long paragraphs */
                    _n(
                        'You have %d paragraph with more than 200 words. This can be overwhelming for readers.',
                        'You have %d paragraphs with more than 200 words. These can be overwhelming for readers.',
                        $very_long_paragraphs,
                        'seopulse',
                    ),
                    $very_long_paragraphs,
                ),
                'action'           => __('Break very long paragraphs into smaller, more manageable chunks', 'seopulse'),
                'estimated_impact' => 8,
            ];
            $checks[]          = [
                'name'    => 'paragraph_length',
                'status'  => 'warning',
                'message' => sprintf(
                    /* translators: %d: number of very long paragraphs */
                    __('%d very long paragraph(s)', 'seopulse'),
                    $very_long_paragraphs,
                ),
            ];
        } elseif ($long_paragraphs > 0) {
            $penalty          += 5;
            $recommendations[] = [
                'type'             => 'paragraph_length',
                'priority'         => 'low',
                'message'          => sprintf(
                    /* translators: %d: number of long paragraphs */
                    _n(
                        'You have %d paragraph with more than 150 words.',
                        'You have %d paragraphs with more than 150 words.',
                        $long_paragraphs,
                        'seopulse',
                    ),
                    $long_paragraphs,
                ),
                'action'           => __('Break long paragraphs into smaller chunks for better scannability', 'seopulse'),
                'estimated_impact' => 5,
            ];
            $checks[]          = [
                'name'    => 'paragraph_length',
                'status'  => 'warning',
                'message' => sprintf(
                    /* translators: %d: number of long paragraphs */
                    __('%d long paragraph(s) (>150 words)', 'seopulse'),
                    $long_paragraphs,
                ),
            ];
        } elseif ($avg_length <= $this->config['optimal_paragraph_length']) {
            $checks[] = [
                'name'    => 'paragraph_length',
                'status'  => 'success',
                /* translators: %.1f: average number of words per paragraph */
                'message' => sprintf(__('Avg paragraph length: %.1f words (optimal)', 'seopulse'), $avg_length),
            ];
        } else {
            $checks[] = [
                'name'    => 'paragraph_length',
                'status'  => 'success',
                /* translators: %.1f: average number of words per paragraph */
                'message' => sprintf(__('Avg paragraph length: %.1f words (good)', 'seopulse'), $avg_length),
            ];
        }

        return [
            'penalty'         => $penalty,
            'recommendations' => $recommendations,
            'data'            => $data,
            'checks'          => $checks,
        ];
    }

    /**
     * Transition words analysis - NEW FEATURE
     *
     * @param string $text Text
     * @return array{penalty: int, recommendations: array, data: array, checks: array}
     */
    private function analyze_transition_words(string $text): array
    {
        $penalty         = 0;
        $recommendations = [];
        $checks          = [];

        $profile                    = $this->profile();
        $sentences                  = Metrics::sentences($text);
        $total_sentences            = count($sentences);
        $sentences_with_transitions = 0;

        foreach ($sentences as $sentence) {
            if (null !== $profile && Metrics::hasTransition($sentence, $profile, [] !== $this->transition_words ? $this->transition_words : null)) {
                ++$sentences_with_transitions;
            }
        }

        $transition_percentage = $total_sentences > 0
            ? ($sentences_with_transitions / $total_sentences) * 100
            : 0;

        $data = [
            'sentences_with_transitions' => $sentences_with_transitions,
            'total_sentences'            => $total_sentences,
            'transition_percentage'      => round($transition_percentage, 1),
        ];

        // Check: Transition words
        if ($transition_percentage < $this->config['min_transition_percentage']) {
            $penalty          += 5;
            $recommendations[] = [
                'type'             => 'transition_words',
                'priority'         => 'low',
                'message'          => sprintf(
                    /* translators: %d: percentage */
                    __('Only %.1f%% of your sentences contain transition words. Aim for at least 20%%.', 'seopulse'),
                    $transition_percentage,
                ),
                'action'           => __('Use transition words (however, therefore, furthermore, etc.) to improve text flow', 'seopulse'),
                'estimated_impact' => 5,
            ];
            $checks[]          = [
                'name'    => 'transition_words',
                'status'  => 'warning',
                /* translators: %.1f: percentage of sentences with transition words */
                'message' => sprintf(__('%.1f%% sentences with transitions (low)', 'seopulse'), $transition_percentage),
            ];
        } else {
            $checks[] = [
                'name'    => 'transition_words',
                'status'  => 'success',
                /* translators: %.1f: percentage of sentences with transition words */
                'message' => sprintf(__('%.1f%% sentences with transitions (good)', 'seopulse'), $transition_percentage),
            ];
        }

        return [
            'penalty'         => $penalty,
            'recommendations' => $recommendations,
            'data'            => $data,
            'checks'          => $checks,
        ];
    }

    /**
     * Passive voice analysis - NEW FEATURE
     *
     * Basic detection (approximation)
     *
     * @param string $text Text
     * @return array{penalty: int, recommendations: array, data: array, checks: array}
     */
    private function analyze_passive_voice(string $text): array
    {
        $penalty         = 0;
        $recommendations = [];
        $checks          = [];

        // Patterns of the language profile (approximation: an auxiliary followed by a participle-like word).
        $profile           = $this->profile();
        $sentences         = Metrics::sentences($text);
        $total_sentences   = count($sentences);
        $passive_sentences = 0;

        foreach ($sentences as $sentence) {
            if (null !== $profile && Metrics::isPassive($sentence, $profile)) {
                ++$passive_sentences;
            }
        }

        $passive_percentage = $total_sentences > 0
            ? ($passive_sentences / $total_sentences) * 100
            : 0;

        $data = [
            'passive_sentences'  => $passive_sentences,
            'total_sentences'    => $total_sentences,
            'passive_percentage' => round($passive_percentage, 1),
        ];

        // Check: Passive voice (recommendation if > 10%)
        if ($passive_percentage > 10) {
            $penalty          += 3;
            $recommendations[] = [
                'type'             => 'passive_voice',
                'priority'         => 'low',
                'message'          => sprintf(
                    /* translators: %d: percentage */
                    __('%.1f%% of your sentences appear to use passive voice. Active voice is generally more engaging.', 'seopulse'),
                    $passive_percentage,
                ),
                'action'           => __('Convert some passive sentences to active voice for more direct communication', 'seopulse'),
                'estimated_impact' => 3,
            ];
            $checks[]          = [
                'name'    => 'passive_voice',
                'status'  => 'warning',
                /* translators: %.1f: percentage of passive voice sentences */
                'message' => sprintf(__('%.1f%% passive voice (high)', 'seopulse'), $passive_percentage),
            ];
        } else {
            $checks[] = [
                'name'    => 'passive_voice',
                'status'  => 'success',
                /* translators: %.1f: percentage of passive voice sentences */
                'message' => sprintf(__('%.1f%% passive voice (good)', 'seopulse'), $passive_percentage),
            ];
        }

        return [
            'penalty'         => $penalty,
            'recommendations' => $recommendations,
            'data'            => $data,
            'checks'          => $checks,
        ];
    }

    /**
     * Consecutive sentences starting with the same word analysis - NEW FEATURE
     *
     * @param string $text Text
     * @return array{penalty: int, recommendations: array, data: array, checks: array}
     */
    private function analyze_consecutive_sentences(string $text): array
    {
        $penalty         = 0;
        $recommendations = [];
        $checks          = [];

        $sentences           = preg_split('/[.!?]+/', $text, -1, PREG_SPLIT_NO_EMPTY);
        $consecutive_issues  = 0;
        $previous_first_word = '';

        foreach ($sentences as $sentence) {
            $sentence_trimmed = trim($sentence);
            $words            = Words::list($sentence_trimmed);

            if (empty($words)) {
                continue;
            }

            $first_word = mb_strtolower($words[0]);

            // Ignore articles and common words
            $ignore_words = ['the', 'a', 'an', 'le', 'la', 'les', 'un', 'une', 'des'];

            if (in_array($first_word, $ignore_words, true)) {
                continue;
            }

            if ($first_word === $previous_first_word && !empty($previous_first_word)) {
                ++$consecutive_issues;
            }

            $previous_first_word = $first_word;
        }

        $data = [
            'consecutive_issues' => $consecutive_issues,
        ];

        // Check: Consecutive sentences
        if ($consecutive_issues > 3) {
            $penalty          += 3;
            $recommendations[] = [
                'type'             => 'consecutive_sentences',
                'priority'         => 'low',
                'message'          => sprintf(
                    /* translators: %d: number of issues */
                    __('You have %d instances of consecutive sentences starting with the same word.', 'seopulse'),
                    $consecutive_issues,
                ),
                'action'           => __('Vary your sentence beginnings for better flow and engagement', 'seopulse'),
                'estimated_impact' => 3,
            ];
            $checks[]          = [
                'name'    => 'consecutive_sentences',
                'status'  => 'warning',
                'message' => sprintf(
                    /* translators: %d: number of consecutive sentence issues */
                    __('%d consecutive sentences issue(s)', 'seopulse'),
                    $consecutive_issues,
                ),
            ];
        } else {
            $checks[] = [
                'name'    => 'consecutive_sentences',
                'status'  => 'success',
                'message' => __('Good sentence variation', 'seopulse'),
            ];
        }

        return [
            'penalty'         => $penalty,
            'recommendations' => $recommendations,
            'data'            => $data,
            'checks'          => $checks,
        ];
    }
}
