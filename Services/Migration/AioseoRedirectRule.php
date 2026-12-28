<?php

/**
 * A row of AIOSEO's `aioseo_redirects` table, turned into SEOPulse redirection rules.
 *
 * Columns read (from the table definition): source_url, target_url, type, regex, ignore_slash,
 * ignore_case, enabled, custom_rules. Pure: no WordPress call, so it can be tested.
 *
 * What SEOPulse cannot express is reported and left out, not guessed: rules with custom
 * conditions (`custom_rules`). The `query_param` column is not read: its values are not
 * documented in the table definition, so no behaviour is inferred from it.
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
 * Converts one AIOSEO redirection.
 */
final class AioseoRedirectRule
{
    public const SKIP_NO_SOURCE = 'no_source';
    public const SKIP_NO_TARGET = 'no_target';
    public const SKIP_CUSTOM_RULES = 'custom_rules';

    /** Codes with a destination, and codes without. */
    private const REDIRECT_CODES = [301, 302, 303, 307, 308];
    private const MAINTENANCE_CODES = [410, 451];

    /**
     * @param array<string, mixed> $row A row of the table.
     * @return array{rules: list<array<string, mixed>>, skipped: string}
     */
    public static function from(array $row): array
    {
        $path = self::path((string) ($row['source_url'] ?? ''));

        if ('' === $path) {
            return ['rules' => [], 'skipped' => self::SKIP_NO_SOURCE];
        }

        if (self::hasCustomRules($row['custom_rules'] ?? null)) {
            return ['rules' => [], 'skipped' => self::SKIP_CUSTOM_RULES];
        }

        $type = (int) ($row['type'] ?? 301);
        $maintenance = in_array($type, self::MAINTENANCE_CODES, true) ? $type : null;
        $target = null === $maintenance ? SeoPressRedirectRule::target((string) ($row['target_url'] ?? '')) : '';

        if (null === $maintenance && '' === $target) {
            return ['rules' => [], 'skipped' => self::SKIP_NO_TARGET];
        }

        $is_regex = !empty($row['regex']);
        $sources = [$path];

        // SEOPulse's exact rules are strict about the trailing slash; AIOSEO's default is to ignore it.
        // Two exact rules keep the indexed lookup, which a pattern would not.
        if (!$is_regex && !empty($row['ignore_slash']) && '/' !== $path) {
            $sources = [rtrim($path, '/'), rtrim($path, '/') . '/'];
        }

        $rules = [];

        foreach ($sources as $source) {
            $rules[] = [
                'source_url' => $source,
                'target_url' => $target,
                'redirect_type' =>
                    null !== $maintenance ? 301 : (in_array($type, self::REDIRECT_CODES, true) ? $type : 301),
                'maintenance_code' => $maintenance,
                'match_type' => $is_regex ? 'regex' : 'exact',
                'regex' => $is_regex ? 1 : 0,
                'ignore_case' => array_key_exists('ignore_case', $row) ? (empty($row['ignore_case']) ? 0 : 1) : 1,
                'group_name' => 'AIOSEO',
                'category' => 'AIOSEO',
                'status' => !empty($row['enabled']) ? 'active' : 'inactive',
            ];
        }

        return ['rules' => $rules, 'skipped' => ''];
    }

    /**
     * The address of the rule as a path from the site root; a regex is kept as it is.
     */
    public static function path(string $source): string
    {
        $source = trim($source);

        if ('' === $source) {
            return '';
        }

        if (preg_match('#^https?://#i', $source)) {
            $parts = parse_url($source);
            $source = (string) ($parts['path'] ?? '/');
            if (isset($parts['query']) && '' !== $parts['query']) {
                $source .= '?' . $parts['query'];
            }
        }

        return '' === trim($source, '/') && '/' !== $source ? '' : '/' . ltrim($source, '/');
    }

    /**
     * Whether the column holds conditions: empty, "null", "[]" or "{}" mean none.
     *
     * @param mixed $value
     */
    public static function hasCustomRules($value): bool
    {
        if (!is_string($value)) {
            return !empty($value);
        }

        return !in_array(trim($value), ['', 'null', '[]', '{}', '""'], true);
    }

    /**
     * Warnings for the rows that were not imported.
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
                case self::SKIP_CUSTOM_RULES:
                    /* translators: %d: number of redirections */
                    $text = _n(
                        '%d All in One SEO redirection has custom conditions (login status, role, etc.) that SEOPulse does not have: not imported.',
                        '%d All in One SEO redirections have custom conditions (login status, role, etc.) that SEOPulse does not have: not imported.',
                        $count,
                        'seopulse',
                    );
                    break;
                case self::SKIP_NO_TARGET:
                    /* translators: %d: number of redirections */
                    $text = _n(
                        '%d All in One SEO redirection has no valid destination and was not imported.',
                        '%d All in One SEO redirections have no valid destination and were not imported.',
                        $count,
                        'seopulse',
                    );
                    break;
                case self::SKIP_NO_SOURCE:
                    /* translators: %d: number of redirections */
                    $text = _n(
                        '%d All in One SEO redirection has no address to redirect from and was not imported.',
                        '%d All in One SEO redirections have no address to redirect from and were not imported.',
                        $count,
                        'seopulse',
                    );
                    break;
                case 'exists':
                    /* translators: %d: number of redirections */
                    $text = _n(
                        '%d All in One SEO redirection was not imported: a SEOPulse redirection already uses that address.',
                        '%d All in One SEO redirections were not imported: a SEOPulse redirection already uses that address.',
                        $count,
                        'seopulse',
                    );
                    break;
                case 'invalid':
                    /* translators: %d: number of redirections */
                    $text = _n(
                        '%d All in One SEO redirection was refused by the Redirections module (for example an invalid pattern) and was not imported.',
                        '%d All in One SEO redirections were refused by the Redirections module (for example an invalid pattern) and were not imported.',
                        $count,
                        'seopulse',
                    );
                    break;
                case 'unavailable':
                    /* translators: %d: number of redirections */
                    $text = _n(
                        '%d All in One SEO redirection was not imported: the Redirections table is not available. Activate the Redirections module and import again.',
                        '%d All in One SEO redirections were not imported: the Redirections table is not available. Activate the Redirections module and import again.',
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
