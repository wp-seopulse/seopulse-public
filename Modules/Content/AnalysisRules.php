<?php

/**
 * The rules of the instant (text) analysis: one table, read by PHP and exported to JavaScript.
 *
 * Every outcome of a text check (status, penalty, message, issue, recommendation) is declared here once.
 * The PHP checks decide *which* outcome applies and call result(); the editor does the same in JavaScript
 * from export(), so penalties, thresholds and texts cannot drift apart. The checks that need the site
 * (links, featured image, file names, social tags, similarity, other contents) are not in this table.
 *
 * Message templates use sprintf placeholders (%d, %s, %1$d, %.2f). Texts that depend on a count in the
 * plural are `plural()` specs: the forms already translated, and which form each count uses, so JavaScript
 * needs no translation catalogue of its own.
 *
 * @package SEOPulse\Modules\Content
 * @since 1.9.5
 */

declare(strict_types=1);

namespace SEOPulse\Modules\Content;

if (!defined('ABSPATH')) {
    exit();
}

final class AnalysisRules
{
    /** Bumped when the shape of export() changes, so a cached editor script can tell it is out of date. */
    public const FORMAT_VERSION = 1;

    /** Counts above this use the last 100 counts' rule (plural forms follow n % 100 in every language WordPress ships). */
    private const PLURAL_SPAN = 200;

    /** @var array<string, array<string, array<string, mixed>>>|null */
    private static ?array $outcomes = null;

    /**
     * Builds the CheckResult of one outcome.
     *
     * @param string               $check  Check name (key of outcomes()).
     * @param string               $code   Outcome code.
     * @param list<int|float|string> $vars Values for the placeholders of the message, in order.
     * @param array<string, mixed> $data   `penalty` overrides the table's; the rest goes to CheckResult::$data.
     * @param list<int|float|string> $recVars Values for the placeholders of the recommendation texts (default: $vars).
     */
    public static function result(
        string $check,
        string $code,
        array $vars = [],
        array $data = [],
        ?array $recVars = null,
    ): CheckResult {
        $spec = self::outcomes()[$check][$code];
        $penalty = (int) ($data['penalty'] ?? $spec['p']);
        unset($data['penalty']);

        $issues = [];
        if (isset($spec['i'])) {
            $issues[] = ['type' => $spec['i'][0], 'severity' => $spec['i'][1], 'message' => (string) $spec['i'][2]];
        }

        $recommendations = [];
        if (isset($spec['r'])) {
            $rv = $recVars ?? $vars;
            $rec = $spec['r'];
            $recommendations[] = [
                'type' => $rec[0],
                'priority' => $data['priority'] ?? $rec[1],
                'message' => self::fill($rec[2], $rv),
                'action' => self::fill($rec[3], $rv),
                'estimated_impact' => (int) ($data['impact'] ?? $rec[4]),
            ];
        }
        unset($data['priority'], $data['impact']);

        return new CheckResult(
            $check,
            $spec['s'],
            self::fill($spec['m'], $vars),
            $penalty,
            $issues,
            $recommendations,
            $data,
        );
    }

    /**
     * The same facts as a plain array (the extra checks some results carry).
     *
     * @param list<int|float|string> $vars
     * @return array{name: string, status: string, message: string}
     */
    public static function line(string $check, string $code, array $vars = []): array
    {
        $spec = self::outcomes()[$check][$code];

        return ['name' => $check, 'status' => $spec['s'], 'message' => self::fill($spec['m'], $vars)];
    }

    /**
     * Penalty of an outcome.
     */
    public static function penalty(string $check, string $code): int
    {
        return (int) self::outcomes()[$check][$code]['p'];
    }

    /**
     * Fills a template, or picks the plural form of a plural spec.
     *
     * @param string|array<string, mixed> $template
     * @param list<int|float|string>      $vars
     */
    public static function fill($template, array $vars): string
    {
        if (is_array($template)) {
            $count = (int) ($vars[$template['at']] ?? 0);
            $template = (string) ($template['forms'][self::pluralIndex($template, $count)] ?? '');
        }

        return $vars === [] ? (string) $template : vsprintf((string) $template, $vars);
    }

    /**
     * A plural text: its forms (translated) and the form index of each count 0..PLURAL_SPAN-1.
     *
     * @param int $at Position of the count among the placeholders' values.
     * @return array{forms: list<string>, map: list<int>, at: int}
     */
    public static function plural(string $singular, string $plural, int $at = 0): array
    {
        $forms = [];
        $map = [];
        for ($n = 0; $n < self::PLURAL_SPAN; $n++) {
            $text = _n($singular, $plural, $n, 'seopulse');
            $idx = array_search($text, $forms, true);
            if ($idx === false) {
                $forms[] = $text;
                $idx = count($forms) - 1;
            }
            $map[] = $idx;
        }

        return ['forms' => $forms, 'map' => $map, 'at' => $at];
    }

