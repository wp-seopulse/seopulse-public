<?php

/**
 * Whether the keyword checks compare words by their stem, and in which language
 *
 * On by default for French and English content ("vélos" matches "vélo", "optimisation" matches "optimiser",
 * "bikes" matches "biking"); other languages compare exact words. The language is the one of the content
 * (Polylang / WPML, else the site locale). Word lists (power words, tone, numbers) never use stems.
 *
 * Filters:
 *  - `seopulse_keyword_stemming` (bool, default true): false goes back to exact words, as before 1.9.5.
 *  - `seopulse_keyword_stemming_language` (string, post): 'fr', 'en' or '' for a given content.
 *
 * The browser gets the language in the rules (`rules.stemming`), see assets/src/shared/keywordMatcher/stemmer.ts.
 *
 * @package SEOPulse\Modules\Content
 * @since 1.9.5
 */

declare(strict_types=1);

namespace SEOPulse\Modules\Content;

if (!defined('ABSPATH')) {
    exit;
}

use SEOPulse\Core\Text\Stemmer;
use SEOPulse\Modules\I18n\LanguageDetector;

/**
 * KeywordStemming class
 */
final class KeywordStemming
{
    /**
     * Stemming language of a content: 'fr', 'en' or '' (exact words).
     */
    public static function languageFor(?\WP_Post $post): string
    {
        /**
         * Turns the stemming of keywords on or off.
         *
         * @since 1.9.5
         * @param bool $enabled Default true.
         */
        if (null === $post || !apply_filters('seopulse_keyword_stemming', true)) {
            return '';
        }

        $lang = Stemmer::languageFor(LanguageDetector::locale((int) $post->ID));

        /**
         * Filters the stemming language of a content.
         *
         * @since 1.9.5
         * @param string   $lang 'fr', 'en' or '' (exact words).
         * @param \WP_Post $post The content being analysed.
         */
        $lang = (string) apply_filters('seopulse_keyword_stemming_language', $lang, $post);

        return in_array($lang, ['fr', 'en'], true) ? $lang : '';
    }
}
