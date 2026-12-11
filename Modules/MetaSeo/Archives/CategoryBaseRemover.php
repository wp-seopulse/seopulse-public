<?php

/**
 * Removes the "/category/" (and WooCommerce "/product-category/") prefix from term URLs.
 *
 * Off until the owner enables it (setup wizard, "Advanced options" step). When on, the
 * old addresses answer with a 301 to the new ones, so existing links and search results
 * keep working.
 *
 * @package SEOPulse\Modules\MetaSeo\Archives
 * @since 2.1.0
 */

declare(strict_types=1);

namespace SEOPulse\Modules\MetaSeo\Archives;

if (!defined('ABSPATH')) {
    exit;
}

use SEOPulse\Core\Contracts\ExecuteHooks;

final class CategoryBaseRemover implements ExecuteHooks
{
    public const OPTION         = 'seopulse_strip_category_base';
    public const PRODUCT_OPTION = 'seopulse_strip_product_category_base';

    private const REDIRECT_VAR = 'seopulse_term_redirect';

    public function hooks(): void
    {
        add_filter('query_vars', [$this, 'registerQueryVar']);
        add_action('template_redirect', [$this, 'redirectOldAddress'], 1);

        foreach (array_keys($this->active()) as $taxonomy) {
            add_filter($taxonomy . '_rewrite_rules', [$this, 'rewriteRules']);
            add_filter('term_link', [$this, 'stripBase'], 10, 3);

            // A new, renamed or deleted term changes the rules: they are rebuilt on the next request.
            foreach (['created_', 'edited_', 'delete_'] as $prefix) {
                add_action($prefix . $taxonomy, [$this, 'scheduleRulesRefresh']);
            }
        }
    }

    /**
     * Taxonomies whose base is removed, with their current base and query variable.
     *
     * @return array<string, array{base: string, var: string}>
     */
    public function active(): array
    {
        $active = [];

        if (get_option(self::OPTION, false)) {
            $base = trim((string) get_option('category_base', ''), '/');

            $active['category'] = ['base' => '' !== $base ? $base : 'category', 'var' => 'category_name'];
        }

        if (get_option(self::PRODUCT_OPTION, false) && class_exists('WooCommerce')) {
            $permalinks = get_option('woocommerce_permalinks', []);
            $base       = is_array($permalinks) ? trim((string) ($permalinks['category_base'] ?? ''), '/') : '';

            $active['product_cat'] = ['base' => '' !== $base ? $base : 'product-category', 'var' => 'product_cat'];
        }

        return $active;
    }

    /**
     * @param string[] $vars
     * @return string[]
     */
    public function registerQueryVar(array $vars): array
    {
        $vars[] = self::REDIRECT_VAR;

        return $vars;
    }

    /**
     * Rules for every term of the taxonomy, without the base, plus a catch for the old base.
     *
     * @param array<string, string> $rules
     * @return array<string, string>
     */
    public function rewriteRules(array $rules): array
    {
        $taxonomy = str_replace('_rewrite_rules', '', (string) current_filter());
        $config   = $this->active()[ $taxonomy ] ?? null;

        if (null === $config) {
            return $rules;
        }

        $new   = [];
        $terms = get_terms(['taxonomy' => $taxonomy, 'hide_empty' => false]);

        if (is_array($terms)) {
            foreach ($terms as $term) {
                $path = $this->termPath($term, $taxonomy);
                if ('' === $path) {
                    continue;
                }
                $quoted = preg_quote($path, '`');
                $var    = $config['var'];

                $new[ '(' . $quoted . ')/(?:feed/)?(feed|rdf|rss|rss2|atom)/?$' ] = 'index.php?' . $var . '=$matches[1]&feed=$matches[2]';
                $new[ '(' . $quoted . ')/page/?([0-9]{1,})/?$' ]                  = 'index.php?' . $var . '=$matches[1]&paged=$matches[2]';
                $new[ '(' . $quoted . ')/?$' ]                                     = 'index.php?' . $var . '=$matches[1]';
            }
        }

        $new[ preg_quote($config['base'], '`') . '/(.+?)/?$' ] = 'index.php?' . self::REDIRECT_VAR . '=' . $taxonomy . '/$matches[1]';

        return $new + $rules;
    }

    /**
     * @param string $link
     * @param \WP_Term $term
     * @param string $taxonomy
     */
    public function stripBase($link, $term, $taxonomy): string
    {
        $config = $this->active()[ $taxonomy ] ?? null;
        $link   = (string) $link;

        if (null === $config) {
            return $link;
        }

        $home = trailingslashit(home_url());
        $base = trim($config['base'], '/') . '/';

        if (str_starts_with($link, $home . $base)) {
            return $home . substr($link, strlen($home . $base));
        }

        // Home URL with an "index.php/" prefix (almost-pretty permalinks).
        $rewrite = $home . 'index.php/' . $base;
        if (str_starts_with($link, $rewrite)) {
            return $home . 'index.php/' . substr($link, strlen($rewrite));
        }

        return $link;
    }

    public function scheduleRulesRefresh(): void
    {
        delete_option('rewrite_rules');
    }

    public function redirectOldAddress(): void
    {
        $raw = (string) get_query_var(self::REDIRECT_VAR, '');

        if ('' === $raw || !str_contains($raw, '/')) {
            return;
        }

        [$taxonomy, $path] = explode('/', $raw, 2);

        if (!isset($this->active()[ $taxonomy ])) {
            return;
        }

        $target = trailingslashit(home_url()) . trim($path, '/') . '/';

        wp_safe_redirect($target, 301);
        exit;
    }

    private function termPath(\WP_Term $term, string $taxonomy): string
    {
        $slugs = [$term->slug];

        if (is_taxonomy_hierarchical($taxonomy)) {
            foreach (get_ancestors($term->term_id, $taxonomy, 'taxonomy') as $parent_id) {
                $parent = get_term($parent_id, $taxonomy);
                if ($parent instanceof \WP_Term) {
                    array_unshift($slugs, $parent->slug);
                }
            }
        }

        return implode('/', array_map('rawurlencode', $slugs));
    }
}
