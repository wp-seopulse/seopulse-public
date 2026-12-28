<?php

/**
 * Detects a table of contents in a post.
 *
 * Three ways, in this order: a known block in the stored content, a known shortcode in the stored
 * content, a known CSS class in the rendered HTML. As a last resort, a list of at least three links
 * that point to headings of the same content counts too, which covers plugins that are not in the
 * lists. The lists are a starting point, not an exhaustive catalogue: extend them with the
 * `seopulse_toc_markers` filter.
 *
 * @package SEOPulse\Modules\Content
 * @since 1.9.5
 */

declare(strict_types=1);

namespace SEOPulse\Modules\Content;

if (!defined('ABSPATH')) {
    exit();
}

final class TocDetector
{
    /** Minimum links to headings of the page for the generic detection. */
    private const MIN_ANCHOR_LINKS = 3;

    /**
     * @return array{blocks: list<string>, shortcodes: list<string>, classes: list<string>}
     */
    public static function markers(): array
    {
        $markers = [
            'blocks' => [
                'seopulse/toc',
                'core/table-of-contents',
                'rank-math/toc-block',
                'yoast-seo/table-of-contents',
                'aioseo/table-of-contents',
                'kadence/tableofcontents',
                'uagb/table-of-contents',
                'ub/table-of-contents-block',
            ],
            'shortcodes' => ['toc', 'ez-toc', 'lwptoc', 'table-of-contents'],
            'classes' => [
                'wp-block-seopulse-toc',
                'wp-block-table-of-contents',
                'ez-toc-container',
                'toc_container',
                'lwptoc',
                'wp-block-rank-math-toc-block',
                'yoast-table-of-contents',
                'kb-table-of-contents',
                'uagb-toc__wrap',
                'ub_table-of-contents',
                'wp-block-aioseo-table-of-contents',
                'table-of-contents',
            ],
        ];

        /**
         * Known table-of-contents blocks, shortcodes and CSS classes.
         *
         * @since 1.9.5
         * @param array{blocks: string[], shortcodes: string[], classes: string[]} $markers
         */
        $filtered = apply_filters('seopulse_toc_markers', $markers);

        foreach ($markers as $key => $default) {
            $list =
                is_array($filtered) && isset($filtered[$key]) && is_array($filtered[$key]) ? $filtered[$key] : $default;
            $markers[$key] = array_values(
                array_filter(array_map('strval', $list), static fn(string $v): bool => $v !== ''),
            );
        }

        return $markers;
    }

    /**
     * @param string $stored   post_content as stored (blocks comments, shortcodes).
     * @param string $rendered Content after the_content.
     * @return array{found: bool, via: string}
     */
    public static function detect(string $stored, string $rendered): array
    {
        $markers = self::markers();

        foreach ($markers['blocks'] as $block) {
            if (
                str_contains($stored, '<!-- wp:' . $block) ||
                str_contains($stored, '<!-- wp:' . str_replace('core/', '', $block))
            ) {
                return ['found' => true, 'via' => 'block'];
            }
        }

        foreach ($markers['shortcodes'] as $shortcode) {
            if (
                preg_match('/\[' . preg_quote($shortcode, '/') . '(?:\s[^\]]*)?\]/i', $stored . "\n" . $rendered) === 1
            ) {
                return ['found' => true, 'via' => 'shortcode'];
            }
        }

        foreach ($markers['classes'] as $class) {
            if (
                preg_match('/class=["\'][^"\']*(?<![\w-])' . preg_quote($class, '/') . '(?![\w-])/i', $rendered) ===
                    1 ||
                preg_match('/\bid=["\']' . preg_quote($class, '/') . '["\']/i', $rendered) === 1
            ) {
                return ['found' => true, 'via' => 'class'];
            }
        }

        if (self::headingLinks($rendered) >= self::MIN_ANCHOR_LINKS) {
            return ['found' => true, 'via' => 'links'];
        }

        return ['found' => false, 'via' => ''];
    }

    /**
     * Number of in-page links whose target is a heading of the same content.
     */
    private static function headingLinks(string $html): int
    {
        if (preg_match_all('/<h[1-6]\b[^>]*\bid=["\']([^"\']+)["\']/i', $html, $ids) < 1) {
            return 0;
        }

        $count = 0;
        if (preg_match_all('/<a\b[^>]*\bhref=["\']#([^"\']+)["\']/i', $html, $links)) {
            foreach ($links[1] as $target) {
                if (in_array($target, $ids[1], true)) {
                    ++$count;
                }
            }
        }

        return $count;
    }
}
