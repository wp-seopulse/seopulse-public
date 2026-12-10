<?php

/**
 * Flags total combined keyword density > 5% as spam risk
 *
 * @package SEOPulse\Modules\Content\Checks
 * @since 1.0.0
 */

declare(strict_types=1);

namespace SEOPulse\Modules\Content\Checks;

if (!defined('ABSPATH')) {
    exit;
}

use SEOPulse\Modules\Content\AnalysisRules;
use SEOPulse\Modules\Content\CheckResult;

/**
 * KeywordDensitySpamCheck class
 */
class KeywordDensitySpamCheck implements ContentCheck
{
    public function getName(): string
    {
        return 'keyword_density_spam';
    }

    public function run(AnalysisContext $context): CheckResult
    {
        if (empty($context->focusKeywords) || $context->wordCount === 0) {
            return CheckResult::pass($this->getName(), '');
        }

        $normContent = $context->normalizedTextContent;
        $totalWords  = $context->wordCount;

        $totalDensity = 0;
        foreach ($context->focusKeywords as $kw) {
            $normKw        = AnalysisContext::normalizeForMatch(trim($kw));
            $count         = \SEOPulse\Core\Text\KeywordMatcher::countPhrase($normContent, $normKw, true);
            $totalDensity += ($count / $totalWords) * 100;
        }

        return AnalysisRules::result($this->getName(), $totalDensity > 5.0 ? 'spam' : 'ok', [$totalDensity]);
    }
}
