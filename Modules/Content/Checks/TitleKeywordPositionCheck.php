<?php

/**
 * Checks keyword position in title (bonus if near the beginning)
 *
 * Produces the secondary "keyword_title_position" check.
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
 * TitleKeywordPositionCheck class
 */
class TitleKeywordPositionCheck implements ContentCheck
{
    public function getName(): string
    {
        return 'keyword_title_position';
    }

    public function run(AnalysisContext $context): CheckResult
    {
        if (empty($context->focusKeywords)) {
            return CheckResult::pass($this->getName(), '');
        }

        if (KeywordScoring::perKeyword()) {
            return KeywordScoring::presence($context, $this->getName()) ?? CheckResult::pass($this->getName(), '');
        }

        if (!AnalysisContext::hasAnyKeywordIn($context->title, $context->focusKeywords)) {
            return AnalysisRules::result($this->getName(), 'not_in_title');
        }

        $normTitle = AnalysisContext::normalizeForMatch($context->title);
        $normKw    = AnalysisContext::normalizeForMatch(trim($context->primaryKeyword));
        $pos       = \SEOPulse\Core\Text\KeywordMatcher::positionOf($normTitle, $normKw, true);

        return AnalysisRules::result($this->getName(), $pos >= 0 && $pos < 10 ? 'start' : 'later');
    }
}
