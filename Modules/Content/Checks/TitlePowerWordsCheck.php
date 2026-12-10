<?php

/**
 * Suggests a power word in the title (English and French; skipped for other languages).
 *
 * Advisory check: small penalty, never an issue by itself.
 *
 * @package SEOPulse\Modules\Content\Checks
 * @since 1.9.5
 */

declare(strict_types=1);

namespace SEOPulse\Modules\Content\Checks;

if (!defined('ABSPATH')) {
    exit;
}

use SEOPulse\Core\Text\PowerWords;
use SEOPulse\Modules\Content\AnalysisRules;
use SEOPulse\Modules\Content\CheckResult;
use SEOPulse\Modules\I18n\LanguageDetector;

class TitlePowerWordsCheck implements ContentCheck
{
    public function getName(): string
    {
        return 'title_power_words';
    }

    public function run(AnalysisContext $context): CheckResult
    {
        if ($context->title === '') {
            return CheckResult::pass($this->getName(), '');
        }

        /**
         * Turns the "power word in title" check on or off.
         *
         * @since 1.9.5
         * @param bool     $enabled Default true.
         * @param \WP_Post $post    The analysed post.
         */
        if (!apply_filters('seopulse_title_power_words_check_enabled', true, $context->post)) {
            return CheckResult::pass($this->getName(), '');
        }

        $language = strtolower(substr(LanguageDetector::locale((int) $context->post->ID), 0, 2));

        if (!PowerWords::supports($language)) {
            return CheckResult::pass($this->getName(), '');
        }

        $found = PowerWords::findIn($context->title, $language);

        if ($found !== []) {
            return AnalysisRules::result($this->getName(), 'found', [implode(', ', $found)]);
        }

        return AnalysisRules::result($this->getName(), 'none');
    }
}
