<?php

declare(strict_types=1);

namespace SEOPulse\Core\Csv;

defined('ABSPATH') || exit;

/**
 * Neutralises CSV/formula injection (OWASP "CSV Injection") in exported cells.
 *
 * Spreadsheet applications evaluate cells that start with = + - @ (or a TAB / CR) as formulas.
 * Several exported columns hold attacker-controllable data (404 URL, referrer, user agent,
 * log messages), so every text cell is prefixed with an apostrophe when it could be
 * interpreted as a formula. Plain numbers (including negatives) are left untouched.
 *
 * @since 1.9.5
 */
final class CsvEscaper
{
    /** Characters that make a spreadsheet treat a cell as a formula. */
    private const TRIGGERS = ['=', '+', '-', '@', "\t", "\r", "\n"];

    /**
     * Returns a cell value that is safe to write to a CSV file.
     *
     * @param mixed $value Raw cell value.
     */
    public static function cell(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        $text = (string) $value;

        if ($text === '' || preg_match('/^-?\d+(?:\.\d+)?$/', $text) === 1) {
            return $text;
        }

        // Leading whitespace is ignored by some spreadsheet apps before the trigger test.
        $first = ltrim($text, ' ')[0] ?? '';

        if (in_array($first, self::TRIGGERS, true)) {
            return "'" . $text;
        }

        return $text;
    }

    /**
     * Escapes every cell of a row.
     *
     * @param array<array-key, mixed> $row Raw row.
     * @return array<array-key, string>
     */
    public static function row(array $row): array
    {
        return array_map(static fn ($value): string => self::cell($value), $row);
    }
}
