<?php

/**
 * Suggests a number in the title (lists, quantities attract more clicks).
 *
 * Advisory check, weight 1 point: a number in a title is a click-through habit, not a ranking
 * factor, so it must never outweigh a real content problem. Digits and numbers written out in
 * French or English count. A year on its own does not: it is reported as "only a year".
 * Turn the check off with `add_filter( 'seopulse_title_number_check_enabled', '__return_false' )`.
 *
 * @package SEOPulse\Modules\Content\Checks
 * @since 1.9.5
 */

declare(strict_types=1);

namespace SEOPulse\Modules\Content\Checks;

if (!defined('ABSPATH')) {
    exit;
}

use SEOPulse\Core\Text\TitleNumbers;
use SEOPulse\Modules\Content\AnalysisRules;
use SEOPulse\Modules\Content\CheckResult;
use SEOPulse\Modules\I18n\LanguageDetector;

class TitleNumberCheck implements ContentCheck
{
    public function getName(): string
    {
        return 'title_number';
    }

    public function run(AnalysisContext $context): CheckResult
    {
        if ($context->title === '') {
            // Handled by TitlePresenceCheck.
            return CheckResult::pass($this->getName(), '');
        }

        /**
         * Turns the "number in title" check on or off.
         *
         * @since 1.9.5
         * @param bool     $enabled Default true.
         * @param \WP_Post $post    The analysed post.
         */
        if (!apply_filters('seopulse_title_number_check_enabled', true, $context->post)) {
            return CheckResult::pass($this->getName(), '');
        }

        $language = LanguageDetector::locale((int) $context->post->ID);
        $numbers  = TitleNumbers::analyze($context->title, $language);

        if ($numbers['yearOnly']) {
            return AnalysisRules::result($this->getName(), 'year_only');
        }

        return AnalysisRules::result($this->getName(), $numbers['found'] ? 'found' : 'none');
    }
}
