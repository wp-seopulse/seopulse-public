<?php

/**
 * Basic readability score using Flesch-Kincaid reading ease
 *
 * @package SEOPulse\Modules\Content\Checks
 * @since 1.0.0
 */

declare(strict_types=1);

namespace SEOPulse\Modules\Content\Checks;

if (!defined('ABSPATH')) {
    exit;
}

use SEOPulse\Core\Text\Readability\Metrics;
use SEOPulse\Modules\Content\AnalysisRules;
use SEOPulse\Modules\Content\CheckResult;
use SEOPulse\Modules\Content\ReadabilityLanguage;

/**
 * ReadabilityCheck class
 *
 * The quick readability test of the content analysis: the formula and the syllable rules of the language of the
 * content (the same engine as the readability module). A language without a profile gets no test here: the check is
 * silent, and the readability module says that readability is not available.
 */
class ReadabilityCheck implements ContentCheck
{
    public function getName(): string
    {
        return 'readability';
    }

    public function run(AnalysisContext $context): CheckResult
    {
        if ($context->wordCount < 50) {
            return CheckResult::pass($this->getName(), '');
        }

        $profile = ReadabilityLanguage::profileFor($context->post);

        // No rules for this language: no score, and nothing to say here (see ReadabilityAnalyzer).
        if (null === $profile) {
            return CheckResult::pass($this->getName(), '');
        }

        $score = Metrics::score(Metrics::stats($context->textContent, $profile), $profile);

        if (null === $score) {
            return CheckResult::pass($this->getName(), '');
        }

        if ($score < $profile->bands['error']) {
            $code = 'very_difficult';
        } elseif ($score < $profile->bands['warning']) {
            $code = 'difficult';
        } else {
            $code = 'good';
        }

        return AnalysisRules::result($this->getName(), $code, [$profile->formulaName(), $score, $profile->target()]);
    }
}
