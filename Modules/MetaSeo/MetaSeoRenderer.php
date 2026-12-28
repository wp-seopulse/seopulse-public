<?php

/**
 * Renderer for meta tags in the <head>
 *
 * Now powered by the Meta Template Engine for dynamic variable resolution.
 * Falls back to legacy behaviour if the engine is unavailable.
 *
 * @package SEOPulse\Modules\MetaSeo
 * @since 1.0.0
 */

declare(strict_types=1);

namespace SEOPulse\Modules\MetaSeo;

use SEOPulse\Core\Compat\ConflictGuard;
use SEOPulse\Modules\MetaSeo\Engine\MetaEngine;
use SEOPulse\Modules\MetaSeo\Engine\MetaOutput;
use SEOPulse\Modules\MetaSeo\Head\HeadImage;
use SEOPulse\Modules\MetaSeo\Head\HeadModel;
use SEOPulse\Modules\MetaSeo\Head\VerificationTags;

/**
 * MetaSeoRenderer class
 */
class MetaSeoRenderer
{
    /**
     * Meta Engine instance (lazy-loaded).
     */
    private ?MetaEngine $engine = null;

    /**
     * Cached MetaOutput for the current request (avoids resolving multiple times).
     */
    private ?MetaOutput $resolvedMeta = null;

    /**
     * Cached head model for the current request.
     *
     * @var array<string,mixed>|null
     */
    private ?array $headModel = null;

    /**
     * Renders all meta tags
     *
     * @return void
     */
    public function render_all_tags(): void
    {
        // COMP-01: another SEO plugin owns these families, SEOPulse stays out of them.
        $description = !ConflictGuard::defers('description');
        $opengraph = !ConflictGuard::defers('opengraph');
        $twitter = !ConflictGuard::defers('twitter');
        $canonical = !ConflictGuard::defers('canonical');

        // The head model is only built when at least one model-driven family is printed.
        $model = $description || $opengraph || $twitter || $canonical ? $this->getHeadModel() : null;

        $this->render_basic_meta_tags($model, $description);

        if ($model !== null && $opengraph) {
            $this->render_open_graph_tags($model);
            $this->render_article_tags($model);
            $this->render_product_tags($model);
        }
        if ($model !== null && $twitter) {
            $this->render_twitter_cards($model);
        }
        if ($model !== null && $canonical) {
            $this->render_canonical($model);
        }

        // Ownership codes are entered in SEOPulse on purpose: they print in every mode.
        $this->render_verification_tags();
    }

    /**
     * Renders basic meta tags
     *
     * @param array<string,mixed>|null $model       Head model (null when no model-driven family is printed)
     * @param bool                     $description Whether the meta description is printed
     * @return void
     */
    private function render_basic_meta_tags(?array $model, bool $description = true): void
    {
        $meta = $this->get_current_meta();

        // Meta description (engine-resolved)
        if ($description && $model !== null && $model['description'] !== '') {
            echo '<meta name="description" content="' . esc_attr($model['description']) . '">' . "\n";
        }

        // Meta author — read from global templates first, then legacy option
        $author = $this->getGlobalTemplateField('author', $meta['author'] ?? '');
        if ($author !== '') {
            echo '<meta name="author" content="' . esc_attr($author) . '">' . "\n";
        }

        // Theme color
        if (!empty($meta['theme_color'])) {
            echo '<meta name="theme-color" content="' . esc_attr($meta['theme_color']) . '">' . "\n";
        }

        // Geographic tags
        $this->render_geo_tags($meta);
    }

    /**
     * Renders geographic tags
     *
     * @param array $meta Metadata
     * @return void
     */
    private function render_geo_tags(array $meta): void
    {
        if (!empty($meta['geo_region'])) {
            echo '<meta name="geo.region" content="' . esc_attr($meta['geo_region']) . '">' . "\n";
        }

        if (!empty($meta['geo_placename'])) {
            echo '<meta name="geo.placename" content="' . esc_attr($meta['geo_placename']) . '">' . "\n";
        }

        if (!empty($meta['geo_position'])) {
            echo '<meta name="geo.position" content="' . esc_attr($meta['geo_position']) . '">' . "\n";
        }
    }

    /**
     * Renders Open Graph tags
     *
     * @param array<string,mixed> $model Head model
     * @return void
     */
    private function render_open_graph_tags(array $model): void
    {
        $og = $model['og'];
        $image = is_array($og['image'] ?? null) ? $og['image'] : [];

        $og_tags = [
            'og:url' => $og['url'] ?? '',
            'og:site_name' => $og['site_name'] ?? '',
            'og:title' => $og['title'] ?? '',
            'og:description' => $og['description'] ?? '',
            'og:image' => $image['url'] ?? '',
            'og:image:width' => $image['width'] ?? '',
            'og:image:height' => $image['height'] ?? '',
            'og:image:alt' => $image['alt'] ?? '',
            'og:type' => $og['type'] ?? '',
            'og:locale' => $og['locale'] ?? '',
        ];

        $this->print_meta('property', $og_tags);
    }

