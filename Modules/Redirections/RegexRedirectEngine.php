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
    private const PCRE_MATCH_LIMIT = 100000;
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

        $compiled = self::compile($pattern, true);
        // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
        $result = @preg_match($compiled, '');

        if ($result === false) {
            return new \WP_Error(
                'regex_invalid',
                __('The regex pattern is invalid. Please check the syntax.', 'seopulse'),
            );
        }

        if (self::backtracksBadly($compiled, $pattern)) {
            return new \WP_Error(
                'regex_dangerous',
                __('This regex pattern could cause excessive processing and has been rejected.', 'seopulse'),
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
     * Runs the pattern on a few hostile subjects and rejects it when PCRE gives up.
     *
     * Reading the pattern for "dangerous" shapes misses some (a+ nested twice) and rejects safe
     * ones (a repeated group of path segments). Running it with the same resource limits as a real
     * request tells what actually happens: a pattern that cannot finish a 130 character subject
     * within the match limit would also fail on a visitor's URL.
     *
     * @param string $compiled Pattern compiled by compile() (limits included).
     * @param string $pattern  Raw pattern, to borrow the letters it requires (a nested group followed
     *                         by a required literal only backtracks on a subject that contains it).
     */
    private static function backtracksBadly(string $compiled, string $pattern): bool
    {
        $subjects = [
            '/' . str_repeat('a', 64) . '!',
            '/' . str_repeat('a/', 32) . '!',
            '/' . str_repeat('1-', 40) . '!',
            '/' . str_repeat('a ', 32) . '!',
        ];

        $bare = preg_replace('/\\\\./', '', $pattern) ?? $pattern;

        if (preg_match_all('/[a-z]/i', $bare, $found) > 0) {
            $letters = implode('', array_slice(array_values(array_unique($found[0])), 0, 8));

            foreach (str_split(substr($letters, 0, 3)) as $letter) {
                $subjects[] = '/' . str_repeat($letter, 30) . $letters . '!';
            }
        }

        foreach ($subjects as $subject) {
            // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
            @preg_match($compiled, $subject);

            if (in_array(preg_last_error(), [PREG_BACKTRACK_LIMIT_ERROR, PREG_RECURSION_LIMIT_ERROR, PREG_JIT_STACKLIMIT_ERROR], true)) {
                return true;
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
