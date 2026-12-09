<?php

/**
 * Resolves the indexing directives used by SEOPulse sitemap providers.
 *
 * @package SEOPulse\Modules\Sitemap
 * @since 1.9.5
 */

declare(strict_types=1);

namespace SEOPulse\Modules\Sitemap;

use SEOPulse\Modules\I18n\Multilingual;
use SEOPulse\Modules\MetaSeo\Engine\ContextBag;
use SEOPulse\Modules\MetaSeo\Engine\MetaEngine;
use SEOPulse\Services\WooCommerceSystemPages;
use WP_Post;
use WP_Term;
use WP_User;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Shared sitemap indexability policy for XML, News, video and HTML sitemaps.
 */
final class SitemapIndexability
{
    private const EXCLUDE_META_KEY = '_seopulse_exclude_sitemap';

    private ?MetaEngine $metaEngine;

    /** @var array<string, bool> */
    private array $postCache = [];

    /** @var array<string, bool> */
    private array $termCache = [];

    public function __construct(?MetaEngine $metaEngine = null)
    {
        $this->metaEngine = $metaEngine;
    }

    /**
     * Whether a published post is eligible for sitemap inclusion.
     *
     * Respects password protection, explicit sitemap exclusion, resolved
     * robots directives and resolved canonical URLs.
     */
    public function isPostIndexable(WP_Post $post): bool
    {
        $cacheKey = $this->cacheKey((int) $post->ID, 'post');

        if (array_key_exists($cacheKey, $this->postCache)) {
            return $this->postCache[$cacheKey];
        }

        if (
            $post->post_status !== 'publish'
            || $post->post_password !== ''
            || (function_exists('is_post_publicly_viewable') && !is_post_publicly_viewable($post))
            || get_post_meta($post->ID, self::EXCLUDE_META_KEY, true)
            || WooCommerceSystemPages::isSystemPage((int) $post->ID)
        ) {
            return $this->postCache[$cacheKey] = false;
        }

        try {
            $author = get_userdata((int) $post->post_author);
            $context = new ContextBag(
                type: 'singular',
                post: $post,
                author: ($author instanceof WP_User) ? $author : null,
            );

            $templates = $this->engine()->getTemplateStore()->getTemplatesForContext($context);
            $robotsTemplate = is_string($templates['robots'] ?? null)
                ? $templates['robots']
                : 'index,follow';
            $robots = $this->resolveTemplate($robotsTemplate, $context, 'raw');

            if ($this->hasNoindex($robots)) {
                return $this->postCache[$cacheKey] = false;
            }

            $canonicalTemplate = is_string($templates['canonical'] ?? null)
                ? trim($templates['canonical'])
                : '';
            $canonical = $this->resolveCanonical($canonicalTemplate, '%%post.url%%', $context);
            $permalink = get_permalink($post);

            if (!is_string($permalink) || $permalink === '') {
                return $this->postCache[$cacheKey] = false;
            }

            $indexable = $canonical === '' || $this->sameUrl($canonical, $permalink);
            // This filter can refine canonical eligibility. Visibility and noindex
            // checks above remain hard exclusions and cannot be overridden.
            $indexable = (bool) apply_filters(
                'seopulse_sitemap_is_post_indexable',
                $indexable,
                $post,
                $robots,
                $canonical,
            );

            return $this->postCache[$cacheKey] = $indexable;
        } catch (\Throwable $exception) {
            do_action('seopulse_sitemap_indexability_error', 'post', (int) $post->ID, $exception);

            // Fail closed: never publish a URL when its indexing directives
            // could not be resolved safely.
            return $this->postCache[$cacheKey] = false;
        }
    }