    /**
     * Index of the plural form used by a count (the rule JavaScript applies too).
     *
     * @param array<string, mixed> $spec A plural() spec.
     */
    public static function pluralIndex(array $spec, int $count): int
    {
        if ($count >= self::PLURAL_SPAN) {
            $count = self::PLURAL_SPAN - 100 + ($count % 100);
        }

        return (int) ($spec['map'][$count] ?? 0);
    }

    /**
     * Everything the editor needs: outcomes, thresholds, tiers, weights, word lists.
     *
     * @param array<string, mixed> $config ContentAnalyzer config (after its filter).
     * @param \WP_Post|null       $post   The content being edited: sets the language, the word lists and which
     *     checks apply.
     * @return array<string, mixed>
     */
    public static function export(array $config, ?\WP_Post $post = null): array
    {
        $thresholds = (array) apply_filters(
            'seopulse_score_thresholds',
            \SEOPulse\Services\ScoreCalculator::DEFAULT_THRESHOLDS,
        );

        $rules = [
            'format' => self::FORMAT_VERSION,
            'outcomes' => self::outcomes(),
            'plurals' => self::plurals(),
            'config' => self::exportedConfig($config),
            'tiers' => ContentAnalyzer::CHECK_TIERS,
            'weights' => self::moduleWeights(),
            'thresholds' => $thresholds,
            'cap' => ScoreCap::export(ScoreCap::config($post, $thresholds, $config)),
            'meta' => [
                'config' => array_intersect_key(
                    (array) apply_filters('seopulse_meta_analyzer_config', MetaAnalyzer::DEFAULT_CONFIG),
                    array_flip([
                        'title_min_length',
                        'title_max_length',
                        'title_optimal_min',
                        'title_optimal_max',
                        'title_max_pixels',
                        'title_optimal_pixels',
                        'desc_min_length',
                        'desc_max_length',
                        'desc_optimal_min',
                        'desc_optimal_max',
                    ]),
                ),
                'cta' => MetaAnalyzer::ctaPhrases(),
                'checks' => self::metaCheckNames(),
            ],
            'keywords' => [
                'mode' => KeywordScoring::mode(),
                'primary_weight' => KeywordScoring::primaryWeight(),
                'checks' => KeywordBreakdown::CHECKS,
                'primary_only' => KeywordScoring::PRIMARY_ONLY,
            ],
            'locale' => $post !== null ? \SEOPulse\Modules\I18n\LanguageDetector::locale((int) $post->ID) : '',
            'flags' => self::flags($post),
            'lists' => self::lists($post),
            'soft' => \SEOPulse\Core\Text\KeywordMatcher::isSoft(),
            'stemming' => KeywordStemming::languageFor($post),
            // Language, formula and syllable rules of the quick readability check (null profile: no check).
            'readability' => ReadabilityLanguage::export($post),
        ];

        /**
         * Filters the rules sent to the editor (word lists of other languages, for example).
         * Changing a value here changes the instant analysis only; change the PHP check as well.
         *
         * @since 1.9.5
         * @param array<string, mixed> $rules
         */
        $rules = apply_filters('seopulse_analysis_rules_export', $rules);
        $rules['hash'] = substr(md5((string) wp_json_encode($rules)), 0, 12);

        return $rules;
    }

    /**
     * Which checks apply to this content (the same filters as the checks).
     *
     * @return array<string, bool>
     */
    private static function flags(?\WP_Post $post): array
    {
        $type = $post !== null ? $post->post_type : '';
        $secondaryTypes = apply_filters('seopulse_content_length_secondary_post_types', ['attachment'], $post);

        return [
            'title_number' => (bool) apply_filters('seopulse_title_number_check_enabled', true, $post),
            'title_power_words' => (bool) apply_filters('seopulse_title_power_words_check_enabled', true, $post),
            'title_sentiment' => (bool) apply_filters('seopulse_title_sentiment_check_enabled', true, $post),
            'table_of_contents' => (bool) apply_filters('seopulse_toc_check_enabled', true, $post),
            'content_media' => (bool) apply_filters(
                'seopulse_content_media_check_enabled',
                $type !== 'attachment',
                $post,
            ),
            'length_secondary' => is_array($secondaryTypes) && in_array($type, $secondaryTypes, true),
        ];
    }

    /**
     * Word lists of the content's language and the detection lists (all already normalised and filtered).
     *
     * @return array<string, mixed>
     */
    private static function lists(?\WP_Post $post): array
    {
        $locale = $post !== null ? \SEOPulse\Modules\I18n\LanguageDetector::locale((int) $post->ID) : '';
        $code = strtolower(substr($locale, 0, 2));

        return [
            'titleNumberWords' => \SEOPulse\Core\Text\TitleNumbers::wordsFor($code),
            'powerWords' => \SEOPulse\Core\Text\PowerWords::listFor($code),
            'sentiment' => \SEOPulse\Core\Text\SentimentLexicon::listsFor($code),
            'tocMarkers' => TocDetector::markers(),
            'videoHosts' => MediaInventory::videoHosts(),
        ];
    }

