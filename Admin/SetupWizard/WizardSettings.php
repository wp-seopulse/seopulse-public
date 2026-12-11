<?php

/**
 * Settings read and written by the setup wizard's indexing, identity and advanced steps.
 *
 * Nothing is stored in a wizard-specific option: every value goes to the option the
 * rest of the plugin already reads, so the wizard and the settings screens never
 * disagree.
 *
 * @package SEOPulse\Admin\SetupWizard
 * @since 2.1.0
 */

declare(strict_types=1);

namespace SEOPulse\Admin\SetupWizard;

if (!defined('ABSPATH')) {
    exit;
}

use SEOPulse\Core\Constants\Options;
use SEOPulse\Core\Settings\Preferences;
use SEOPulse\Modules\I18n\LanguageDetector;
use SEOPulse\Modules\I18n\Multilingual;
use SEOPulse\Modules\MetaSeo\Archives\ArchiveSettingsManager;
use SEOPulse\Modules\MetaSeo\Archives\CategoryBaseRemover;
use SEOPulse\Modules\MetaSeo\Engine\TemplateStore;
use SEOPulse\Modules\MetaSeo\Head\VerificationTags;
use SEOPulse\Services\ImageAltFiller;

final class WizardSettings
{
    /** Archives the indexing step controls (key in the archive settings). */
    public const ARCHIVES = ['author', 'date', 'search'];

    /** Social accounts stored as a profile URL. */
    public const SOCIAL_NETWORKS = ['facebook', 'pinterest', 'instagram', 'youtube', 'linkedin'];

    public const ENTITY_TYPES = ['Organization', 'Person'];

    public const SEPARATORS = ['-', '–', '—', '|', '·', '•', '»', '/', '~'];

    private const SOCIAL_HOSTS = [
        'facebook'  => ['facebook.com', 'fb.com'],
        'pinterest' => ['pinterest.com'],
        'instagram' => ['instagram.com'],
        'youtube'   => ['youtube.com', 'youtu.be'],
        'linkedin'  => ['linkedin.com'],
    ];

    // ------------------------------------------------------------------
    // Indexing
    // ------------------------------------------------------------------

    /**
     * Current indexing choices, read from the options the front end already uses.
     *
     * @return array<string, mixed>
     */
    public static function indexing_state(): array
    {
        $templates = self::templates();
        $archives  = (new ArchiveSettingsManager())->getAll();

        $post_types = [];
        foreach (self::indexable_post_types() as $type => $object) {
            $post_types[] = [
                'name'    => $type,
                'label'   => (string) ($object->labels->name ?? $type),
                'noindex' => self::is_noindex($templates[ $type ]['robots'] ?? ''),
                'count'   => (int) (wp_count_posts($type)->publish ?? 0),
                'native'  => in_array($type, ['post', 'page'], true),
            ];
        }

        $taxonomies = [];
        foreach (self::indexable_taxonomies() as $taxonomy => $object) {
            $taxonomies[] = [
                'name'    => $taxonomy,
                'label'   => (string) ($object->labels->name ?? $taxonomy),
                'noindex' => self::is_noindex($templates[ 'taxonomy_' . $taxonomy ]['robots'] ?? ''),
                'count'   => (int) wp_count_terms(['taxonomy' => $taxonomy, 'hide_empty' => false]),
            ];
        }

        $archive_state = [];
        foreach (self::ARCHIVES as $key) {
            $archive_state[ $key ] = self::is_noindex($archives[ $key ]['robots'] ?? '');
        }

        $authors = count(get_users(['capability' => 'edit_posts', 'fields' => 'ID', 'number' => 2]));

        return [
            'postTypes'  => $post_types,
            'taxonomies' => $taxonomies,
            'archives'   => $archive_state,
            'authors'    => $authors,
            'verification' => self::verification_codes(),
            'sitemapUrl'   => self::sitemap_url(),
        ];
    }

    /**
     * Ownership codes of the search engine tools, as saved in the Meta SEO settings.
     *
     * @return array{google: string, bing: string}
     */
    public static function verification_codes(): array
    {
        $global = (array) get_option(Options::META_SEO_GLOBAL, []);

        return [
            'google' => VerificationTags::normalize((string) ($global['verify_google'] ?? '')),
            'bing'   => VerificationTags::normalize((string) ($global['verify_bing'] ?? '')),
        ];
    }

