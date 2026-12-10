<?php

/**
 * Checks that the focus keyword appears in at least one H2 heading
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
use SEOPulse\Modules\Content\KeywordScoring;

/**
 * HeadingKeywordCheck class
 */
class HeadingKeywordCheck implements ContentCheck
{
    public function getName(): string
    {
        return 'keyword_in_headings';
    }

    public function run(AnalysisContext $context): CheckResult
    {
        if (empty($context->focusKeywords)) {
            return CheckResult::pass($this->getName(), '');
        }

        if (KeywordScoring::perKeyword()) {
            return KeywordScoring::presence($context, $this->getName()) ?? CheckResult::pass($this->getName(), '');
        }

        foreach ($context->headings['h2']['texts'] as $h2Text) {
            if (AnalysisContext::hasAnyKeywordIn($h2Text, $context->focusKeywords)) {
                return AnalysisRules::result($this->getName(), 'found');
            }
        }

        return AnalysisRules::result($this->getName(), 'missing');
    }
}
