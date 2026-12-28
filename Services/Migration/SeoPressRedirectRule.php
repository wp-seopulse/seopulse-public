<?php

/**
 * A SEOPress redirection-manager entry, turned into a SEOPulse redirection rule.
 *
 * SEOPress keeps the rules of its redirection manager as posts of the `seopress_404` type: the
 * title is the old address, the meta hold the target (`_seopress_redirections_value`), the code
 * (`_seopress_redirections_type`) and whether it is on (`_seopress_redirections_enabled`).
 * SEOPress applies such a rule when the LAST segment of the requested path equals the title.
 *
 * Pure: no WordPress call, so the conversion can be tested. What SEOPulse cannot express is
 * reported, not guessed.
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
 * Converts one SEOPress manager entry.
 */
final class SeoPressRedirectRule
{
    public const SKIP_NO_SOURCE = 'no_source';
    public const SKIP_NO_TARGET = 'no_target';
    public const SKIP_REGEX = 'regex';
    public const SKIP_LOGGED_STATUS = 'logged_status';

    /** Codes SEOPress offers; 410 and 451 have no destination. */
    private const CODES = [301, 302, 307, 410, 451];

    /**
     * @param string $title         Post title: the old address.
     * @param string $enabled       `_seopress_redirections_enabled` ("yes" when on).
     * @param string $type          `_seopress_redirections_type`.
     * @param string $value         `_seopress_redirections_value`: where to send visitors.
     * @param string $regex         `_seopress_redirections_enabled_regex` (truthy when the title is a regex).
     * @param string $logged_status `_seopress_redirections_logged_status` ("both" or empty: everybody).
     * @return array{rule: array<string, mixed>|null, skipped: string}
     */
    public static function from(
        string $title,
        string $enabled,
        string $type,
        string $value,
        string $regex,
        string $logged_status,
    ): array {
        $title = trim($title);

        if ('' === trim($title, '/')) {
            return ['rule' => null, 'skipped' => self::SKIP_NO_SOURCE];
        }

        // SEOPulse cannot tell a logged-in visitor from a logged-out one.
        if (!in_array($logged_status, ['', 'both'], true)) {
            return ['rule' => null, 'skipped' => self::SKIP_LOGGED_STATUS];
        }

        // How SEOPress reads the title as a pattern is not something to guess: left for the person.
        if (!in_array(strtolower(trim($regex)), ['', '0', 'no', 'false'], true)) {
            return ['rule' => null, 'skipped' => self::SKIP_REGEX];
        }

        $code = in_array((int) $type, self::CODES, true) ? (int) $type : 301;
        $maintenance = in_array($code, [410, 451], true) ? $code : null;
        $target = $maintenance !== null ? '' : self::target($value);

        if ($maintenance === null && '' === $target) {
            return ['rule' => null, 'skipped' => self::SKIP_NO_TARGET];
        }

        [$source, $match_type] = self::source($title);

        return [
            'rule' => [
                'source_url' => $source,
                'target_url' => $target,
                'redirect_type' => $maintenance !== null ? 301 : $code,
                'maintenance_code' => $maintenance,
                'match_type' => $match_type,
                'regex' => 'regex' === $match_type ? 1 : 0,
                'ignore_case' => 1,
                'group_name' => 'SEOPress',
                'category' => 'SEOPress',
                'status' => 'yes' === $enabled ? 'active' : 'inactive',
            ],
            'skipped' => '',
        ];
    }

    /**
     * Warnings for the entries that were not imported.
     *
     * @param array<string, int> $skipped Count per reason.
     * @return list<string>
     */
    public static function warnings(array $skipped): array
    {
        $out = [];

        foreach ($skipped as $reason => $count) {
            if ($count < 1) {
                continue;
            }

            switch ($reason) {
                case self::SKIP_REGEX:
                    /* translators: %d: number of redirections */
                    $text = _n(
                        '%d SEOPress redirection uses a pattern (regular expression) and was not imported: recreate it in Redirections.',
                        '%d SEOPress redirections use a pattern (regular expression) and were not imported: recreate them in Redirections.',
                        $count,
                        'seopulse',
                    );
                    break;
                case self::SKIP_LOGGED_STATUS:
                    /* translators: %d: number of redirections */
                    $text = _n(
                        '%d SEOPress redirection applies only to logged-in or only to logged-out visitors, which SEOPulse cannot tell apart: not imported.',
                        '%d SEOPress redirections apply only to logged-in or only to logged-out visitors, which SEOPulse cannot tell apart: not imported.',
                        $count,
                        'seopulse',
                    );
                    break;
                case self::SKIP_NO_TARGET:
                    /* translators: %d: number of redirections */
                    $text = _n(
                        '%d SEOPress redirection has no valid destination and was not imported.',
                        '%d SEOPress redirections have no valid destination and were not imported.',
                        $count,
                        'seopulse',
                    );
                    break;
                case self::SKIP_NO_SOURCE:
                    /* translators: %d: number of redirections */
                    $text = _n(
                        '%d SEOPress redirection has no address to redirect from and was not imported.',
                        '%d SEOPress redirections have no address to redirect from and were not imported.',
                        $count,
                        'seopulse',
                    );
                    break;
                case 'exists':
                    /* translators: %d: number of redirections */
                    $text = _n(
                        '%d SEOPress redirection was not imported: a SEOPulse redirection already uses that address.',
                        '%d SEOPress redirections were not imported: a SEOPulse redirection already uses that address.',
                        $count,
                        'seopulse',
                    );
                    break;
                case 'invalid':
                    /* translators: %d: number of redirections */
                    $text = _n(
                        '%d SEOPress redirection was refused by the Redirections module and was not imported.',
                        '%d SEOPress redirections were refused by the Redirections module and were not imported.',
                        $count,
                        'seopulse',
                    );
                    break;
                case 'unavailable':
                    /* translators: %d: number of redirections */
                    $text = _n(
                        '%d SEOPress redirection was not imported: the Redirections table is not available. Activate the Redirections module and import again.',
                        '%d SEOPress redirections were not imported: the Redirections table is not available. Activate the Redirections module and import again.',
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

    /**
     * The address to match, and how.
     *
     * A title with a slash inside is a path ("/blog/old"): an exact rule. A single word is what
     * SEOPress compares with the last segment of the request, so the rule matches that segment
     * wherever it is, with or without a trailing slash.
     *
     * @return array{0: string, 1: string} Source and match type.
     */
    public static function source(string $title): array
    {
        $trimmed = trim($title, " \t\n\r\0\x0B/");

        if (str_contains($trimmed, '/')) {
            return ['/' . $trimmed, 'exact'];
        }

        return ['(?:^|/)' . preg_quote($trimmed, '#') . '/?$', 'regex'];
    }

    /**
     * Where visitors go: a full web address, or a path from the site root. "new-page" is a path.
     */
    public static function target(string $value): string
    {
        $value = trim($value);

        if ('' === $value) {
            return '';
        }

        if (preg_match('#^https?://#i', $value)) {
            return $value;
        }

        if (preg_match('#^[a-z][a-z0-9+.-]*:#i', $value) || str_starts_with($value, '//')) {
            return ''; // javascript:, mailto:, protocol-relative: not a redirection target.
        }

        return '/' . ltrim($value, '/');
    }
}