    /** Whether a public taxonomy term is eligible for sitemap inclusion. */
    public function isTermIndexable(WP_Term $term): bool
    {
        $cacheKey = $this->cacheKey((int) $term->term_id, 'term:' . $term->taxonomy);

        if (array_key_exists($cacheKey, $this->termCache)) {
            return $this->termCache[$cacheKey];
        }

        try {
            $context = new ContextBag(
                type: 'taxonomy',
                term: $term,
                extra: ['taxonomy' => $term->taxonomy],
            );

            $templates = $this->engine()->getTemplateStore()->getTemplatesForContext($context);
            $robotsTemplate = is_string($templates['robots'] ?? null)
                ? $templates['robots']
                : 'index,follow';
            $robots = $this->resolveTemplate($robotsTemplate, $context, 'raw');

            if ($this->hasNoindex($robots)) {
                return $this->termCache[$cacheKey] = false;
            }

            $termLink = get_term_link($term);
            if (is_wp_error($termLink)) {
                return $this->termCache[$cacheKey] = false;
            }

            $canonicalTemplate = is_string($templates['canonical'] ?? null)
                ? trim($templates['canonical'])
                : '';
            $canonical = $this->resolveCanonical($canonicalTemplate, '%%term.url%%', $context);

            $indexable = $canonical === '' || $this->sameUrl($canonical, (string) $termLink);
            // This filter can refine canonical eligibility. Noindex directives
            // remain hard exclusions and cannot be overridden.
            $indexable = (bool) apply_filters(
                'seopulse_sitemap_is_term_indexable',
                $indexable,
                $term,
                $robots,
                $canonical,
            );

            return $this->termCache[$cacheKey] = $indexable;
        } catch (\Throwable $exception) {
            do_action('seopulse_sitemap_indexability_error', 'term', (int) $term->term_id, $exception);

            return $this->termCache[$cacheKey] = false;
        }
    }

    /** Clear request-local decisions after a metadata or settings update. */
    public function clear(): void
    {
        $this->postCache = [];
        $this->termCache = [];
    }

    private function engine(): MetaEngine
    {
        return $this->metaEngine ??= MetaEngine::shared();
    }

    private function resolveTemplate(string $template, ContextBag $context, string $escaping): string
    {
        return $template === '' ? '' : $this->engine()->resolve($template, $context, $escaping, false);
    }

    private function resolveCanonical(string $template, string $defaultTemplate, ContextBag $context): string
    {
        if ($template === '' || $template === $defaultTemplate) {
            return '';
        }

        return $this->resolveTemplate($template, $context, 'url');
    }

    private function hasNoindex(string $robots): bool
    {
        $directives = preg_split('/[\s,]+/', strtolower(trim($robots)), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return in_array('noindex', $directives, true) || in_array('none', $directives, true);
    }

    private function sameUrl(string $left, string $right): bool
    {
        $normalizedLeft = $this->normalizeUrl($left);
        $normalizedRight = $this->normalizeUrl($right);

        return $normalizedLeft !== '' && $normalizedLeft === $normalizedRight;
    }

    private function normalizeUrl(string $url): string
    {
        $url = esc_url_raw(trim($url));
        $parts = wp_parse_url($url);

        if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            return '';
        }

        $scheme = strtolower((string) $parts['scheme']);
        $host = strtolower((string) $parts['host']);
        $port = isset($parts['port']) ? (int) $parts['port'] : null;

        if ($port && !(($scheme === 'http' && $port === 80) || ($scheme === 'https' && $port === 443))) {
            $host .= ':' . $port;
        }

        $path = (string) ($parts['path'] ?? '/');
        $path = untrailingslashit($path);
        if ($path === '') {
            $path = '/';
        }

        $query = isset($parts['query']) ? '?' . $parts['query'] : '';
        $fragment = isset($parts['fragment']) ? '#' . $parts['fragment'] : '';

        return $scheme . '://' . $host . $path . $query . $fragment;
    }

    private function cacheKey(int $objectId, string $type): string
    {
        return $type . ':' . $objectId . ':' . Multilingual::current_language();
    }
}
