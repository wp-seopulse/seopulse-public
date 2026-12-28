<?php

/**
 * Keyword checks, one result per focus keyword
 *
 * The content checks answer for the keywords as a whole ("is any of them in the title?"). This class
 * answers for each keyword on its own, with the same outcome codes as the checks (see AnalysisRules),
 * so a secondary keyword that is missing from the title shows even when the primary one is there.
 * The browser has the same function (assets/src/shared/analysis/keywordBreakdown.ts).
 *
 * @package SEOPulse\Modules\Content
 * @since 1.9.5
 */

declare(strict_types=1);

namespace SEOPulse\Modules\Content;

if (!defined('ABSPATH')) {
    exit();
}

use SEOPulse\Core\Text\KeywordMatcher;
use SEOPulse\Modules\Content\Checks\AnalysisContext;

/**
 * KeywordBreakdown class
 */
final class KeywordBreakdown
{
    /** Checks that answer once per keyword, in display order. */
    public const CHECKS = [
        'keyword_in_title',
        'keyword_title_position',
        'keyword_in_headings',
        'keyword_in_content',
        'keyword_in_intro',
        'keyword_in_slug',
        'keyword_density',
    ];

    /** @var \WeakMap<AnalysisContext, array{codes: array<int, array<string, string>>, densities: array<int, float>}>|null */
    private static ?\WeakMap $memo = null;

    /**
     * Outcome code of each per-keyword check, for each focus keyword (same order as the keywords).
     * A check that does not apply (no first paragraph, no words) has no entry.
     *
     * @return array<int, array<string, string>>
     */
    public static function forContext(AnalysisContext $context): array
    {
        return self::compute($context)['codes'];
    }

    /**
     * The code of one check for each keyword (null where the check does not apply to that keyword).
     *
     * @return array<int, ?string>
     */
    public static function codesFor(AnalysisContext $context, string $check): array
    {
        return array_map(static fn(array $codes): ?string => $codes[$check] ?? null, self::compute($context)['codes']);
    }

    /**
     * Density of each keyword in percent, unrounded (empty when the content has no words).
     *
     * @return array<int, float>
     */
    public static function densities(AnalysisContext $context): array
    {
        return self::compute($context)['densities'];
    }

    /**
     * @return array{codes: array<int, array<string, string>>, densities: array<int, float>}
     */
    private static function compute(AnalysisContext $context): array
    {
        self::$memo ??= new \WeakMap();
        if (isset(self::$memo[$context])) {
            return self::$memo[$context];
        }

        $normTitle = AnalysisContext::normalizeForMatch($context->title);
        $slug = (string) $context->post->post_name;
        $spacedSlug = str_replace(['-', '_'], ' ', $slug);
        $config = $context->config;
        $rows = [];
        $densities = [];

        foreach ($context->focusKeywords as $keyword) {
            $keyword = (string) $keyword;
            $codes = [];

            if (AnalysisContext::hasKeywordInNormalized($normTitle, $keyword)) {
                $codes['keyword_in_title'] = 'found';
                $pos = KeywordMatcher::positionOf($normTitle, AnalysisContext::normalizeForMatch(trim($keyword)), true);
                $codes['keyword_title_position'] = $pos >= 0 && $pos < 10 ? 'start' : 'later';
            } else {
                $codes['keyword_in_title'] = 'missing';
                $codes['keyword_title_position'] = 'not_in_title';
            }

            $inHeadings = false;
            foreach ($context->headings['h2']['texts'] as $h2Text) {
                if (AnalysisContext::hasKeywordIn((string) $h2Text, $keyword)) {
                    $inHeadings = true;
                    break;
                }
            }
            $codes['keyword_in_headings'] = $inHeadings ? 'found' : 'missing';
            $codes['keyword_in_content'] = AnalysisContext::hasKeywordIn($context->textContent, $keyword)
                ? 'found'
                : 'missing';

            if ($context->firstParagraphText !== '') {
                $codes['keyword_in_intro'] = AnalysisContext::hasKeywordIn($context->firstParagraphText, $keyword)
                    ? 'found'
                    : 'missing';
            }

            if (empty($slug)) {
                $codes['keyword_in_slug'] = 'no_slug';
            } else {
                $codes['keyword_in_slug'] = AnalysisContext::hasKeywordIn($spacedSlug, $keyword) ? 'found' : 'missing';
            }

            if ($context->wordCount > 0) {
                $count = KeywordMatcher::countPhrase(
                    $context->normalizedTextContent,
                    AnalysisContext::normalizeForMatch(trim($keyword)),
                    true,
                );
                $density = ($count / $context->wordCount) * 100;
                $densities[] = $density;
                if ($density < $config['keyword_density_min']) {
                    $codes['keyword_density'] = 'low';
                } elseif ($density > $config['keyword_density_max']) {
                    $codes['keyword_density'] = 'high';
                } else {
                    $codes['keyword_density'] = 'optimal';
                }
            }

            $rows[] = $codes;
        }

        return self::$memo[$context] = ['codes' => $rows, 'densities' => $densities];
    }
}
