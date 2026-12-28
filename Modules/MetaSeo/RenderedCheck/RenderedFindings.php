<?php

/**
 * Compares what a page prints with what SEOPulse means it to print, and tells what is wrong.
 *
 * Pure (no WordPress call besides translation): it takes the parsed page, the response facts and the
 * expected head, and returns a list of findings.
 *
 * @package SEOPulse\Modules\MetaSeo\RenderedCheck
 * @since   2.0.0
 */

declare(strict_types=1);

namespace SEOPulse\Modules\MetaSeo\RenderedCheck;

if (!defined('ABSPATH')) {
    exit();
}

final class RenderedFindings
{
    public const ERROR = 'error';
    public const WARNING = 'warning';
    public const OK = 'ok';

    /**
     * @param array<string,mixed> $page Output of HeadParser::parse().
     * @param array{status:int,location:string,x_robots:string} $response What the server answered.
     * @param array{title?:string,description?:string,robots?:string,canonical?:string} $expected Head SEOPulse builds.
     * @return list<array{id:string,level:string,message:string}>
     */
    public static function evaluate(array $page, array $response, array $expected): array
    {
        $f = [];
        $add = static function (string $id, string $level, string $message) use (&$f): void {
            $f[] = ['id' => $id, 'level' => $level, 'message' => $message];
        };

        $status = $response['status'];

        if ($status >= 300 && $status < 400) {
            $add(
                'status',
                self::WARNING,
                sprintf(
                    /* translators: 1: HTTP code, 2: destination address */
                    __(
                        'The address answers with a redirect (%1$d) to %2$s. The checks below were not run on that page.',
                        'seopulse',
                    ),
                    $status,
                    '' !== $response['location'] ? $response['location'] : '?',
                ),
            );

            return $f;
        }

        if (200 !== $status) {
            $add(
                'status',
                self::ERROR,
                sprintf(
                    /* translators: %d: HTTP code */
                    __('The page answers with the code %d, not 200.', 'seopulse'),
                    $status,
                ),
            );

            return $f;
        }

        if (preg_match('/\b(noindex|none)\b/i', $response['x_robots'])) {
            $add(
                'x_robots',
                self::ERROR,
                __(
                    'The server sends an X-Robots-Tag header with noindex: search engines will not index this page.',
                    'seopulse',
                ),
            );
        }

        // ── Title ──
        $titles = $page['titles'];
        if ([] === $titles) {
            $add('title', self::ERROR, __('The page prints no <title>.', 'seopulse'));
        } elseif (count($titles) > 1) {
            $add(
                'title',
                self::ERROR,
                __('The page prints more than one <title>. The theme or another plugin adds its own.', 'seopulse'),
            );
        } elseif (self::differs($titles[0], $expected['title'] ?? '')) {
            $add(
                'title',
                self::WARNING,
                sprintf(
                    /* translators: %s: title printed */
                    __(
                        'The printed title is not the one SEOPulse builds: "%s". The theme or another plugin changes it.',
                        'seopulse',
                    ),
                    $titles[0],
                ),
            );
        } else {
            $add('title', self::OK, __('The title is the one SEOPulse builds.', 'seopulse'));
        }

        // ── Description ──
        $descriptions = array_values(array_filter($page['descriptions'], static fn($d) => '' !== $d));
        if ([] === $descriptions) {
            if ('' !== ($expected['description'] ?? '')) {
                $add(
                    'description',
                    self::ERROR,
                    __('SEOPulse has a meta description for this page but the page does not print one.', 'seopulse'),
                );
            } else {
                $add('description', self::WARNING, __('The page has no meta description.', 'seopulse'));
            }
        } elseif (count($page['descriptions']) > 1) {
            $add(
                'description',
                self::ERROR,
                __('The page prints more than one meta description. Search engines pick one of them.', 'seopulse'),
            );
        } elseif (self::differs($descriptions[0], $expected['description'] ?? '')) {
            $add(
                'description',
                self::WARNING,
                __('The printed meta description is not the one SEOPulse builds.', 'seopulse'),
            );
        } else {
            $add('description', self::OK, __('The meta description is the one SEOPulse builds.', 'seopulse'));
        }

        // ── Robots ──
        $printedNoindex = self::hasToken($page['robots'], 'noindex');
        $expectedNoindex = false !== stripos($expected['robots'] ?? '', 'noindex');
        if ($printedNoindex && !$expectedNoindex) {
            $add(
                'robots',
                self::ERROR,
                __(
                    'The page prints noindex but SEOPulse does not ask for it. A theme setting, "Discourage search engines" or another plugin blocks indexing.',
                    'seopulse',
                ),
            );
        } elseif (!$printedNoindex && $expectedNoindex) {
            $add(
                'robots',
                self::ERROR,
                __(
                    'SEOPulse asks for noindex but the page does not print it: something overrides the robots tag.',
                    'seopulse',
                ),
            );
        } elseif (count($page['robots']) > 1) {
            $add('robots', self::WARNING, __('The page prints several robots meta tags.', 'seopulse'));
        } else {
            $add(
                'robots',
                self::OK,
                $printedNoindex
                    ? __('The page is set to noindex, as expected.', 'seopulse')
                    : __('The page can be indexed.', 'seopulse'),
            );
        }

        // ── Canonical ──
        $canonicals = $page['canonicals'];
        if ([] === $canonicals) {
            $add('canonical', self::WARNING, __('The page prints no canonical address.', 'seopulse'));
        } elseif (count($canonicals) > 1) {
            $add('canonical', self::ERROR, __('The page prints more than one canonical address.', 'seopulse'));
        } elseif (
            '' !== ($expected['canonical'] ?? '') &&
            rtrim($canonicals[0], '/') !== rtrim((string) $expected['canonical'], '/')
        ) {
            $add(
                'canonical',
                self::WARNING,
                sprintf(
                    /* translators: %s: canonical address printed */
                    __('The canonical address printed (%s) is not the one SEOPulse builds.', 'seopulse'),
                    $canonicals[0],
                ),
            );
        } else {
            $add('canonical', self::OK, __('The canonical address is the one SEOPulse builds.', 'seopulse'));
        }

        // ── Open Graph ──
        $missing = array_values(
            array_filter(['title', 'description', 'image'], static fn($k) => empty($page['og'][$k])),
        );
        if ([] !== $missing) {
            $add(
                'og',
                self::WARNING,
                sprintf(
                    /* translators: %s: list of tags */
                    __('Open Graph tags missing: %s.', 'seopulse'),
                    implode(', ', array_map(static fn($k) => 'og:' . $k, $missing)),
                ),
            );
        } else {
            $add('og', self::OK, __('The Open Graph title, description and image are printed.', 'seopulse'));
        }

        // ── Headings ──
        if (0 === $page['h1']) {
            $add('h1', self::WARNING, __('The page has no H1 heading.', 'seopulse'));
        } elseif ($page['h1'] > 1) {
            $add(
                'h1',
                self::WARNING,
                sprintf(
                    /* translators: %d: number of H1 */
                    __('The page has %d H1 headings. One is the usual choice.', 'seopulse'),
                    $page['h1'],
                ),
            );
        }

        // ── Structured data ──
        if ($page['json_ld_invalid'] > 0) {
            $add(
                'json_ld',
                self::ERROR,
                sprintf(
                    /* translators: %d: number of invalid blocks */
                    _n(
                        '%d structured data block is not valid JSON.',
                        '%d structured data blocks are not valid JSON.',
                        $page['json_ld_invalid'],
                        'seopulse',
                    ),
                    $page['json_ld_invalid'],
                ),
            );
        } elseif (0 === $page['json_ld']) {
            $add('json_ld', self::WARNING, __('The page prints no structured data (JSON-LD).', 'seopulse'));
        }

        // ── Another SEO plugin ──
        if ([] !== $page['other_plugins']) {
            $add(
                'other_plugins',
                self::WARNING,
                sprintf(
                    /* translators: %s: plugin names */
                    __(
                        'The page carries the signature of another SEO plugin (%s). Two plugins printing the same tags cause the conflicts above.',
                        'seopulse',
                    ),
                    implode(', ', $page['other_plugins']),
                ),
            );
        }

        return $f;
    }

    /** Two texts differ when they are not the same once spaces and case are set aside. An unknown expectation never differs. */
    private static function differs(string $printed, string $expected): bool
    {
        if ('' === trim($expected)) {
            return false;
        }

        $norm = static fn(string $v): string => mb_strtolower(
            trim((string) preg_replace('/\s+/u', ' ', html_entity_decode($v, ENT_QUOTES | ENT_HTML5, 'UTF-8'))),
        );

        return $norm($printed) !== $norm($expected);
    }

    /** @param list<string> $values */
    private static function hasToken(array $values, string $token): bool
    {
        foreach ($values as $value) {
            if (in_array($token, preg_split('/[\s,]+/', $value) ?: [], true)) {
                return true;
            }
        }

        return false;
    }
}
