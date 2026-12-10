<?php

/**
 * Checks for the presence of lists (ul/ol) in content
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
 * ListUsageCheck class
 */
class ListUsageCheck implements ContentCheck
{
    public function getName(): string
    {
        return 'list_usage';
    }

    public function run(AnalysisContext $context): CheckResult
    {
        if ($context->wordCount < 300) {
            return CheckResult::pass($this->getName(), '');
        }

        $ulCount    = preg_match_all('/<ul[\s>]/i', $context->content);
        $olCount    = preg_match_all('/<ol[\s>]/i', $context->content);
        $totalLists = $ulCount + $olCount;

        return $totalLists === 0
            ? AnalysisRules::result($this->getName(), 'none')
            : AnalysisRules::result($this->getName(), 'ok', [$totalLists]);
    }
}
