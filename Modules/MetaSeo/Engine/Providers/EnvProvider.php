<?php

/**
 * Environment variable provider (env.*).
 *
 * @package SEOPulse\Modules\MetaSeo\Engine\Providers
 * @since 1.0.0
 */

declare(strict_types=1);

namespace SEOPulse\Modules\MetaSeo\Engine\Providers;

if (!defined('ABSPATH')) {
    exit();
}

use SEOPulse\Modules\MetaSeo\Engine\ContextBag;
use SEOPulse\Modules\MetaSeo\Engine\VariableDefinition;
use SEOPulse\Modules\MetaSeo\Engine\VariableProviderInterface;

/**
 * EnvProvider — resolves env.* variables (URL, domain, language, etc.).
 */
final class EnvProvider implements VariableProviderInterface
{
    private const VARIABLES = ['url', 'domain', 'protocol', 'path', 'query_string', 'language', 'is_mobile'];

    public function supports(string $variable): bool
    {
        return in_array($variable, self::VARIABLES, true);
    }

    public function resolve(string $variable, ContextBag $context): ?string
    {
        return match ($variable) {
            'url' => $this->getCurrentUrl($context),
            'domain' => (string) wp_parse_url(home_url(), PHP_URL_HOST),
            'protocol' => is_ssl() ? 'https' : 'http',
            'path' => sanitize_text_field(wp_unslash($_SERVER['REQUEST_URI'] ?? '/')),
            'query_string' => sanitize_text_field(wp_unslash($_SERVER['QUERY_STRING'] ?? '')),
            'language' => $this->getCurrentLanguage(),
            'is_mobile' => wp_is_mobile() ? 'true' : '',
            default => null,
        };
    }

    public function getDefinitions(): array
    {
        return [
            new VariableDefinition(
                'url',
                __('Current full URL', 'seopulse'),
                'https://example.com/blog/my-post/',
                'environment',
            ),
            new VariableDefinition('domain', __('Site domain', 'seopulse'), 'example.com', 'environment'),
            new VariableDefinition('protocol', __('HTTP protocol', 'seopulse'), 'https', 'environment'),
            new VariableDefinition('path', __('URI path', 'seopulse'), '/blog/my-post/', 'environment'),
            new VariableDefinition('query_string', __('Query string', 'seopulse'), 'utm_source=google', 'environment'),
            new VariableDefinition(
                'language',
                __('Current language (WPML/Polylang aware)', 'seopulse'),
                'fr',
                'environment',
            ),
            new VariableDefinition(
                'is_mobile',
                __('Whether the visitor is on mobile (truthy/empty)', 'seopulse'),
                'true',
                'environment',
            ),
        ];
    }

    private function getCurrentUrl(ContextBag $context): string
    {
        // When resolving for a specific post/product (e.g. the admin-side
        // live preview called via the REST `/meta-engine/resolve` endpoint),
        // `$_SERVER['REQUEST_URI']` reflects that REST request itself, not
        // the page being previewed. Prefer the context's post permalink so
        // the resolved value is always the real, meaningful URL.
        $post = $context->getPost();
        if ($post instanceof \WP_Post) {
            $permalink = get_permalink($post);
            if (is_string($permalink) && $permalink !== '') {
                return $permalink;
            }
        }

        $protocol = is_ssl() ? 'https' : 'http';
        $host = sanitize_text_field(wp_unslash($_SERVER['HTTP_HOST'] ?? ''));
        if ($host === '') {
            $host = (string) wp_parse_url(home_url(), PHP_URL_HOST);
        }
        $uri = sanitize_text_field(wp_unslash($_SERVER['REQUEST_URI'] ?? '/'));

        return $protocol . '://' . $host . $uri;
    }

    private function getCurrentLanguage(): string
    {
        // Polylang
        if (function_exists('pll_current_language')) {
            $lang = pll_current_language('slug');
            if (is_string($lang) && $lang !== '') {
                return $lang;
            }
        }

        // WPML
        if (defined('ICL_LANGUAGE_CODE') && is_string(ICL_LANGUAGE_CODE)) {
            return ICL_LANGUAGE_CODE;
        }

        // WordPress default
        return substr(get_locale(), 0, 2);
    }
}
