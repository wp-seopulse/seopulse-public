<?php

/**
 * Checks average keyword density across all focus keywords
 *
 * @package SEOPulse\Modules\Content\Checks
 * @since 1.0.0
 */

declare(strict_types=1);

namespace SEOPulse\Modules\Content\Checks;

if (!defined('ABSPATH')) {
    exit();
}

use SEOPulse\Modules\Content\AnalysisRules;
use SEOPulse\Modules\Content\CheckResult;
use SEOPulse\Modules\Content\KeywordScoring;

/**
 * KeywordDensityCheck class
 */
class KeywordDensityCheck implements ContentCheck
{
    public function getName(): string
    {
        return 'keyword_density';
    }

    public function run(AnalysisContext $context): CheckResult
    {
        if (empty($context->focusKeywords)) {
            return CheckResult::pass($this->getName(), '');
        }

        if (KeywordScoring::perKeyword()) {
            return KeywordScoring::density($context) ?? CheckResult::pass($this->getName(), '');
        }

        $totalWords = $context->wordCount;
        if ($totalWords === 0) {
            return CheckResult::pass($this->getName(), '');
        }

        $normContent = $context->normalizedTextContent;

        $densities = [];
        foreach ($context->focusKeywords as $kw) {
            $normKw = AnalysisContext::normalizeForMatch(trim($kw));
            $count = \SEOPulse\Core\Text\KeywordMatcher::countPhrase($normContent, $normKw, true);
            $densities[] = ($count / $totalWords) * 100;
        }

        $avgDensity = count($densities) > 0 ? array_sum($densities) / count($densities) : 0;
        $config = $context->config;

        if ($avgDensity < $config['keyword_density_min']) {
            return AnalysisRules::result(
                $this->getName(),
                'low',
                [$avgDensity],
                [],
                [$avgDensity, $config['keyword_density_min']],
            );
        }

        if ($avgDensity > $config['keyword_density_max']) {
            return AnalysisRules::result($this->getName(), 'high', [$avgDensity]);
        }

        return AnalysisRules::result($this->getName(), 'optimal', [$avgDensity]);
    }
}