    /**
     * Address to give to Google Search Console and Bing Webmaster Tools.
     *
     * Same rule as the sitemap module: /sitemap.xml when it replaces the WordPress one,
     * /wp-sitemap.xml otherwise.
     */
    public static function sitemap_url(): string
    {
        $sitemap = (array) get_option(Options::SITEMAP, []);

        return !empty($sitemap['disable_wp_core_sitemaps']) ? home_url('/sitemap.xml') : home_url('/wp-sitemap.xml');
    }

    /**
     * Saves the indexing choices. Only known post types, taxonomies and archives are touched.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed> The state after saving.
     */
    public static function save_indexing(array $input): array
    {
        $templates = self::templates();

        foreach (self::indexable_post_types() as $type => $object) {
            $value = self::flag($input['postTypes'] ?? null, $type);
            if (null !== $value) {
                $templates[ $type ]            = is_array($templates[ $type ] ?? null) ? $templates[ $type ] : [];
                $templates[ $type ]['robots']  = self::with_index($templates[ $type ]['robots'] ?? '', $value);
            }
        }

        foreach (self::indexable_taxonomies() as $taxonomy => $object) {
            $value = self::flag($input['taxonomies'] ?? null, $taxonomy);
            if (null !== $value) {
                $key                         = 'taxonomy_' . $taxonomy;
                $templates[ $key ]           = is_array($templates[ $key ] ?? null) ? $templates[ $key ] : [];
                $templates[ $key ]['robots'] = self::with_index($templates[ $key ]['robots'] ?? '', $value);
            }
        }

        update_option(Options::META_TEMPLATES, $templates);

        $manager  = new ArchiveSettingsManager();
        $archives = $manager->getAll();
        foreach (self::ARCHIVES as $key) {
            $value = self::flag($input['archives'] ?? null, $key);
            if (null !== $value) {
                $current                  = is_array($archives[ $key ] ?? null) ? $archives[ $key ] : [];
                $current['robots']        = self::with_index($current['robots'] ?? '', $value);
                $archives[ $key ]         = $current;
            }
        }
        $manager->updateAll($archives);

        self::save_verification($input['verification'] ?? null);

        return self::indexing_state();
    }

    /**
     * Saves the ownership codes. A pasted `<meta>` tag is reduced to its code; an empty value
     * removes the code. Other Meta SEO settings are left as they are.
     *
     * @param mixed $input `['google' => string, 'bing' => string]`; a missing key is not touched.
     */
    private static function save_verification(mixed $input): void
    {
        if (!is_array($input)) {
            return;
        }

        $global  = (array) get_option(Options::META_SEO_GLOBAL, []);
        $changed = false;

        foreach (['google', 'bing'] as $service) {
            if (!array_key_exists($service, $input) || !is_scalar($input[ $service ])) {
                continue;
            }

            $global[ 'verify_' . $service ] = VerificationTags::normalize((string) $input[ $service ]);
            $changed                        = true;
        }

        if ($changed) {
            update_option(Options::META_SEO_GLOBAL, $global);
        }
    }

    // ------------------------------------------------------------------
    // Identity
    // ------------------------------------------------------------------

    /**
     * Current identity, read from the Local SEO node, the global meta settings and the general options.
     *
     * @return array<string, mixed>
     */
    public static function identity_state(): array
    {
        $local   = (array) get_option(Options::LOCAL_SEO, []);
        $global  = (array) get_option(Options::META_SEO_GLOBAL, []);
        $general = (array) get_option(Options::GENERAL, []);

        $same_as = [];
        foreach ((array) ($local['sameAs'] ?? []) as $url) {
            if (is_string($url) && '' !== $url) {
                $same_as[] = $url;
            }
        }

        $social = [];
        foreach (self::SOCIAL_NETWORKS as $network) {
            $social[ $network ] = '';
        }
        $extra = [];
        foreach ($same_as as $url) {
            $network = self::network_of($url);
            if (null !== $network && '' === $social[ $network ]) {
                $social[ $network ] = $url;
            } elseif (null === $network || '' !== $social[ $network ]) {
                $extra[] = $url;
            }
        }

        $type = (string) ($general['entity_type'] ?? 'Organization');

        return [
            'entityType' => in_array($type, self::ENTITY_TYPES, true) ? $type : 'Organization',
            'name'       => (string) ($local['name'] ?? ''),
            'logo'       => (string) ($local['logo'] ?? ''),
            'twitter'    => ltrim((string) ($global['twitter_site'] ?? ''), '@'),
            'defaultImage' => (string) ($global['default_og_image'] ?? ''),
            'social'     => $social,
            'extraUrls'  => array_values(array_unique($extra)),
        ];
    }