    /**
     * Named plurals shared by several messages.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function plurals(): array
    {
        static $cache = null;

        return $cache ??= [
            'more_words' => self::plural('%1$d more word to reach %2$d', '%1$d more words to reach %2$d'),
            'image' => self::plural('%d image', '%d images'),
            'video' => self::plural('%d video', '%d videos'),
            'audio' => self::plural('%d audio', '%d audio'),
            'embed' => self::plural('%d embed', '%d embeds'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function exportedConfig(array $config): array
    {
        $keys = [
            'length_tiers',
            'length_penalties',
            'title_min_length',
            'title_max_length',
            'title_optimal_min',
            'title_optimal_max',
            'keyword_density_min',
            'keyword_density_max',
            'min_h2_count',
            'toc_min_words',
            'toc_min_h2',
            'min_media',
            'min_images',
            'min_word_count',
            'optimal_word_count',
            'excellent_word_count',
        ];
        $out = [];
        foreach ($keys as $key) {
            if (array_key_exists($key, $config)) {
                $out[$key] = $config[$key];
            }
        }
        $scale = ContentLengthScale::fromConfig($config);
        $out['length_tiers'] = $scale['tiers'];
        $out['length_penalties'] = $scale['penalties'];

        return $out;
    }

    /**
     * Weights of the score modules, the same filter as the PHP score.
     *
     * @return array<string, float>
     */
    private static function moduleWeights(): array
    {
        return (array) apply_filters('seopulse_score_weights', \SEOPulse\Services\ScoreCalculator::DEFAULT_WEIGHTS);
    }

    /**
     * Names of the meta title and meta description checks (module `meta`, not `content`).
     *
     * @return list<string>
     */
    public static function metaCheckNames(): array
    {
        return array_keys(self::metaOutcomes());
    }

