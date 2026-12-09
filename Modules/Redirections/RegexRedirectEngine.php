<?php

/**
 * Regex Redirect Engine
 *
 * Provides bounded regex matching with capture-group replacement.
 *
 * @package SEOPulse\Modules\Redirections
 * @since 1.0.0
 */

declare(strict_types=1);

namespace SEOPulse\Modules\Redirections;

if (!defined('ABSPATH')) {
    exit;
}

class RegexRedirectEngine
{
    /** Maximum allowed regex pattern length (characters, or bytes without mbstring). */
    private const MAX_PATTERN_LENGTH = 500;

    /** Maximum subject length evaluated by a redirect regex. */
    private const MAX_SUBJECT_LENGTH = 8192;

    /** PCRE limits applied to every redirect match. */
    private const PCRE_MATCH_LIMIT = 10000;
    private const PCRE_DEPTH_LIMIT = 1000;

    /** @var array<string, true|\WP_Error> */
    private static array $validation_cache = [];

    /** @var array<string, true> */
    private static array $reported_patterns = [];

    /**
     * Validate a raw regex pattern (without delimiters).
     *
     * @param string $pattern Raw regex pattern.
     * @return true|\WP_Error
     */
    public static function validate(string $pattern)
    {
        if ($pattern === '') {
            return new \WP_Error('regex_empty', __('Regex pattern cannot be empty.', 'seopulse'));
        }

        $pattern_length = function_exists('mb_strlen')
            ? mb_strlen($pattern, 'UTF-8')
            : strlen($pattern);

        if ($pattern_length > self::MAX_PATTERN_LENGTH) {
            return new \WP_Error(
                'regex_too_long',
                sprintf(
                    /* translators: %d: maximum pattern length */
                    __('Regex pattern exceeds the maximum length of %d characters.', 'seopulse'),
                    self::MAX_PATTERN_LENGTH,
                ),
            );
        }

        if (self::isDangerous($pattern)) {
            return new \WP_Error(
                'regex_dangerous',
                __('This regex pattern could cause excessive processing and has been rejected.', 'seopulse'),
            );
        }

        $compiled = self::compile($pattern, true);
        // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
        $result = @preg_match($compiled, '');

        if ($result === false) {
            return new \WP_Error(
                'regex_invalid',
                __('The regex pattern is invalid. Please check the syntax.', 'seopulse'),
            );
        }

        return true;
    }

    /**
     * Test whether a URI matches a regex pattern.
     *
     * Invalid legacy rules and PCRE failures are treated as non-matches.
     */
    public static function matches(string $pattern, string $uri, bool $case_insensitive = true): bool
    {
        return self::match($pattern, $uri, $case_insensitive)['matched'];
    }

    /**
     * Match a URI and return captured groups.
     *
     * @param string $pattern Raw regex pattern.
     * @param string $uri Request URI.
     * @return array{matched: bool, captures: array<int|string, string>}
     */
    public static function match(string $pattern, string $uri, bool $case_insensitive = true): array
    {
        $validation = self::getValidation($pattern);

        if (is_wp_error($validation)) {
            self::reportFailure($pattern, $validation->get_error_code());

            return ['matched' => false, 'captures' => []];
        }

        if (strlen($uri) > self::MAX_SUBJECT_LENGTH) {
            self::reportFailure($pattern, 'regex_subject_too_long');

            return ['matched' => false, 'captures' => []];
        }

        $matches = [];
        // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
        $result = @preg_match(self::compile($pattern, $case_insensitive), $uri, $matches);

        if ($result === false) {
            self::reportFailure($pattern, 'regex_execution_error_' . preg_last_error());

            return ['matched' => false, 'captures' => []];
        }

        return [
            'matched'  => $result === 1,
            'captures' => $result === 1 ? $matches : [],
        ];
    }

    /**
     * Apply capture-group replacement to a target URL.
     *
     * @param string $target Target URL template with $N placeholders.
     * @param array<int|string, string> $captures Captured groups from match().
     */
    public static function applyCaptures(string $target, array $captures): string
    {
        // Single pass: a captured value is never re-scanned, so a request URL that itself
        // contains "$1" cannot be expanded again, and "$10" is not mistaken for "$1" + "0".
        $result = preg_replace_callback(
            '/\$\{(\d{1,2})\}|\$(\d{1,2})/',
            static function (array $m) use ($captures): string {
                if (isset($m[2]) && $m[2] !== '') {
                    $digits = $m[2];

                    // Two digits: prefer the two-digit group, else group N followed by a literal digit.
                    if (strlen($digits) === 2 && !array_key_exists((int) $digits, $captures)) {
                        $first = (int) $digits[0];

                        return array_key_exists($first, $captures)
                            ? (string) $captures[ $first ] . $digits[1]
                            : $m[0];
                    }
                } else {
                    $digits = $m[1];
                }

                $index = (int) $digits;

                return array_key_exists($index, $captures) ? (string) $captures[ $index ] : $m[0];
            },
            $target,
        );

        return $result ?? $target;
    }

