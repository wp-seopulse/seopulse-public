<?php

/**
 * A redirection of Yoast SEO Premium, turned into SEOPulse redirection rules.
 *
 * Yoast keeps every redirection as a row `origin / url / type / format` of the option
 * `wpseo-premium-redirects-base`. For a "plain" row the origin is stored without its leading and
 * trailing slashes (`blog/old`) and Yoast ignores the trailing slash when it compares; a "regex"
 * row holds the pattern as typed.
 *
 * Pure: no WordPress call, so it can be tested.
 *
 * Regex rows are imported SWITCHED OFF and reported: how Yoast presents the address to the pattern
 * (with or without the leading slash) is not visible in the files this import is based on, and a
 * pattern written for one form can silently never match the other. The person checks them, then
 * switches them on.
 *
 * @package SEOPulse\Services\Migration
 * @since 2.1.0
 */

declare(strict_types=1);

namespace SEOPulse\Services\Migration;

if (!defined('ABSPATH')) {
    exit();
}

/**
 * Converts one Yoast redirection.
 */
final class YoastRedirectRule
{
    public const SKIP_NO_SOURCE = 'no_source';
    public const SKIP_NO_TARGET = 'no_target';
    public const SKIP_OTHER_HOST = 'other_host';
    public const SKIP_INVALID = 'invalid_chars';
    public const REVIEW_REGEX = 'regex_review';

    /** Types Yoast offers: 301, 302, 307, and 410 / 451 without a destination. */
    private const REDIRECT_CODES = [301, 302, 307];
    private const MAINTENANCE_CODES = [410, 451];

    /**
     * @param array<string, mixed> $row       A row of the option.
     * @param string               $home_host Host of the site, to tell its own addresses from others.
     * @return array{rules: list<array<string, mixed>>, skipped: string, review: string}
     */
    public static function from(array $row, string $home_host = ''): array
    {
        $origin = (string) ($row['origin'] ?? '');
        $url = (string) ($row['url'] ?? '');
        $none = static fn(string $why): array => ['rules' => [], 'skipped' => $why, 'review' => ''];

        // Yoast itself drops such rows when it saves; they would corrupt a rule here too.
        if (preg_match('/[\x00-\x1F\x7F]/', $origin . $url)) {
            return $none(self::SKIP_INVALID);
        }

        $is_regex = 'regex' === ($row['format'] ?? 'plain');
        $type = (int) ($row['type'] ?? 301);
        $gone = in_array($type, self::MAINTENANCE_CODES, true) ? $type : null;
        $target = null === $gone ? SeoPressRedirectRule::target($url) : '';

        if (null === $gone && '' === $target) {
            return $none(self::SKIP_NO_TARGET);
        }

        if ($is_regex) {
            $sources = [trim($origin)];

            if ('' === $sources[0]) {
                return $none(self::SKIP_NO_SOURCE);
            }
        } else {
            $path = self::path($origin, $home_host);

            if (null === $path) {
                return $none(self::SKIP_OTHER_HOST);
            }

            if ('' === $path) {
                return $none(self::SKIP_NO_SOURCE);
            }

            // Yoast ignores the trailing slash; SEOPulse's exact lookup does not, and stays indexed
            // with two exact rules, which a pattern would not.
            $sources =
                '/' === $path || str_contains($path, '?') ? [$path] : [rtrim($path, '/'), rtrim($path, '/') . '/'];
        }

        $rules = [];

        foreach ($sources as $source) {
            $rules[] = [
                'source_url' => $source,
                'target_url' => $target,
                'redirect_type' => null !== $gone ? 301 : (in_array($type, self::REDIRECT_CODES, true) ? $type : 301),
                'maintenance_code' => $gone,
                'match_type' => $is_regex ? 'regex' : 'exact',
                'regex' => $is_regex ? 1 : 0,
                'group_name' => 'Yoast',
                'category' => 'Yoast',
                'status' => $is_regex ? 'inactive' : 'active',
            ];
        }

        return ['rules' => $rules, 'skipped' => '', 'review' => $is_regex ? self::REVIEW_REGEX : ''];
    }

