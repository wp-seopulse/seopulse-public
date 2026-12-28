<?php

/**
 * Suggests a table of contents on long content that has several H2 headings.
 *
 * Secondary, 1 point. Applies only above `toc_min_words` words (default 1000) and from
 * `toc_min_h2` H2 headings (default 3); shorter content gets no message. Turn it off with
 * `add_filter( 'seopulse_toc_check_enabled', '__return_false' )`. Detection: see TocDetector.
 *
 * @package SEOPulse\Modules\Content\Checks
 * @since 1.9.5
 */

declare(strict_types=1);

namespace SEOPulse\Modules\Content\Checks;

if (!defined('ABSPATH')) {
    exit();
}

use SEOPulse\Modules\Content\AnalysisRules;
use SEOPulse\Modules\Content\CheckResult;
use SEOPulse\Modules\Content\TocDetector;

class TableOfContentsCheck implements ContentCheck
{
    public function getName(): string
    {
        return 'table_of_contents';
    }

    public function run(AnalysisContext $context): CheckResult
    {
        if (!apply_filters('seopulse_toc_check_enabled', true, $context->post)) {
            return CheckResult::pass($this->getName(), '');
        }

        $minWords = (int) ($context->config['toc_min_words'] ?? 1000);
        $minH2 = (int) ($context->config['toc_min_h2'] ?? 3);

        if ($context->wordCount < $minWords || (int) $context->headings['h2']['count'] < $minH2) {
            return CheckResult::pass($this->getName(), '');
        }

        $toc = TocDetector::detect((string) $context->post->post_content, $context->content);

        if ($toc['found']) {
            return AnalysisRules::result($this->getName(), 'found');
        }

        return AnalysisRules::result($this->getName(), 'missing', [
            $context->wordCount,
            (int) $context->headings['h2']['count'],
        ]);
    }
}