    /** Whether regex redirects are available. */
    public static function isAvailable(): bool
    {
        return function_exists('preg_match');
    }

    /**
     * Return a cached validation result.
     *
     * @return true|\WP_Error
     */
    private static function getValidation(string $pattern)
    {
        $key = hash('sha256', $pattern);

        if (!array_key_exists($key, self::$validation_cache)) {
            self::$validation_cache[$key] = self::validate($pattern);
        }

        return self::$validation_cache[$key];
    }

    /**
     * Compile a raw pattern with bounded PCRE resource limits.
     *
     * The chosen delimiter is escaped only when it is not already escaped.
     */
    private static function compile(string $pattern, bool $case_insensitive): string
    {
        $delimiter = '~';
        $escaped   = '';
        $slashes   = 0;
        $length    = strlen($pattern);

        for ($i = 0; $i < $length; ++$i) {
            $char = $pattern[$i];

            if ($char === $delimiter && ($slashes % 2) === 0) {
                $escaped .= '\\';
            }

            $escaped .= $char;
            $slashes = $char === '\\' ? $slashes + 1 : 0;
        }

        return $delimiter
            . '(*LIMIT_MATCH=' . self::PCRE_MATCH_LIMIT . ')'
            . '(*LIMIT_DEPTH=' . self::PCRE_DEPTH_LIMIT . ')'
            . $escaped
            . $delimiter
            . ($case_insensitive ? 'i' : '');
    }

    /**
     * Conservative detection of nested or ambiguous quantified groups.
     *
     * This supplements (but does not replace) the PCRE runtime limits.
     */
    private static function isDangerous(string $pattern): bool
    {
        // A quantified group containing another quantifier can backtrack
        // exponentially, e.g. (a+)+, (.*)* or (a{1,})+.
        if (preg_match('/\((?:\?:)?([^()]*)\)(?:[+*]|\{\d+(?:,\d*)?\})/', $pattern, $group)) {
            $has_inner_quantifier = preg_match('/[+*]|\{\d+(?:,\d*)?\}/', $group[1]) === 1;
            $has_alternatives = strpos($group[1], '|') !== false;

            if ($has_inner_quantifier && (!$has_alternatives || self::hasOverlappingAlternatives($group[1]))) {
                return true;
            }

            // Repeated groups with overlapping alternatives can have many
            // equivalent paths, e.g. (a|aa)+ or (foo|foobar)*.
            if (self::hasOverlappingAlternatives($group[1])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Detect alternatives with a common literal prefix inside a repeated group.
     */
    private static function hasOverlappingAlternatives(string $group): bool
    {
        $alternatives = explode('|', $group);
        $count = count($alternatives);

        if ($count < 2) {
            return false;
        }

        for ($i = 0; $i < $count; ++$i) {
            $left = $alternatives[$i];

            for ($j = $i + 1; $j < $count; ++$j) {
                $right   = $alternatives[$j];
                $shorter = strlen($left) <= strlen($right) ? $left : $right;
                $longer  = strlen($left) > strlen($right) ? $left : $right;

                if ($shorter === '' || str_starts_with($longer, $shorter)) {
                    return true;
                }

                // Same initial literal can still force backtracking even when
                // neither complete alternative is a prefix of the other.
                if ($left !== '' && $right !== '' && $left[0] === $right[0]
                    && !in_array($left[0], ['\\', '^', '$', '[', '(', '.', '?', '*', '+', '{'], true)
                ) {
                    return true;
                }
            }
        }

        return false;
    }

    /** Report a broken stored rule once per pattern per request. */
    private static function reportFailure(string $pattern, string $code): void
    {
        $key = hash('sha256', $pattern);

        if (isset(self::$reported_patterns[$key])) {
            return;
        }

        self::$reported_patterns[$key] = true;

        try {
            if (function_exists('\SEOPulse\seopulse_get_service')) {
                $logger = \SEOPulse\seopulse_get_service('Logger');
                if (is_object($logger) && method_exists($logger, 'warning')) {
                    $logger->warning(
                        __('An invalid or unsafe regex redirect rule was skipped.', 'seopulse'),
                        [
                            'code'         => $code,
                            'pattern_hash' => $key,
                        ],
                    );
                }
            }
        } catch (\Throwable $exception) {
            // Diagnostics must never interrupt frontend redirect processing.
        }

        do_action('seopulse_regex_redirect_skipped', $code, $key);
    }
}