    /**
     * Outcomes of the meta title and meta description checks (MetaAnalyzer), same layout as outcomes().
     *
     * @return array<string, array<string, array<string, mixed>>>
     */
    private static function metaOutcomes(): array
    {
        $line = static fn(
            string $status,
            string $message,
            int $penalty = 0,
            ?array $issue = null,
            ?array $rec = null,
        ): array => array_filter(
            ['s' => $status, 'p' => $penalty, 'm' => $message, 'i' => $issue, 'r' => $rec],
            static fn($v) => $v !== null,
        );

        return [
            'meta_title_present' => [
                'missing' => $line(
                    'error',
                    __('Meta title is missing', 'seopulse'),
                    20,
                    ['meta_title_missing', 'high', __('Meta title is missing', 'seopulse')],
                    [
                        'meta_title',
                        'high',
                        __('No custom meta title is set. Search engines will use your post title instead.', 'seopulse'),
                        __(
                            'Create a compelling meta title optimized for search results (50-60 characters)',
                            'seopulse',
                        ),
                        20,
                    ],
                ),
                'ok' => $line('success', __('Meta title is set', 'seopulse')),
            ],
            'meta_title_length' => [
                'short' => $line(
                    'warning',
                    /* translators: %d: character count */
                    __('Meta title too short: %d chars', 'seopulse'),
                    10,
                    null,
                    [
                        'meta_title',
                        'medium',
                        /* translators: %d: current length */ __(
                            'Your meta title is only %d characters. It should be longer to use available space in search results.',
                            'seopulse',
                        ),
                        __('Expand your meta title to 50-60 characters', 'seopulse'),
                        10,
                    ],
                ),
                'optimal' => $line(
                    'success',
                    /* translators: %d: character count */ __('Meta title length optimal: %d chars', 'seopulse'),
                ),
                'long' => $line(
                    'warning',
                    /* translators: %d: character count */ __('Meta title too long: %d chars', 'seopulse'),
                ),
                'good' => $line(
                    'success',
                    /* translators: %d: character count */ __('Meta title length good: %d chars', 'seopulse'),
                ),
            ],
            'meta_title_pixel_width' => [
                'wide' => $line(
                    'error',
                    /* translators: %d: estimated pixel width */
                    __('Meta title too wide: ~%d pixels', 'seopulse'),
                    15,
                    ['meta_title_too_long', 'medium', __('Meta title is too long', 'seopulse')],
                    [
                        'meta_title',
                        'high',
                        /* translators: %d: estimated pixel width */ __(
                            'Your meta title is approximately %d pixels wide. Google typically displays up to 600 pixels.',
                            'seopulse',
                        ),
                        __('Shorten your meta title to prevent truncation in search results', 'seopulse'),
                        15,
                    ],
                ),
                'acceptable' => $line(
                    'warning',
                    /* translators: %d: estimated pixel width */ __(
                        'Meta title width: ~%d pixels (acceptable)',
                        'seopulse',
                    ),
                ),
                'optimal' => $line(
                    'success',
                    /* translators: %d: estimated pixel width */ __('Meta title width optimal: ~%d pixels', 'seopulse'),
                ),
            ],
            'keyword_in_meta_title' => [
                'found' => $line('success', __('Focus keyword in meta title', 'seopulse')),
                'missing' => $line('error', __('Focus keyword not in meta title', 'seopulse'), 12, null, [
                    'keyword_meta_title',
                    'high',
                    /* translators: %s: focus keyword(s) */ __(
                        'None of your focus keywords ("%s") are in the meta title.',
                        'seopulse',
                    ),
                    __('Include your focus keyword in the meta title, preferably at the beginning', 'seopulse'),
                    12,
                ]),
            ],
            'keyword_meta_title_position' => [
                'start' => $line('success', __('Focus keyword at the beginning (optimal)', 'seopulse')),
            ],
            'meta_description_present' => [
                'missing' => $line(
                    'error',
                    __('Meta description is missing', 'seopulse'),
                    25,
                    ['meta_description_missing', 'high', __('Meta description is missing', 'seopulse')],
                    [
                        'meta_description',
                        'high',
                        __(
                            'No meta description is set. Search engines will generate one automatically, which may not be optimal.',
                            'seopulse',
                        ),
                        __(
                            'Write a compelling meta description (140-155 characters) that summarizes your content and includes a call-to-action',
                            'seopulse',
                        ),
                        25,
                    ],
                ),
                'ok' => $line('success', __('Meta description is set', 'seopulse')),
            ],
            'meta_description_length' => [
                'short' => $line(
                    'warning',
                    /* translators: %d: character count */
                    __('Meta description too short: %d chars', 'seopulse'),
                    10,
                    null,
                    [
                        'meta_description',
                        'medium',
                        /* translators: %d: current length */ __(
                            'Your meta description is %d characters. It should be longer to maximize visibility.',
                            'seopulse',
                        ),
                        __('Expand your meta description to 140-155 characters', 'seopulse'),
                        10,
                    ],
                ),
                'long' => $line(
                    'error',
                    /* translators: %d: character count */
                    __('Meta description too long: %d chars', 'seopulse'),
                    15,
                    ['meta_description_too_long', 'medium', __('Meta description is too long', 'seopulse')],
                    [
                        'meta_description',
                        'high',
                        /* translators: %d: current length */ __(
                            'Your meta description is %d characters. Google typically shows up to 155-160 characters.',
                            'seopulse',
                        ),
                        __(
                            'Shorten your meta description while keeping the key message and call-to-action',
                            'seopulse',
                        ),
                        15,
                    ],
                ),
                'optimal' => $line(
                    'success',
                    /* translators: %d: character count */ __('Meta description length optimal: %d chars', 'seopulse'),
                ),
                'good' => $line(
                    'success',
                    /* translators: %d: character count */ __('Meta description length good: %d chars', 'seopulse'),
                ),
            ],
            'keyword_in_meta_description' => [
                'found' => $line('success', __('Focus keyword in meta description', 'seopulse')),
                'missing' => $line('warning', __('Focus keyword not in meta description', 'seopulse'), 8, null, [
                    'keyword_meta_description',
                    'medium',
                    __('Your focus keyword is not in the meta description.', 'seopulse'),
                    __('Include your focus keyword naturally in the meta description', 'seopulse'),
                    8,
                ]),
            ],
            'meta_description_cta' => [
                'missing' => $line('warning', __('No call-to-action detected', 'seopulse'), 3, null, [
                    'meta_description_cta',
                    'low',
                    __('Your meta description doesn\'t appear to have a call-to-action.', 'seopulse'),
                    __(
                        'Add an action phrase like "Learn more", "Read now", "Discover how" to encourage clicks',
                        'seopulse',
                    ),
                    3,
                ]),
                'ok' => $line('success', __('Call-to-action present', 'seopulse')),
            ],
        ];
    }

