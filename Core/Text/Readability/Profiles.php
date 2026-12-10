<?php

/**
 * The readability profiles in force: French, English, Spanish, German and Italian, plus the ones
 * added with the `seopulse_readability_profiles` filter.
 *
 * A language without a profile has no readability test: the tests are skipped and left out of the
 * score, instead of applying the rules of another language and giving advice that would be wrong.
 *
 * @package SEOPulse\Core\Text\Readability
 * @since   1.9.5
 */

declare(strict_types=1);

namespace SEOPulse\Core\Text\Readability;

if (!defined('ABSPATH')) {
    exit;
}

final class Profiles
{
    /** Languages shipped with the plugin. */
    public const BUILT_IN = ['fr', 'en', 'es', 'de', 'it'];

    /** @var array<string, Profile>|null */
    private static ?array $profiles = null;

    /**
     * The profile of a language, or null when readability is not available for it.
     *
     * @param string $language Two-letter code; "fr_FR" and "fr-FR" are read as "fr".
     */
    public static function get(string $language): ?Profile
    {
        return self::all()[ self::normalize($language) ] ?? null;
    }

    /**
     * @return array<string, Profile> By language code.
     */
    public static function all(): array
    {
        if (null !== self::$profiles) {
            return self::$profiles;
        }

        $definitions = [];
        foreach (self::BUILT_IN as $code) {
            $file = __DIR__ . '/data/' . $code . '.php';
            if (is_file($file)) {
                $definitions[ $code ] = (array) include $file;
            }
        }

        /**
         * Filters the readability profiles: adds a language, or changes the thresholds, word lists or
         * syllable rules of one. A language with a profile gets the readability tests; one without is skipped.
         *
         * Each definition is an array (see Core/Text/Readability/data/*.php): `formula` ('flesch' with
         * constant/asl/asw, or 'gulpease'), `syllables` (`vowels`, `short`, `rules` of [pattern, replacement],
         * `clitics`), `bands`, `levels`, `complex`, `transitions`, `passive` (patterns), `articles`.
         * A definition that cannot work (no formula, no vowels, a pattern that does not compile) is ignored.
         * The browser gets the profile of the content's language: after changing it, the instant analysis follows.
         *
         * @since 1.9.5
         * @param array<string, array<string, mixed>> $definitions By two-letter language code.
         */
        $definitions = (array) apply_filters('seopulse_readability_profiles', $definitions);

        $profiles = [];
        foreach ($definitions as $code => $definition) {
            if (!is_array($definition)) {
                continue;
            }

            $profile = Profile::fromArray((string) $code, $definition);
            if (null !== $profile) {
                $profiles[ $profile->code ] = $profile;
            }
        }

        return self::$profiles = $profiles;
    }

    /**
     * Language codes that have a profile.
     *
     * @return list<string>
     */
    public static function supported(): array
    {
        return array_keys(self::all());
    }

    /**
     * Two-letter code of a locale or language tag: "fr_FR", "fr-CA" and "FR" give "fr". Empty when it is not one.
     */
    public static function normalize(string $language): string
    {
        $code = strtolower((string) preg_replace('/[-_@.].*$/', '', trim($language)));

        return 1 === preg_match('/^[a-z]{2,3}$/', $code) ? $code : '';
    }

    /**
     * Forgets the profiles (the filter runs again on the next call): tests, and code that changes the filter.
     */
    public static function reset(): void
    {
        self::$profiles = null;
        Metrics::reset();
    }
}
