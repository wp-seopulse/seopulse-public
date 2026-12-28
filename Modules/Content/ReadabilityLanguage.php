<?php

/**
 * Which language the readability tests use for a content, and what the editor needs to follow.
 *
 * Order of detection:
 *  1. the language Polylang or WPML gives to the content;
 *  2. else the language chosen by hand in Tools > Preferences (for a site whose locale is not the
 *     language of its texts: English locale, German content);
 *  3. else the site locale.
 * The `seopulse_readability_language` filter has the last word.
 *
 * A language that has no profile (see Profiles) has no readability test: they are skipped and
 * left out of the score.
 *
 * @package SEOPulse\Modules\Content
 * @since 1.9.5
 */

declare(strict_types=1);

namespace SEOPulse\Modules\Content;

if (!defined('ABSPATH')) {
    exit();
}

use SEOPulse\Core\Text\Readability\Profile;
use SEOPulse\Core\Text\Readability\Profiles;
use SEOPulse\Modules\I18n\LanguageDetector;

/**
 * ReadabilityLanguage class
 */
final class ReadabilityLanguage
{
    /** Option: '' (default, automatic) or the two-letter code of the language to use when no multilingual plugin sets one. */
    public const OPTION = 'seopulse_readability_manual_language';

    /** Names of the languages in their own language, as a language picker shows them. */
    private const NAMES = [
        'fr' => 'Français',
        'en' => 'English',
        'es' => 'Español',
        'de' => 'Deutsch',
        'it' => 'Italiano',
    ];

    /**
     * Language code (two letters) the readability tests use for a content; may have no profile.
     */
    public static function forPost(?\WP_Post $post): string
    {
        $language = self::detect($post);

        /**
         * Filters the language used for readability (syllable rules, formula, word lists).
         * A language without a readability profile gets no readability test (see the
         * `seopulse_readability_profiles` filter to add one).
         *
         * @since 1.9.5
         * @param string        $language Two-letter code, from the post language (Polylang, WPML), the setting or
         *     the site locale.
         * @param \WP_Post|null $post     The post.
         */
        $filtered = apply_filters('seopulse_readability_language', $language, $post);

        return Profiles::normalize((string) $filtered);
    }

    /**
     * The profile for a content, or null when readability is not available for its language.
     */
    public static function profileFor(?\WP_Post $post): ?Profile
    {
        return Profiles::get(self::forPost($post));
    }

    /**
     * Language chosen by hand: '' (automatic) or the code of a language that has a profile.
     */
    public static function manual(): string
    {
        $stored = Profiles::normalize((string) get_option(self::OPTION, ''));

        return in_array($stored, Profiles::supported(), true) ? $stored : '';
    }

    /**
     * Saves the language chosen by hand; anything but '' or the code of a supported language is refused.
     */
    public static function saveManual(string $language): bool
    {
        $code = Profiles::normalize($language);

        if ('' !== trim($language) && !in_array($code, Profiles::supported(), true)) {
            return false;
        }

        // Not autoloaded: read when a content is analysed.
        update_option(self::OPTION, $code, false);

        return true;
    }

    /**
     * The languages that can be chosen, for the settings: code => name.
     *
     * @return array<string, string>
     */
    public static function choices(): array
    {
        $choices = [];

        foreach (Profiles::supported() as $code) {
            $choices[$code] = self::NAMES[$code] ?? strtoupper($code);
        }

        return $choices;
    }

    /**
     * What the editor needs for the instant readability check of a content.
     *
     * @return array{language: string, available: bool, profile: array<string, mixed>|null, target: int}
     */
    public static function export(?\WP_Post $post): array
    {
        $language = self::forPost($post);
        $profile = Profiles::get($language);

        return [
            'language' => $language,
            'available' => null !== $profile,
            'profile' => $profile?->export(),
            'target' => $profile?->target() ?? 0,
        ];
    }

    /**
     * Language before the filter: the one of the multilingual plugin, else the one chosen by hand, else the site's.
     */
    private static function detect(?\WP_Post $post): string
    {
        $id = null !== $post ? (int) $post->ID : null;

        if (null !== $id) {
            $locale = LanguageDetector::plugin_locale($id);
            if ('' !== $locale) {
                return Profiles::normalize($locale);
            }
        }

        $manual = self::manual();
        if ('' !== $manual) {
            return $manual;
        }

        return Profiles::normalize(LanguageDetector::locale($id));
    }
}