    /**
     * Languages whose own templates win over the global ones this wizard saves.
     *
     * With Polylang or WPML, `seopulse_meta_templates_{language}` overrides the global title and
     * description templates for that language (see `TemplateStore`). The wizard writes the global
     * ones, so a language that has its own keeps its titles and descriptions whatever is set here.
     *
     * @return array{provider: string, overrides: list<array{language: string, fields: list<string>}>}
     */
    public static function multilingual_state(): array
    {
        if (!LanguageDetector::is_multilingual()) {
            return ['provider' => '', 'overrides' => []];
        }

        $by_language = [];
        foreach (array_keys(Multilingual::languages()) as $language) {
            $option                          = get_option(Options::META_TEMPLATES . '_' . $language, []);
            $by_language[ (string) $language ] = is_array($option) && is_array($option['global'] ?? null) ? $option['global'] : [];
        }

        return self::summarize_overrides(Multilingual::provider(), $by_language);
    }

    /**
     * Pure part of {@see self::multilingual_state()}.
     *
     * @param array<string, array<mixed>> $global_by_language Global templates of each language's own option.
     * @return array{provider: string, overrides: list<array{language: string, fields: list<string>}>}
     */
    public static function summarize_overrides(string $provider, array $global_by_language): array
    {
        $overrides = [];

        foreach ($global_by_language as $language => $global) {
            $fields = [];
            foreach (['title', 'description'] as $field) {
                if (is_string($global[ $field ] ?? null) && '' !== trim($global[ $field ])) {
                    $fields[] = $field;
                }
            }

            if ([] !== $fields) {
                $overrides[] = ['language' => (string) $language, 'fields' => $fields];
            }
        }

        return ['provider' => $provider, 'overrides' => $overrides];
    }

    /**
     * Saves the identity. The Local SEO option is merged, never replaced.
     *
     * @param array<string, mixed> $input
     * @return array{state: array<string, mixed>, errors: array<string, string>}
     */
    public static function save_identity(array $input): array
    {
        $errors = [];

        $type = isset($input['entityType']) ? (string) $input['entityType'] : 'Organization';
        if (!in_array($type, self::ENTITY_TYPES, true)) {
            $type = 'Organization';
        }

        $local = (array) get_option(Options::LOCAL_SEO, []);

        if (array_key_exists('name', $input)) {
            $local['name'] = sanitize_text_field((string) $input['name']);
        }
        if (array_key_exists('logo', $input)) {
            $local['logo'] = esc_url_raw((string) $input['logo']);
        }

        $urls   = [];
        $social = is_array($input['social'] ?? null) ? $input['social'] : [];
        foreach (self::SOCIAL_NETWORKS as $network) {
            $raw = trim((string) ($social[ $network ] ?? ''));
            if ('' === $raw) {
                continue;
            }
            $url = self::valid_social_url($raw, $network);
            if (null === $url) {
                $errors[ $network ] = 'invalid_url';
                continue;
            }
            $urls[] = $url;
        }

        $extra = is_array($input['extraUrls'] ?? null) ? $input['extraUrls'] : [];
        foreach (array_slice($extra, 0, 20) as $i => $raw) {
            $raw = trim((string) $raw);
            if ('' === $raw) {
                continue;
            }
            $url = esc_url_raw($raw, ['https', 'http']);
            if ('' === $url || !wp_http_validate_url($url)) {
                $errors[ 'extra_' . $i ] = 'invalid_url';
                continue;
            }
            $urls[] = $url;
        }

        $twitter = null;
        if (array_key_exists('twitter', $input)) {
            $twitter = self::valid_twitter((string) $input['twitter']);
            if (null === $twitter) {
                $errors['twitter'] = 'invalid_handle';
            }
        }

        // Nothing is saved when a value is rejected: the user fixes it and saves again.
        if (!empty($errors)) {
            return ['state' => self::identity_state(), 'errors' => $errors];
        }

        if (array_key_exists('social', $input) || array_key_exists('extraUrls', $input)) {
            $local['sameAs'] = array_values(array_unique($urls));
        }
        update_option(Options::LOCAL_SEO, $local);

        $general                = (array) get_option(Options::GENERAL, []);
        $general['entity_type'] = $type;
        update_option(Options::GENERAL, $general);

        if (null !== $twitter) {
            $global = (array) get_option(Options::META_SEO_GLOBAL, []);
            $global['twitter_site'] = '' === $twitter ? '' : '@' . $twitter;
            update_option(Options::META_SEO_GLOBAL, $global);
        }

        // Image shown when a page without a featured image is shared. Empty removes it.
        if (array_key_exists('defaultImage', $input)) {
            $global                     = (array) get_option(Options::META_SEO_GLOBAL, []);
            $global['default_og_image'] = esc_url_raw(trim((string) $input['defaultImage']), ['https', 'http']);
            update_option(Options::META_SEO_GLOBAL, $global);
        }

        return ['state' => self::identity_state(), 'errors' => []];
    }

