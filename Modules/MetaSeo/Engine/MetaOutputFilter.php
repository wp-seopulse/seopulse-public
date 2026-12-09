<?php

/**
 * Applies the `seopulse_meta_output` filter and validates what comes back.
 *
 * MetaOutput stays immutable: the filter receives its array form, and the result
 * is rebuilt into a new MetaOutput, field by field. A value that is missing, not a
 * string, or invalid for its field keeps the value SEOPulse resolved.
 *
 * @package SEOPulse\Modules\MetaSeo\Engine
 * @since 1.9.5
 */

declare(strict_types=1);

namespace SEOPulse\Modules\MetaSeo\Engine;

if (!defined('ABSPATH')) {
    exit;
}

final class MetaOutputFilter
{
    /** Longest value accepted for a text field. */
    public const MAX_TEXT = 2000;

    /** Longest value accepted for a URL field. */
    public const MAX_URL = 2048;

    /** @var list<string> */
    private const URL_FIELDS = ['og_image', 'twitter_image', 'canonical'];

    /** @var list<string> */
    private const TOKEN_FIELDS = ['og_type', 'twitter_card'];

    /**
     * Runs the filter over a resolved output.
     *
     * Filter `seopulse_meta_output`:
     *   (array<string,string> $data, ContextBag $context, MetaOutput $original) => array<string,string>
     * Keys are those of MetaOutput::toArray(). Unknown keys are ignored.
     */
    public static function apply(MetaOutput $output, ContextBag $context): MetaOutput
    {
        $data = $output->toArray();

        /**
         * Filters the final meta values, in HTML, REST and headless output alike.
         *
         * @param array<string,string> $data     Resolved values (see MetaOutput::toArray()).
         * @param ContextBag           $context  The context they were resolved for.
         * @param MetaOutput           $original The unfiltered output.
         */
        $filtered = apply_filters('seopulse_meta_output', $data, $context, $output);

        if (!is_array($filtered) || $filtered === $data) {
            return $output;
        }

        return self::rebuild($data, $filtered);
    }

    /**
     * @param array<string,string> $base
     * @param array<mixed>         $incoming
     */
    public static function rebuild(array $base, array $incoming): MetaOutput
    {
        $clean = $base;

        foreach ($base as $field => $current) {
            if (!array_key_exists($field, $incoming) || !is_string($incoming[ $field ])) {
                continue;
            }

            $value = self::clean($field, $incoming[ $field ]);

            if (null !== $value) {
                $clean[ $field ] = $value;
            }
        }

        return new MetaOutput(
            title:              $clean['title'],
            description:        $clean['description'],
            ogTitle:            $clean['og_title'],
            ogDescription:      $clean['og_description'],
            ogImage:            $clean['og_image'],
            ogType:             $clean['og_type'],
            twitterTitle:       $clean['twitter_title'],
            twitterDescription: $clean['twitter_description'],
            twitterImage:       $clean['twitter_image'],
            twitterCard:        $clean['twitter_card'],
            canonical:          $clean['canonical'],
            robots:             $clean['robots'],
        );
    }

    /**
     * @return string|null The sanitised value, or null to keep the resolved one.
     */
    private static function clean(string $field, string $value): ?string
    {
        if ('' === $value) {
            return ''; // An empty value is a deliberate way to drop a tag.
        }

        if (in_array($field, self::URL_FIELDS, true)) {
            if (strlen($value) > self::MAX_URL) {
                return null;
            }

            $url = esc_url_raw($value);

            return '' === $url ? null : $url;
        }

        if ('robots' === $field) {
            $robots = strtolower(trim($value));

            return 1 === preg_match('/^[a-z0-9:,\- ]+$/', $robots) && strlen($robots) <= 255 ? $robots : null;
        }

        if (in_array($field, self::TOKEN_FIELDS, true)) {
            return 1 === preg_match('/^[a-z0-9._:\-]{1,64}$/', $value) ? $value : null;
        }

        $text = trim((string) preg_replace('/\s+/u', ' ', wp_strip_all_tags($value)));

        return strlen($text) <= self::MAX_TEXT ? $text : null;
    }
}
