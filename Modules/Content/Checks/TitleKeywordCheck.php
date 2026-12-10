<?php

/**
 * Checks that the focus keyword appears in the title, and its position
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
 * TitleKeywordCheck class
 */
class TitleKeywordCheck implements ContentCheck
{
    public function getName(): string
    {
        return 'keyword_in_title';
    }

    public function run(AnalysisContext $context): CheckResult
    {
        if (empty($context->focusKeywords)) {
            return CheckResult::pass($this->getName(), '');
        }

        if (KeywordScoring::perKeyword()) {
            return KeywordScoring::presence($context, $this->getName()) ?? CheckResult::pass($this->getName(), '');
        }

        $found = AnalysisContext::hasAnyKeywordIn($context->title, $context->focusKeywords);

        return AnalysisRules::result($this->getName(), $found ? 'found' : 'missing', [$context->primaryKeyword]);
    }
}
