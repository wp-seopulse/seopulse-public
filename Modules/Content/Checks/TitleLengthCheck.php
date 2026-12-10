<?php

/**
 * Checks title length against configured thresholds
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
 * TitleLengthCheck class
 */
class TitleLengthCheck implements ContentCheck
{
    public function getName(): string
    {
        return 'title_length';
    }

    public function run(AnalysisContext $context): CheckResult
    {
        $length = mb_strlen($context->title);

        if ($length === 0) {
            return CheckResult::pass($this->getName(), '');
        }

        $config = $context->config;

        if ($length < $config['title_min_length']) {
            $code = 'short';
        } elseif ($length > $config['title_max_length']) {
            $code = 'long';
        } elseif ($length >= $config['title_optimal_min'] && $length <= $config['title_optimal_max']) {
            $code = 'optimal';
        } else {
            $code = 'acceptable';
        }

        return AnalysisRules::result($this->getName(), $code, [$length]);
    }
}
