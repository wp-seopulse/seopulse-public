<?php

/**
 * Reads what a page really prints for search engines: title, description, robots, canonical, Open Graph,
 * headings and structured data. Pure: it takes the HTML of the page and returns plain arrays.
 *
 * @package SEOPulse\Modules\MetaSeo\RenderedCheck
 * @since   2.0.0
 */

declare(strict_types=1);

namespace SEOPulse\Modules\MetaSeo\RenderedCheck;

if (!defined('ABSPATH')) {
    exit;
}

final class HeadParser
{
    /** Signatures other SEO plugins leave in the page. */
    private const OTHER_PLUGINS = [
        'Yoast SEO'    => 'yoast seo',
        'Rank Math'    => 'rank math',
        'SEOPress'     => 'seopress',
        'All in One SEO' => 'all in one seo',
        'The SEO Framework' => 'the seo framework',
    ];

    /**
     * @return array{
     *   titles:list<string>, descriptions:list<string>, robots:list<string>, canonicals:list<string>,
     *   og:array<string,list<string>>, twitter:array<string,list<string>>, h1:int, lang:string,
     *   json_ld:int, json_ld_invalid:int, other_plugins:list<string>
     * }
     */
    public static function parse(string $html): array
    {
        $out = [
            'titles'          => [],
            'descriptions'    => [],
            'robots'          => [],
            'canonicals'      => [],
            'og'              => [],
            'twitter'         => [],
            'h1'              => 0,
            'lang'            => '',
            'json_ld'         => 0,
            'json_ld_invalid' => 0,
            'other_plugins'   => [],
        ];

        if ('' === trim($html) || !class_exists(\DOMDocument::class)) {
            return $out;
        }

        $previous = libxml_use_internal_errors(true);
        $dom      = new \DOMDocument();
        $dom->loadHTML('<?xml encoding="utf-8" ?>' . $html, LIBXML_NOWARNING | LIBXML_NOERROR | LIBXML_COMPACT);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $xpath = new \DOMXPath($dom);

        $out['lang'] = (string) $xpath->evaluate('string(/html/@lang)');

        foreach ($xpath->query('//head/title | //title[not(ancestor::svg)]') ?: [] as $node) {
            $text = self::clean((string) $node->textContent);
            if ('' !== $text && !in_array($text, $out['titles'], true)) {
                $out['titles'][] = $text;
            }
        }
        // Two <title> elements with the same text are still two elements: count them.
        $titleCount = (int) $xpath->evaluate('count(//head/title)');
        if ($titleCount > count($out['titles'])) {
            $out['titles'] = array_pad($out['titles'], $titleCount, $out['titles'][0] ?? '');
        }

        foreach ($xpath->query('//meta[@name or @property]') ?: [] as $meta) {
            /** @var \DOMElement $meta */
            $name    = strtolower(trim($meta->getAttribute('name') ?: $meta->getAttribute('property')));
            $content = self::clean($meta->getAttribute('content'));

            if ('description' === $name) {
                $out['descriptions'][] = $content;
            } elseif ('robots' === $name || 'googlebot' === $name) {
                $out['robots'][] = strtolower($content);
            } elseif (str_starts_with($name, 'og:')) {
                $out['og'][ substr($name, 3) ][] = $content;
            } elseif (str_starts_with($name, 'twitter:')) {
                $out['twitter'][ substr($name, 8) ][] = $content;
            }
        }

        foreach ($xpath->query('//link[@href]') ?: [] as $link) {
            /** @var \DOMElement $link */
            $rel = preg_split('/\s+/', strtolower(trim($link->getAttribute('rel')))) ?: [];
            if (in_array('canonical', $rel, true)) {
                $out['canonicals'][] = trim($link->getAttribute('href'));
            }
        }

        $out['h1'] = (int) $xpath->evaluate('count(//body//h1)');

        foreach ($xpath->query('//script[@type="application/ld+json"]') ?: [] as $script) {
            ++$out['json_ld'];
            json_decode((string) $script->textContent);
            if (JSON_ERROR_NONE !== json_last_error()) {
                ++$out['json_ld_invalid'];
            }
        }

        // The signature is a comment in the head: look at the first part of the page only.
        $head = strtolower(substr($html, 0, 30000));
        foreach (self::OTHER_PLUGINS as $label => $needle) {
            if (str_contains($head, '<!-- ') && preg_match('/<!--[^>]*' . preg_quote($needle, '/') . '[^>]*-->/', $head)) {
                $out['other_plugins'][] = $label;
            }
        }

        return $out;
    }

    private static function clean(string $value): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    }
}