    /**
     * The outcomes of every text check.
     *
     * s: status, p: penalty, m: message, i: issue [type, severity, message],
     * r: recommendation [type, priority, message, action, estimated impact].
     *
     * @return array<string, array<string, array<string, mixed>>>
     */
    public static function outcomes(): array
    {
        if (self::$outcomes !== null) {
            return self::$outcomes;
        }

        $ok = static fn(string $m): array => ['s' => 'success', 'p' => 0, 'm' => $m];
        $warn = static fn(string $m, int $p = 0, ?array $r = null, ?array $i = null): array => array_filter(
            ['s' => 'warning', 'p' => $p, 'm' => $m, 'i' => $i, 'r' => $r],
            static fn($v) => $v !== null,
        );
        $err = static fn(string $m, int $p, ?array $i, ?array $r): array => array_filter(
            ['s' => 'error', 'p' => $p, 'm' => $m, 'i' => $i, 'r' => $r],
            static fn($v) => $v !== null,
        );

        self::$outcomes =
            [
                'title_present' => [
                    'missing' => $err(
                        __('Post title is missing', 'seopulse'),
                        30,
                        ['title_missing', 'critical', __('Title is missing', 'seopulse')],
                        [
                            'title_missing',
                            'critical',
                            __('Your post has no title. This is critical for SEO.', 'seopulse'),
                            __('Add a descriptive, keyword-rich title (50-60 characters)', 'seopulse'),
                            30,
                        ],
                    ),
                    'ok' => $ok(__('Post title is present', 'seopulse')),
                ],
                'title_length' => [
                    'short' => $err(
                        /* translators: %d: title character count */
                        __('Title is too short (%d chars)', 'seopulse'),
                        15,
                        ['title_too_short', 'high', __('Title is too short', 'seopulse')],
                        [
                            'title_length',
                            'high',
                            /* translators: %d: title character count */
                            __(
                                'Your title has %d characters. Aim for 50-60 characters for optimal display in search results.',
                                'seopulse',
                            ),
                            __('Expand your title to include more descriptive keywords', 'seopulse'),
                            15,
                        ],
                    ),
                    'long' => $warn(
                        /* translators: %d: title character count */
                        __('Title is too long (%d chars)', 'seopulse'),
                        10,
                        [
                            'title_length',
                            'medium',
                            /* translators: %d: title character count */
                            __(
                                'Your title has %d characters. Titles over 60 characters may be cut off in search results.',
                                'seopulse',
                            ),
                            __('Shorten your title while keeping the main keywords', 'seopulse'),
                            10,
                        ],
                        ['title_too_long', 'medium', __('Title may be truncated in search results', 'seopulse')],
                    ),
                    'optimal' => $ok(
                        /* translators: %d: title character count */
                        __('Title length is optimal (%d chars)', 'seopulse'),
                    ),
                    'acceptable' => $warn(
                        /* translators: %d: title character count */
                        __('Title length is acceptable (%d chars)', 'seopulse'),
                    ),
                ],
                'keyword_in_title' => [
                    'found' => $ok(
                        /* translators: %s: focus keyword */
                        __('Focus keyword "%s" is in the title', 'seopulse'),
                    ),
                    'missing' => $err(
                        __('Focus keyword is not in the title', 'seopulse'),
                        12,
                        ['keyword_not_in_title', 'high', __('Focus keyword not found in title', 'seopulse')],
                        [
                            'keyword_title',
                            'high',
                            /* translators: %s: focus keyword */
                            __('Your focus keyword "%s" doesn\'t appear in the title.', 'seopulse'),
                            __('Include your focus keyword in the title, preferably near the beginning', 'seopulse'),
                            12,
                        ],
                    ),
                ],
                'keyword_title_position' => [
                    'not_in_title' => $warn(__('Cannot check keyword position — keyword not in title', 'seopulse')),
                    'start' => $ok(__('Focus keyword is at the beginning of the title (optimal)', 'seopulse')),
                    'later' => $warn(__('Focus keyword is not at the beginning of the title', 'seopulse')),
                ],
                'title_number' => [
                    'found' => $ok(__('The title contains a number', 'seopulse')),
                    'year_only' => $warn(__('The only number in the title is a year', 'seopulse'), 0, [
                        'title_number',
                        'low',
                        __(
                            'A year shows the content is up to date, but a quantity ("7 tips", "3 steps") is more engaging.',
                            'seopulse',
                        ),
                        __('If it fits the content, add a number to the title', 'seopulse'),
                        1,
                    ]),
                    'none' => $warn(__('The title does not contain a number', 'seopulse'), 1, [
                        'title_number',
                        'low',
                        __('Titles with a number (a list, a quantity) tend to get more clicks.', 'seopulse'),
                        __('If it fits the content, add a number to the title', 'seopulse'),
                        1,
                    ]),
                ],
                'title_power_words' => [
                    'found' => $ok(
                        /* translators: %s: power words found in the title */
                        __('The title uses a power word (%s)', 'seopulse'),
                    ),
                    'none' => $warn(__('The title has no power word', 'seopulse'), 1, [
                        'title_power_words',
                        'low',
                        __(
                            'Power words (best, guide, free, easy…) make a title more attractive in search results.',
                            'seopulse',
                        ),
                        __('Consider a power word in the title, without losing clarity', 'seopulse'),
                        1,
                    ]),
                ],
                'title_sentiment' => [
                    'positive' => $ok(__('The title has a positive tone', 'seopulse')),
                    'negative' => $ok(
                        __(
                            'The title has a negative tone (it can work well for warnings and mistakes to avoid)',
                            'seopulse',
                        ),
                    ),
                    'mixed' => $ok(__('The title mixes positive and negative words', 'seopulse')),
                    'none' => $warn(__('The title has no emotional tone', 'seopulse'), 1, [
                        'title_sentiment',
                        'low',
                        __(
                            'A title with an emotional word, positive or negative, stands out more in search results.',
                            'seopulse',
                        ),
                        __('Consider a word that conveys a benefit or a risk, without exaggerating', 'seopulse'),
                        1,
                    ]),
                ],
                'keyword_in_slug' => [
                    'no_slug' => $warn(__('Post slug is not set yet', 'seopulse')),
                    'found' => $ok(__('Focus keyword appears in the URL slug', 'seopulse')),
                    'missing' => $warn(__('Focus keyword not found in URL slug', 'seopulse'), 3, [
                        'keyword_slug',
                        'low',
                        __('Your focus keyword doesn\'t appear in the URL slug.', 'seopulse'),
                        __('Edit the permalink to include your focus keyword', 'seopulse'),
                        3,
                    ]),
                ],
                'keyword_in_headings' => [
                    'found' => $ok(__('Focus keyword appears in at least one H2 heading', 'seopulse')),
                    'missing' => $warn(__('Focus keyword not found in H2 headings', 'seopulse'), 8, [
                        'keyword_headings',
                        'medium',
                        __('Your focus keyword doesn\'t appear in any H2 headings.', 'seopulse'),
                        __('Include your focus keyword in at least one H2 heading', 'seopulse'),
                        8,
                    ]),
                ],
                'keyword_in_content' => [
                    'found' => $ok(__('Focus keyword found in content', 'seopulse')),
                    'missing' => $err(
                        __('Focus keyword not found in content', 'seopulse'),
                        15,
                        ['keyword_not_in_content', 'high', __('Focus keywords not found in content', 'seopulse')],
                        [
                            'keyword_usage',
                            'high',
                            /* translators: %s: focus keyword */
                            __('Your focus keyword "%s" doesn\'t appear in the content.', 'seopulse'),
                            __('Naturally incorporate your focus keyword throughout the text', 'seopulse'),
                            15,
                        ],
                    ),
                ],
                'keyword_in_intro' => [
                    'found' => $ok(__('Focus keyword appears in the introduction', 'seopulse')),
                    'missing' => $warn(__('Focus keyword not in first paragraph', 'seopulse'), 5, [
                        'keyword_intro',
                        'low',
                        __('Your focus keyword doesn\'t appear in the first paragraph.', 'seopulse'),
                        __('Add your focus keyword in the introduction for better relevance', 'seopulse'),
                        5,
                    ]),
                ],
                'keyword_density' => [
                    'low' => $warn(
                        /* translators: %.2f: keyword density percentage */
                        __('Keyword density: %.2f%% (low)', 'seopulse'),
                        8,
                        [
                            'keyword_density',
                            'medium',
                            /* translators: %1$.2f: current keyword density, %2$.1f: minimum recommended density */
                            __(
                                'Keyword density is %1$.2f%%. Aim for at least %2$.1f%% for better optimization.',
                                'seopulse',
                            ),
                            __('Use your focus keyword more often in the content', 'seopulse'),
                            8,
                        ],
                    ),
                    'high' => $warn(
                        /* translators: %.2f: keyword density percentage */
                        __('Keyword density: %.2f%% (too high)', 'seopulse'),
                        10,
                        [
                            'keyword_density',
                            'medium',
                            /* translators: %.2f: keyword density percentage */
                            __(
                                'Keyword density is %.2f%%. This might be considered keyword stuffing. Aim for 0.5-2.5%%.',
                                'seopulse',
                            ),
                            __('Reduce keyword usage and use synonyms and related terms', 'seopulse'),
                            10,
                        ],
                        ['keyword_density_high', 'medium', __('Keyword density is too high', 'seopulse')],
                    ),
                    'optimal' => $ok(
                        /* translators: %.2f: keyword density percentage */
                        __('Keyword density: %.2f%% (optimal)', 'seopulse'),
                    ),
                ],
                'keyword_density_spam' => [
                    'spam' => $warn(
                        /* translators: %.2f: total keyword density percentage */
                        __('Total keyword density: %.2f%% (spam risk)', 'seopulse'),
                        8,
                        [
                            'keyword_density_total',
                            'high',
                            /* translators: %.2f: combined keyword density percentage */
                            __(
                                'Combined keyword density is %.2f%%. This may be flagged as keyword stuffing by search engines.',
                                'seopulse',
                            ),
                            __('Reduce keyword repetition across all focus keywords', 'seopulse'),
                            8,
                        ],
                        [
                            'total_keyword_density_spam',
                            'medium',
                            __('Total keyword density exceeds 5% — spam risk', 'seopulse'),
                        ],
                    ),
                    'ok' => $ok(
                        /* translators: %.2f: total keyword density percentage */
                        __('Total keyword density: %.2f%% (OK)', 'seopulse'),
                    ),
                ],
                'has_h2_headings' => [
                    'none' => $err(
                        __('No H2 headings found in content', 'seopulse'),
                        15,
                        ['no_h2_headings', 'high', __('No H2 headings found', 'seopulse')],
                        [
                            'heading_structure',
                            'high',
                            __(
                                'Your content lacks H2 headings. Headings help structure your content for readers and search engines.',
                                'seopulse',
                            ),
                            __('Break your content into sections with descriptive H2 headings', 'seopulse'),
                            15,
                        ],
                    ),
                    'ok' => $ok(
                        /* translators: %d: number of H2 headings */
                        __('%d H2 headings found', 'seopulse'),
                    ),
                    'few' => $warn(
                        /* translators: %d: number of H2 headings */
                        __('Only %d H2 heading(s) found', 'seopulse'),
                        5,
                        [
                            'heading_structure',
                            'medium',
                            __('Add more H2 headings to better structure your content.', 'seopulse'),
                            /* translators: %d: minimum recommended number of H2 headings */
                            __('Add at least %d H2 headings', 'seopulse'),
                            5,
                        ],
                    ),
                ],
                'no_h1_in_content' => [
                    'multiple' => $warn(
                        /* translators: %d: number of H1 tags */
                        __('%d H1 tag(s) found in content', 'seopulse'),
                        5,
                        [
                            'heading_structure',
                            'low',
                            __('Avoid using H1 tags in your content. The post title already serves as H1.', 'seopulse'),
                            __('Replace H1 tags with H2 or H3', 'seopulse'),
                            5,
                        ],
                        ['multiple_h1', 'low', __('Multiple H1 tags detected in content', 'seopulse')],
                    ),
                    'none' => $ok(__('No H1 tags in content (good)', 'seopulse')),
                ],
                'heading_hierarchy' => [
                    'bad' => $warn(__('Heading hierarchy needs improvement', 'seopulse'), 5, [
                        'heading_hierarchy',
                        'low',
                        __(
                            'Your heading hierarchy is not optimal. Headings should follow a logical order (H2, then H3, etc.).',
                            'seopulse',
                        ),
                        __('Reorganize headings to follow a proper hierarchy', 'seopulse'),
                        5,
                    ]),
                    'ok' => $ok(__('Heading hierarchy is correct', 'seopulse')),
                ],
                'paragraph_length' => [
                    'long' => $warn(
                        /* translators: %d: number of long paragraphs */
                        __('%d paragraph(s) are too long', 'seopulse'),
                        3,
                        [
                            'paragraph_length',
                            'low',
                            /* translators: %d: number of paragraphs exceeding the word limit */
                            __('%d paragraph(s) exceed 150 words. Shorter paragraphs improve readability.', 'seopulse'),
                            __('Break long paragraphs into shorter ones', 'seopulse'),
                            3,
                        ],
                    ),
                    'ok' => $ok(__('All paragraphs have a reasonable length', 'seopulse')),
                ],
                'sentence_length' => [
                    'long' => $warn(
                        /* translators: %1$d: number of long sentences, %2$d: total sentences */
                        __('%1$d of %2$d sentences are too long', 'seopulse'),
                        3,
                        [
                            'sentence_length',
                            'low',
                            /* translators: %1$d: number of long sentences, %2$d: total sentences */
                            __(
                                '%1$d of %2$d sentences exceed 25 words. Aim for concise sentences to improve readability.',
                                'seopulse',
                            ),
                            __('Split long sentences into shorter, clearer ones', 'seopulse'),
                            3,
                        ],
                    ),
                    'ok' => $ok(__('Sentence lengths are reasonable', 'seopulse')),
                ],
                'list_usage' => [
                    'none' => $warn(__('No lists found in content', 'seopulse'), 2, [
                        'list_usage',
                        'low',
                        __(
                            'Your content doesn\'t use any lists. Bulleted or numbered lists improve scannability.',
                            'seopulse',
                        ),
                        __('Add at least one list to highlight key points', 'seopulse'),
                        2,
                    ]),
                    'ok' => $ok(
                        /* translators: %d: number of lists */
                        __('%d list(s) found in content', 'seopulse'),
                    ),
                ],
                'table_of_contents' => [
                    'found' => $ok(__('The content has a table of contents', 'seopulse')),
                    'missing' => $warn(__('Long content without a table of contents', 'seopulse'), 1, [
                        'table_of_contents',
                        'low',
                        /* translators: 1: word count, 2: number of H2 headings */
                        __(
                            'This content has %1$d words and %2$d sections. A table of contents helps readers jump to what they need.',
                            'seopulse',
                        ),
                        __(
                            'Add a table of contents, for example with the SEOPulse Table of Contents block',
                            'seopulse',
                        ),
                        1,
                    ]),
                ],
                'content_media' => [
                    'ok' => $ok(
                        /* translators: %s: list of media found, e.g. "2 images, 1 video" */
                        __('Media in content: %s', 'seopulse'),
                    ),
                    'none' => $warn(__('No media in content', 'seopulse'), 6, [
                        'content_media',
                        'medium',
                        __(
                            'Your content has no image, video or embed. Media make a page more engaging and easier to read.',
                            'seopulse',
                        ),
                        __('Add a relevant image, a video or an embed', 'seopulse'),
                        6,
                    ]),
                    'few' => $warn(
                        /* translators: 1: media found, 2: number of media recommended */
                        __('Media in content: %1$s (aim for at least %2$d)', 'seopulse'),
                        6,
                        [
                            'content_media',
                            'medium',
                            __(
                                'Your content has no image, video or embed. Media make a page more engaging and easier to read.',
                                'seopulse',
                            ),
                            __('Add a relevant image, a video or an embed', 'seopulse'),
                            6,
                        ],
                    ),
                ],
                'images_alt' => [
                    'ok' => $ok(__('All images have alt text', 'seopulse')),
                    'missing' => $err(
                        /* translators: %d: number of images missing alt text */
                        __('%d image(s) without alt text', 'seopulse'),
                        8,
                        ['missing_alt_tags', 'medium', __('Images without alt attributes', 'seopulse')],
                        [
                            'image_alt',
                            'medium',
                            self::plural(
                                '%d image is missing an alt attribute.',
                                '%d images are missing alt attributes.',
                            ),
                            __('Add descriptive alt text to all images for better accessibility and SEO', 'seopulse'),
                            8,
                        ],
                    ),
                    'weak' => $warn(
                        /* translators: %d: number of images whose alt text is too long or is a file name */
                        __('%d image(s) with a weak alt text', 'seopulse'),
                        3,
                        [
                            'image_alt_weak',
                            'low',
                            self::plural(
                                '%d image has an alt text that is too long or looks like a file name.',
                                '%d images have an alt text that is too long or looks like a file name.',
                            ),
                            __(
                                'Describe the image in a short sentence (125 characters at most), not with its file name',
                                'seopulse',
                            ),
                            3,
                        ],
                    ),
                    'no_keyword' => $warn(__('No image alt text contains the target keyword', 'seopulse'), 2, [
                        'image_alt_keyword',
                        'low',
                        __('None of the alt texts of your images mentions the target keyword.', 'seopulse'),
                        __('Use the target keyword in the alt text of one image, when it describes it', 'seopulse'),
                        2,
                    ]),
                ],
                'readability' => [
                    'very_difficult' => $warn(
                        /* translators: 1: name of the readability formula (Flesch, Gulpease...), 2: score */
                        __('%1$s readability score: %2$.0f (very difficult)', 'seopulse'),
                        5,
                        [
                            'readability',
                            'medium',
                            /*
                             * translators: 1: name of the readability formula (Flesch, Gulpease...), 2: score, 3: score
                             * to aim for
                             */
                            __(
                                'Your content has a %1$s readability score of %2$.0f (very difficult to read). Aim for %3$d+ for general audiences.',
                                'seopulse',
                            ),
                            __('Use shorter sentences and simpler words to improve readability', 'seopulse'),
                            5,
                        ],
                    ),
                    'difficult' => $warn(
                        /* translators: 1: name of the readability formula (Flesch, Gulpease...), 2: score */
                        __('%1$s readability score: %2$.0f (difficult)', 'seopulse'),
                        3,
                        [
                            'readability',
                            'low',
                            /*
                             * translators: 1: name of the readability formula (Flesch, Gulpease...), 2: score, 3: score
                             * to aim for
                             */
                            __(
                                'Your content has a %1$s readability score of %2$.0f (difficult). Consider simplifying for a wider audience.',
                                'seopulse',
                            ),
                            __('Break up complex sentences and use more common vocabulary', 'seopulse'),
                            3,
                        ],
                    ),
                    'good' => $ok(
                        /* translators: 1: name of the readability formula (Flesch, Gulpease...), 2: score */
                        __('%1$s readability score: %2$.0f (good)', 'seopulse'),
                    ),
                ],
                'content_length' => self::lengthOutcomes($ok),
            ] + self::metaOutcomes();

        return self::$outcomes;
    }