    /**
     * The address of a plain rule as a path from the site root.
     *
     * @return string|null Null for an address on another host; empty when there is none.
     */
    public static function path(string $origin, string $home_host): ?string
    {
        $origin = trim($origin);

        if ('' === $origin) {
            return '';
        }

        if (preg_match('#^[a-z][a-z0-9+.-]*://#i', $origin)) {
            $parts = parse_url($origin);
            $host = strtolower((string) ($parts['host'] ?? ''));

            if ('' === $home_host || $host !== strtolower($home_host)) {
                return null;
            }

            $origin = (string) ($parts['path'] ?? '/');

            if (!empty($parts['query'])) {
                $origin .= '?' . $parts['query'];
            }
        }

        return '/' . ltrim($origin, '/');
    }

    /**
     * Warnings for the rows that were not imported or need a look.
     *
     * @param array<string, int> $counts Count per reason.
     * @return list<string>
     */
    public static function warnings(array $counts): array
    {
        $out = [];

        foreach ($counts as $reason => $count) {
            if ($count < 1) {
                continue;
            }

            switch ($reason) {
                case self::REVIEW_REGEX:
                    /* translators: %d: number of redirections */
                    $text = _n(
                        '%d Yoast regular-expression redirection was imported switched off: check it in Redirections, then switch it on.',
                        '%d Yoast regular-expression redirections were imported switched off: check them in Redirections, then switch them on.',
                        $count,
                        'seopulse',
                    );
                    break;
                case self::SKIP_OTHER_HOST:
                    /* translators: %d: number of redirections */
                    $text = _n(
                        '%d Yoast redirection starts from an address on another domain and was not imported.',
                        '%d Yoast redirections start from an address on another domain and were not imported.',
                        $count,
                        'seopulse',
                    );
                    break;
                case self::SKIP_INVALID:
                    /* translators: %d: number of redirections */
                    $text = _n(
                        '%d Yoast redirection contains line breaks or control characters and was not imported.',
                        '%d Yoast redirections contain line breaks or control characters and were not imported.',
                        $count,
                        'seopulse',
                    );
                    break;
                case self::SKIP_NO_TARGET:
                    /* translators: %d: number of redirections */
                    $text = _n(
                        '%d Yoast redirection has no valid destination and was not imported.',
                        '%d Yoast redirections have no valid destination and were not imported.',
                        $count,
                        'seopulse',
                    );
                    break;
                case self::SKIP_NO_SOURCE:
                    /* translators: %d: number of redirections */
                    $text = _n(
                        '%d Yoast redirection has no address to redirect from and was not imported.',
                        '%d Yoast redirections have no address to redirect from and were not imported.',
                        $count,
                        'seopulse',
                    );
                    break;
                case 'exists':
                    /* translators: %d: number of redirections */
                    $text = _n(
                        '%d Yoast redirection was not imported: a SEOPulse redirection already uses that address.',
                        '%d Yoast redirections were not imported: a SEOPulse redirection already uses that address.',
                        $count,
                        'seopulse',
                    );
                    break;
                case 'invalid':
                    /* translators: %d: number of redirections */
                    $text = _n(
                        '%d Yoast redirection was refused by the Redirections module (for example an invalid pattern) and was not imported.',
                        '%d Yoast redirections were refused by the Redirections module (for example an invalid pattern) and were not imported.',
                        $count,
                        'seopulse',
                    );
                    break;
                case 'unavailable':
                    /* translators: %d: number of redirections */
                    $text = _n(
                        '%d Yoast redirection was not imported: the Redirections table is not available. Activate the Redirections module and import again.',
                        '%d Yoast redirections were not imported: the Redirections table is not available. Activate the Redirections module and import again.',
                        $count,
                        'seopulse',
                    );
                    break;
                default:
                    continue 2;
            }

            $out[] = sprintf($text, $count);
        }

        return $out;
    }
}