    /**
     * Validates an X / Twitter handle (1–15 letters, digits or underscores).
     *
     * @return string|null The handle without "@" ('' when empty), null when invalid.
     */
    public static function valid_twitter(string $value): ?string
    {
        $value = trim($value);

        if (preg_match('#^https?://(?:www\.)?(?:twitter|x)\.com/([A-Za-z0-9_]{1,15})/?$#i', $value, $m)) {
            return $m[1];
        }

        $value = ltrim($value, '@');

        if ('' === $value) {
            return '';
        }

        return preg_match('/^[A-Za-z0-9_]{1,15}$/', $value) ? $value : null;
    }

    private static function valid_social_url(string $raw, string $network): ?string
    {
        $url = esc_url_raw($raw, ['https', 'http']);
        if ('' === $url) {
            return null;
        }

        $host = strtolower((string) wp_parse_url($url, PHP_URL_HOST));
        $host = preg_replace('/^(www|m|mobile)\./', '', $host) ?? $host;

        foreach (self::SOCIAL_HOSTS[ $network ] as $allowed) {
            if ($host === $allowed || str_ends_with($host, '.' . $allowed)) {
                return $url;
            }
        }

        return null;
    }

    private static function network_of(string $url): ?string
    {
        $host = strtolower((string) wp_parse_url($url, PHP_URL_HOST));
        $host = preg_replace('/^(www|m|mobile)\./', '', $host) ?? $host;

        foreach (self::SOCIAL_HOSTS as $network => $hosts) {
            foreach ($hosts as $allowed) {
                if ($host === $allowed || str_ends_with($host, '.' . $allowed)) {
                    return $network;
                }
            }
        }

        return null;
    }

    // ------------------------------------------------------------------
    // Advanced options
    // ------------------------------------------------------------------

