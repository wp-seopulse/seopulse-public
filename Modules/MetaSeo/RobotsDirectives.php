<?php

/**
 * Reads, checks and writes the robots directives of a post.
 *
 * The per-post value is a comma-separated string ("noindex,follow,nosnippet"). It used to be one of four
 * combinations; it now carries any of the directives below. Every writer goes through normalize(), so
 * the stored value is always a clean list: index or noindex, follow or nofollow, then the other directives.
 *
 * @package SEOPulse\Modules\MetaSeo
 * @since   2.0.0
 */

declare(strict_types=1);

namespace SEOPulse\Modules\MetaSeo;

if (!defined('ABSPATH')) {
    exit;
}

final class RobotsDirectives
{
    /** The switches the editor offers (the other directives are kept as they are). */
    public const MANAGED = ['noindex', 'nofollow', 'noimageindex', 'nosnippet'];

    /** Directives without a value that are kept when they are already stored. */
    private const SIMPLE = ['noarchive', 'notranslate'];

    /** Directives with a value that are kept when they are already stored. */
    private const VALUED = [
        '/^max-snippet:-?\d+$/',
        '/^max-video-preview:-?\d+$/',
        '/^max-image-preview:(?:none|standard|large)$/',
    ];

    /**
     * Cleans a robots value: lower case, known directives only, no duplicates, no contradiction.
     *
     * "noindex" wins over "index", "nofollow" over "follow", "none" means noindex + nofollow.
     * An empty result means "no choice made here": the template of the post type applies.
     *
     * @param string $value Raw value (any separator between comma and space).
     * @return string Normalized value, or '' when nothing valid was given.
     */
    public static function normalize(string $value): string
    {
        $noindex = false;
        $nofollow = false;
        $seen = false;
        $managed = [];
        $extras = [];

        foreach (self::tokens($value) as $token) {
            switch ($token) {
                case 'index':
                case 'follow':
                case 'all':
                    $seen = true;
                    break;
                case 'noindex':
                    $noindex = true;
                    $seen = true;
                    break;
                case 'nofollow':
                    $nofollow = true;
                    $seen = true;
                    break;
                case 'none':
                    $noindex = true;
                    $nofollow = true;
                    $seen = true;
                    break;
                case 'noimageindex':
                case 'nosnippet':
                    $managed[ $token ] = true;
                    $seen = true;
                    break;
                default:
                    if (self::isKnownExtra($token)) {
                        $extras[ $token ] = true;
                        $seen = true;
                    }
            }
        }

        if (!$seen) {
            return '';
        }

        return self::compose($noindex, $nofollow, array_keys($managed), array_keys($extras));
    }

    /**
     * Builds the stored value.
     *
     * @param bool $noindex Hide the page from search results.
     * @param bool $nofollow Do not follow its links.
     * @param list<string> $flags Among 'noimageindex' and 'nosnippet'.
     * @param list<string> $extras Other kept directives (noarchive, max-snippet:-1...).
     */
    public static function compose(bool $noindex, bool $nofollow, array $flags = [], array $extras = []): string
    {
        $parts = [$noindex ? 'noindex' : 'index', $nofollow ? 'nofollow' : 'follow'];

        foreach (['noimageindex', 'nosnippet'] as $flag) {
            if (in_array($flag, $flags, true)) {
                $parts[] = $flag;
            }
        }

        foreach ($extras as $extra) {
            if (self::isKnownExtra($extra) && !in_array($extra, $parts, true)) {
                $parts[] = $extra;
            }
        }

        return implode(',', $parts);
    }

    /**
     * The state of the four switches for a stored value.
     *
     * @return array{noindex:bool,nofollow:bool,noimageindex:bool,nosnippet:bool}
     */
    public static function switches(string $value): array
    {
        $tokens = self::tokens($value);

        return [
            'noindex'      => in_array('noindex', $tokens, true) || in_array('none', $tokens, true),
            'nofollow'     => in_array('nofollow', $tokens, true) || in_array('none', $tokens, true),
            'noimageindex' => in_array('noimageindex', $tokens, true),
            'nosnippet'    => in_array('nosnippet', $tokens, true),
        ];
    }

    /**
     * The stored directives the switches do not handle (noarchive, max-snippet:-1...), kept on every save.
     *
     * @return list<string>
     */
    public static function extras(string $value): array
    {
        return array_values(array_filter(self::tokens($value), [self::class, 'isKnownExtra']));
    }

    /**
     * Applies the four switches to a stored value and keeps its other directives.
     *
     * @param string $current Stored value ('' when none).
     * @param array{noindex?:bool,nofollow?:bool,noimageindex?:bool,nosnippet?:bool} $switches New state.
     * @return string The value to store, or '' when the switches are all off and nothing else is stored
     *                (the post then follows its template instead of repeating "index,follow").
     */
    public static function apply(string $current, array $switches): string
    {
        $flags = array_keys(array_filter([
            'noimageindex' => !empty($switches['noimageindex']),
            'nosnippet'    => !empty($switches['nosnippet']),
        ]));
        $extras = self::extras($current);

        $noindex  = !empty($switches['noindex']);
        $nofollow = !empty($switches['nofollow']);

        if (!$noindex && !$nofollow && [] === $flags && [] === $extras && '' === self::normalize($current)) {
            return '';
        }

        return self::compose($noindex, $nofollow, $flags, $extras);
    }

    /** @return list<string> */
    private static function tokens(string $value): array
    {
        $value = strtolower(trim($value));

        if ('' === $value) {
            return [];
        }

        return array_values(array_unique(preg_split('/[\s,]+/', $value, -1, PREG_SPLIT_NO_EMPTY) ?: []));
    }

    private static function isKnownExtra(string $token): bool
    {
        if (in_array($token, self::SIMPLE, true)) {
            return true;
        }

        foreach (self::VALUED as $pattern) {
            if (1 === preg_match($pattern, $token)) {
                return true;
            }
        }

        return false;
    }
}
