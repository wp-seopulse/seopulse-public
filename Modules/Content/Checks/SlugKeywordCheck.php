<?php

/**
 * Checks that focus keyword appears in the post slug/permalink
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
 * SlugKeywordCheck class
 */
class SlugKeywordCheck implements ContentCheck
{
    public function getName(): string
    {
        return 'keyword_in_slug';
    }

    public function run(AnalysisContext $context): CheckResult
    {
        if (empty($context->focusKeywords)) {
            return CheckResult::pass($this->getName(), '');
        }

        if (KeywordScoring::perKeyword()) {
            return KeywordScoring::presence($context, $this->getName()) ?? CheckResult::pass($this->getName(), '');
        }

        $slug = $context->post->post_name;

        if (empty($slug)) {
            return AnalysisRules::result($this->getName(), 'no_slug');
        }

        $normalizedSlug = str_replace(['-', '_'], ' ', $slug);

        return AnalysisRules::result(
            $this->getName(),
            AnalysisContext::hasAnyKeywordIn($normalizedSlug, $context->focusKeywords) ? 'found' : 'missing',
        );
    }
}
