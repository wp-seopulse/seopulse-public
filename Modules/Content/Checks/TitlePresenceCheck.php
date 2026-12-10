<?php

/**
 * Checks that the post has a title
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
 * TitlePresenceCheck class
 */
class TitlePresenceCheck implements ContentCheck
{
    public function getName(): string
    {
        return 'title_present';
    }

    public function run(AnalysisContext $context): CheckResult
    {
        return AnalysisRules::result($this->getName(), empty($context->title) ? 'missing' : 'ok');
    }
}