    /**
     * Renders the Open Graph article tags (posts only)
     *
     * @param array<string,mixed> $model Head model
     * @return void
     */
    private function render_article_tags(array $model): void
    {
        if (!is_array($model['article'])) {
            return;
        }

        $this->print_meta('property', [
            'article:published_time' => $model['article']['published_time'] ?? '',
            'article:modified_time' => $model['article']['modified_time'] ?? '',
            'article:author' => $model['article']['author'] ?? '',
        ]);
    }

    /**
     * Renders the Open Graph product tags (WooCommerce products only)
     *
     * @param array<string,mixed> $model Head model
     * @return void
     */
    private function render_product_tags(array $model): void
    {
        if (!is_array($model['product'] ?? null)) {
            return;
        }

        $this->print_meta('property', [
            'product:price:amount' => $model['product']['price_amount'] ?? '',
            'product:price:currency' => $model['product']['price_currency'] ?? '',
            'product:availability' => $model['product']['availability'] ?? '',
        ]);
    }

    /**
     * Renders Twitter Cards tags
     *
     * @param array<string,mixed> $model Head model
     * @return void
     */
    private function render_twitter_cards(array $model): void
    {
        $tw = $model['twitter'];

        $this->print_meta('name', [
            'twitter:card' => $tw['card'] ?? '',
            'twitter:site' => $tw['site'] ?? '',
            'twitter:creator' => $tw['creator'] ?? '',
            'twitter:title' => $tw['title'] ?? '',
            'twitter:description' => $tw['description'] ?? '',
            'twitter:image' => $tw['image'] ?? '',
        ]);
    }

    /**
     * Renders the canonical tag
     *
     * @param array<string,mixed> $model Head model
     * @return void
     */
    private function render_canonical(array $model): void
    {
        if ($model['canonical'] !== '') {
            echo '<link rel="canonical" href="' . esc_url($model['canonical']) . '">' . "\n";
        }
    }

    /**
     * Renders the site-ownership verification tags (Google, Bing, Yandex...)
     *
     * @return void
     */
    private function render_verification_tags(): void
    {
        $this->print_meta('name', array_column(VerificationTags::fromSettings(), 'content', 'name'));
    }

    /**
     * Prints meta tags, skipping empty values.
     *
     * @param string               $attribute "name" or "property"
     * @param array<string,mixed>  $tags      Key => content
     * @return void
     */
    private function print_meta(string $attribute, array $tags): void
    {
        foreach ($tags as $key => $content) {
            if ($content === null || $content === '') {
                continue;
            }

            echo '<meta ' .
                esc_attr($attribute) .
                '="' .
                esc_attr((string) $key) .
                '" content="' .
                esc_attr((string) $content) .
                '">' .
                "\n";
        }
    }

    /**
     * Retrieves current metadata (post + global) — legacy fallback
     *
     * @return array Merged metadata
     */
    private function get_current_meta(): array
    {
        global $post;

        $global = get_option('seopulse_meta_seo_global', []);
        $meta = $global;

        if (is_singular() && $post) {
            $post_meta = get_post_meta($post->ID, '_seopulse_meta_seo', true);
            if (is_array($post_meta)) {
                $meta = array_merge($global, $post_meta);
            }
        }

        return $meta;
    }

    /**
     * Get the head model of the current page (built once per request, from the values already resolved).
     *
     * @return array<string,mixed>
     */
    private function getHeadModel(): array
    {
        if ($this->headModel === null) {
            $this->headModel = (new HeadModel(null, new HeadImage(false)))->build($this->getResolvedMeta());
        }

        return $this->headModel;
    }

    /**
     * Get the resolved MetaOutput from the engine (cached per-request).
     *
     * @return MetaOutput
     */
    private function getResolvedMeta(): MetaOutput
    {
        if ($this->resolvedMeta === null) {
            $this->resolvedMeta = $this->getEngine()->resolveAll();
        }

        return $this->resolvedMeta;
    }

    /**
     * Get the MetaEngine instance.
     *
     * @return MetaEngine
     */
    private function getEngine(): MetaEngine
    {
        if ($this->engine === null) {
            $this->engine = MetaEngine::shared();
        }

        return $this->engine;
    }

    /**
     * Get the document title resolved by the engine.
     *
     * Used by MetaSeoModule::override_title() to replace WordPress default.
     *
     * @return string Resolved title, or empty string if nothing configured.
     */
    public function getResolvedTitle(): string
    {
        return $this->getResolvedMeta()->title;
    }

    /**
     * Get the robots directive resolved by the engine.
     *
     * Used by MetaSeoModule::override_robots().
     *
     * @return string Robots directive string (e.g. "index,follow").
     */
    public function getResolvedRobots(): string
    {
        return $this->getResolvedMeta()->robots;
    }

    /**
     * Read a field from the global template store, with legacy fallback.
     *
     * Priority: global template value > legacy option value.
     *
     * @param string $field Field key (e.g. "author").
     * @param string $fallback Legacy fallback value.
     * @return string
     */
    private function getGlobalTemplateField(string $field, string $fallback = ''): string
    {
        $templates = get_option('seopulse_meta_templates', []);

        if (is_array($templates) && !empty($templates['global'][$field])) {
            return (string) $templates['global'][$field];
        }

        return $fallback;
    }
}