    /**
     * @return array<string, mixed>
     */
    public static function advanced_state(): array
    {
        $alt = (new ImageAltFiller())->get_settings();

        return [
            'redirectAttachments' => (bool) get_option(Preferences::ATTACHMENT_REDIRECT_OPTION, false),
            'autoAlt'             => !empty($alt['enabled']),
            'stripCategoryBase'   => (bool) get_option(CategoryBaseRemover::OPTION, false),
            'stripProductBase'    => (bool) get_option(CategoryBaseRemover::PRODUCT_OPTION, false),
            'hasWooCommerce'      => class_exists('WooCommerce'),
            'prettyPermalinks'    => '' !== (string) get_option('permalink_structure', ''),
            'redirectsAvailable'  => true,
        ];
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed> The state after saving.
     */
    public static function save_advanced(array $input): array
    {
        $attachments = self::bool($input, 'redirectAttachments');
        if (null !== $attachments) {
            Preferences::update(['redirect_attachment_pages' => $attachments]);
        }

        $auto_alt = self::bool($input, 'autoAlt');
        if (null !== $auto_alt) {
            $filler   = new ImageAltFiller();
            $settings = $filler->get_settings();
            $settings['enabled'] = $auto_alt;
            $filler->save_settings($settings);
        }

        $category = self::bool($input, 'stripCategoryBase');
        $product  = class_exists('WooCommerce') ? self::bool($input, 'stripProductBase') : null;
        $changed  = false;

        if (null !== $category && $category !== (bool) get_option(CategoryBaseRemover::OPTION, false)) {
            update_option(CategoryBaseRemover::OPTION, $category, true);
            $changed = true;
        }
        if (null !== $product && $product !== (bool) get_option(CategoryBaseRemover::PRODUCT_OPTION, false)) {
            update_option(CategoryBaseRemover::PRODUCT_OPTION, $product, true);
            $changed = true;
        }

        if ($changed) {
            // Rewrite rules are rebuilt on the next request, with the new base.
            delete_option('rewrite_rules');
        }

        return self::advanced_state();
    }

    /**
     * Saves the title separator in the global template (the one `%%sep%%` reads).
     *
     * @return string The separator stored.
     */
    public static function save_separator(string $separator): string
    {
        $separator = trim($separator);
        if (!in_array($separator, self::SEPARATORS, true)) {
            return self::separator();
        }

        $templates                       = self::templates();
        $templates['global']             = is_array($templates['global'] ?? null) ? $templates['global'] : [];
        $templates['global']['separator'] = $separator;
        update_option(Options::META_TEMPLATES, $templates);

        return $separator;
    }

    /**
     * Global title and description templates, as the template engine reads them
     * (`META_TEMPLATES['global']`). The default is what the engine uses when none is stored.
     *
     * @return array{title: string, description: string, titleDefault: string, descriptionDefault: string}
     */
    public static function global_templates(): array
    {
        $global = self::templates()['global'] ?? [];
        $global = is_array($global) ? $global : [];

        $title_default       = TemplateStore::FALLBACKS['title'];
        $description_default = TemplateStore::FALLBACKS['description'];

        return [
            'title'              => (string) (($global['title'] ?? '') !== '' ? $global['title'] : $title_default),
            'description'        => (string) (($global['description'] ?? '') !== '' ? $global['description'] : $description_default),
            'titleDefault'       => $title_default,
            'descriptionDefault' => $description_default,
        ];
    }

    /**
     * Saves the global templates. A template equal to the default (or empty) is not stored,
     * so the engine keeps following its own default.
     *
     * @param array<string, mixed> $input Keys `title` and `description`; absent keys are left alone.
     */
    public static function save_global_templates(array $input): void
    {
        $templates = self::templates();
        $global    = is_array($templates['global'] ?? null) ? $templates['global'] : [];

        foreach (['title', 'description'] as $field) {
            if (!array_key_exists($field, $input)) {
                continue;
            }

            // wp_kses, not sanitize_text_field: the latter would strip "%%date%%"-like variables.
            $value = trim(wp_kses((string) $input[ $field ], []));
            $value = function_exists('mb_substr') ? mb_substr($value, 0, 300) : substr($value, 0, 300);

            if ('' === $value || $value === TemplateStore::FALLBACKS[ $field ]) {
                unset($global[ $field ]);
            } else {
                $global[ $field ] = $value;
            }
        }

        $templates['global'] = $global;
        update_option(Options::META_TEMPLATES, $templates);
    }

    public static function separator(): string
    {
        $templates = self::templates();
        $value     = (string) ($templates['global']['separator'] ?? '');

        return in_array($value, self::SEPARATORS, true) ? $value : '–';
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    /**
     * @return array<string, mixed>
     */
    private static function templates(): array
    {
        $templates = get_option(Options::META_TEMPLATES, []);

        return is_array($templates) ? $templates : [];
    }

    /**
     * @return array<string, \WP_Post_Type>
     */
    private static function indexable_post_types(): array
    {
        $types = get_post_types(['public' => true], 'objects');
        unset($types['attachment']);

        return $types;
    }

    /**
     * @return array<string, \WP_Taxonomy>
     */
    private static function indexable_taxonomies(): array
    {
        $taxonomies = get_taxonomies(['public' => true], 'objects');
        unset($taxonomies['post_format']);

        return $taxonomies;
    }

    private static function is_noindex(mixed $robots): bool
    {
        return is_string($robots) && str_contains($robots, 'noindex');
    }

    /**
     * Returns the robots string with the index part set, keeping follow / nofollow.
     */
    private static function with_index(mixed $robots, bool $noindex): string
    {
        $robots = is_string($robots) ? $robots : '';
        $follow = str_contains($robots, 'nofollow') ? 'nofollow' : 'follow';

        return ($noindex ? 'noindex' : 'index') . ',' . $follow;
    }

    /**
     * Reads a boolean from a map; null when the key is absent (the option is then left alone).
     */
    private static function flag(mixed $map, string $key): ?bool
    {
        if (!is_array($map) || !array_key_exists($key, $map)) {
            return null;
        }

        $value = filter_var($map[ $key ], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

        return null === $value ? null : $value;
    }

    /**
     * @param array<string, mixed> $input
     */
    private static function bool(array $input, string $key): ?bool
    {
        return self::flag($input, $key);
    }
}
