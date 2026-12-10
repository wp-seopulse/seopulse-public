<?php

/**
 * The single model of a page <head>: built once, printed as HTML or served as headless JSON.
 *
 * Both pipelines read the same values (title, description, robots, canonical,
 * Open Graph with image size and locale, Twitter Card, article times, ownership
 * verification), so the HTML <head> and the REST payload cannot drift apart.
 * Values are plain text: the HTML renderer escapes them, a JSON consumer uses them as is.
 *
 * @package SEOPulse\Modules\MetaSeo\Head
 * @since 1.9.5
 */

declare(strict_types=1);

namespace SEOPulse\Modules\MetaSeo\Head;

use SEOPulse\Core\Constants\Options;
use SEOPulse\Modules\I18n\LanguageDetector;
use SEOPulse\Modules\MetaSeo\Engine\MetaEngine;
use SEOPulse\Modules\MetaSeo\Engine\MetaOutput;
use WP_Post;

if (!defined('ABSPATH')) {
    exit;
}

final class HeadModel
{
    private ?MetaEngine $engine;
    private HeadImage $images;

    public function __construct(?MetaEngine $engine = null, ?HeadImage $images = null)
    {
        $this->engine = $engine;
        $this->images = $images ?? new HeadImage();
    }

    /**
     * Builds the model of the page described by the global main query.
     *
     * @param MetaOutput|null $resolved Values already resolved for this page (avoids resolving twice).
     * @return array{
     *     title: string, description: string, robots: string, canonical: string,
     *     og: array<string,mixed>, twitter: array<string,string|null>,
     *     article: array<string,string|null>|null,
     *     product: array<string,string|null>|null,
     *     verification: list<array{name: string, content: string}>
     * }
     */
    public function build(?MetaOutput $resolved = null): array
    {
        $meta      = $resolved ?? ($this->engine ??= MetaEngine::shared())->resolveAll();
        $canonical = self::url($meta->canonical);
        $object    = get_queried_object();
        $post      = $object instanceof WP_Post && is_singular() ? $object : null;

        return [
            'title'        => self::text($meta->title),
            'description'  => self::text($meta->description),
            'robots'       => self::text($meta->robots),
            'canonical'    => $canonical,
            'og'           => [
                'title'       => self::text($meta->ogTitle),
                'description' => self::text($meta->ogDescription),
                'url'         => $canonical,
                'site_name'   => self::text((string) get_bloginfo('name')),
                'type'        => self::text($meta->ogType),
                'locale'      => $this->locale($post),
                'image'       => $this->images->describe($meta->ogImage),
            ],
            'twitter'      => $this->twitter($meta, $post),
            'article'      => $this->article($meta, $post),
            'product'      => ProductOpenGraph::forPost($post, $meta->ogType),
            'verification' => VerificationTags::fromSettings(),
        ];
    }

    /**
     * Decodes the HTML entities the engine adds when escaping.
     */
    public static function text(string $value): string
    {
        return trim(html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    /**
     * Decodes and re-validates a URL escaped for HTML output.
     */
    public static function url(string $value): string
    {
        return esc_url_raw(html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    /**
     * Open Graph locale. On multilingual sites the language of the page wins over the single global value.
     */
    private function locale(?WP_Post $post): ?string
    {
        $settings = get_option(Options::META_SEO_GLOBAL, []);
        $setting  = is_array($settings) ? trim((string) ($settings['og_locale'] ?? '')) : '';

        if ('' !== $setting && !LanguageDetector::is_multilingual()) {
            return $setting;
        }

        $locale = LanguageDetector::locale($post instanceof WP_Post ? $post->ID : null);

        return '' === $locale ? null : $locale;
    }

    /**
     * Open Graph article block; null outside articles.
     *
     * @return array{published_time: string|null, modified_time: string|null, author: string|null}|null
     */
    private function article(MetaOutput $meta, ?WP_Post $post): ?array
    {
        if (!$post instanceof WP_Post || ('post' !== $post->post_type && 'article' !== $meta->ogType)) {
            return null;
        }

        $published = (string) get_post_time('c', true, $post);
        $modified  = (string) get_post_modified_time('c', true, $post);
        $author    = (string) get_author_posts_url((int) $post->post_author);

        return [
            'published_time' => '' === $published ? null : $published,
            'modified_time'  => '' === $modified ? null : $modified,
            'author'         => '' === $author ? null : esc_url_raw($author),
        ];
    }

    /**
     * Social handle: the post value overrides the global one.
     */
    private function socialHandle(string $field, ?WP_Post $post): ?string
    {
        $value = '';

        if ($post instanceof WP_Post) {
            $post_meta = get_post_meta($post->ID, '_seopulse_meta_seo', true);
            $value     = is_array($post_meta) ? trim((string) ($post_meta[ $field ] ?? '')) : '';
        }

        if ('' === $value) {
            $settings = get_option(Options::META_SEO_GLOBAL, []);
            $value    = is_array($settings) ? trim((string) ($settings[ $field ] ?? '')) : '';
        }

        return '' === $value ? null : self::text($value);
    }

    /**
     * @return array<string, string|null>
     */
    private function twitter(MetaOutput $meta, ?WP_Post $post): array
    {
        $image = self::url($meta->twitterImage);

        return [
            'card'        => self::text($meta->twitterCard),
            'site'        => $this->socialHandle('twitter_site', $post),
            'creator'     => $this->socialHandle('twitter_creator', $post),
            'title'       => self::text($meta->twitterTitle),
            'description' => self::text($meta->twitterDescription),
            'image'       => '' === $image ? null : $image,
        ];
    }
}
