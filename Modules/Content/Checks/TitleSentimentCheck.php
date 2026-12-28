<?php

/**
 * Suggests an emotional tone in the title (positive or negative), from a small word list.
 *
 * Advisory check, weight 1 point. Method and limits: see SentimentLexicon. A negative tone is
 * accepted, only a title with no emotional word at all is flagged. English and French only; other
 * languages are skipped. Turn the check off with
 * `add_filter( 'seopulse_title_sentiment_check_enabled', '__return_false' )`.
 *
 * @package SEOPulse\Modules\Content\Checks
 * @since 1.9.5
 */

declare(strict_types=1);

namespace SEOPulse\Modules\Content\Checks;

if (!defined('ABSPATH')) {
    exit();
}

use SEOPulse\Core\Text\SentimentLexicon;
use SEOPulse\Modules\Content\AnalysisRules;
use SEOPulse\Modules\Content\CheckResult;
use SEOPulse\Modules\I18n\LanguageDetector;

class TitleSentimentCheck implements ContentCheck
{
    public function getName(): string
    {
        return 'title_sentiment';
    }

    public function run(AnalysisContext $context): CheckResult
    {
        if ($context->title === '') {
            return CheckResult::pass($this->getName(), '');
        }

        /**
         * Turns the "emotional tone of the title" check on or off.
         *
         * @since 1.9.5
         * @param bool     $enabled Default true.
         * @param \WP_Post $post    The analysed post.
         */
        if (!apply_filters('seopulse_title_sentiment_check_enabled', true, $context->post)) {
            return CheckResult::pass($this->getName(), '');
        }

        $language = LanguageDetector::locale((int) $context->post->ID);

        if (!SentimentLexicon::supports($language)) {
            return CheckResult::pass($this->getName(), '');
        }

        $tone = SentimentLexicon::analyze($context->title, $language);

        return AnalysisRules::result(
            $this->getName(),
            in_array($tone['tone'], ['positive', 'negative', 'mixed'], true) ? $tone['tone'] : 'none',
        );
    }
}