    /**
     * Length outcomes: one message per level, and the recommendation.
     *
     * @return array<string, array<string, mixed>>
     */
    private static function lengthOutcomes(callable $ok): array
    {
        $rec = static fn(string $priority): array => [
            'content_length',
            $priority,
            /*
             * translators: 1: current word count, 2: words missing for the next level, 3: word count of the next level
             */
            __('Your content has %1$d words. Add about %2$d words to reach %3$d, the next length level.', 'seopulse'),
            __('Expand your content with valuable information, examples, or details', 'seopulse'),
            1,
        ];

        return [
            'top' => $ok(
                /* translators: %d: word count */
                __('Comprehensive content length: %d words', 'seopulse'),
            ),
            'tier0' => [
                's' => 'error',
                'p' => 0,
                'm' => /* translators: 1: word count, 2: how many words are missing for the next level */ __(
                    'Content too short: %1$d words (%2$s)',
                    'seopulse',
                ),
                'i' => ['content_too_short', 'high', __('Content is too short', 'seopulse')],
                'r' => $rec('high'),
            ],
            'tier1' => [
                's' => 'warning',
                'p' => 0,
                'm' => /* translators: 1: word count, 2: how many words are missing for the next level */ __(
                    'Short content: %1$d words (%2$s)',
                    'seopulse',
                ),
                'r' => $rec('medium'),
            ],
            'tier2' => [
                's' => 'success',
                'p' => 0,
                'm' => /* translators: 1: word count, 2: how many words are missing for the next level */ __(
                    'Decent content length: %1$d words (%2$s)',
                    'seopulse',
                ),
                'r' => $rec('low'),
            ],
            'tier3' => [
                's' => 'success',
                'p' => 0,
                'm' => /* translators: 1: word count, 2: how many words are missing for the next level */ __(
                    'Good content length: %1$d words (%2$s)',
                    'seopulse',
                ),
            ],
            'tier4' => [
                's' => 'success',
                'p' => 0,
                'm' => /* translators: 1: word count, 2: how many words are missing for the next level */ __(
                    'Very good content length: %1$d words (%2$s)',
                    'seopulse',
                ),
            ],
        ];
    }
}
