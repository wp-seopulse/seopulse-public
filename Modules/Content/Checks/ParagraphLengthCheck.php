<?php

/**
 * Checks for excessively long paragraphs (readability)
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
 * ParagraphLengthCheck class
 */
class ParagraphLengthCheck implements ContentCheck
{
    private const MAX_WORDS_PER_PARAGRAPH = 150;

    public function getName(): string
    {
        return 'paragraph_length';
    }

    public function run(AnalysisContext $context): CheckResult
    {
        if ($context->paragraphCount === 0) {
            return CheckResult::pass($this->getName(), '');
        }

        preg_match_all('/<p[^>]*>(.*?)<\/p>/is', $context->content, $matches);

        $longParagraphs = 0;
        foreach ($matches[1] as $paraHtml) {
            $text = wp_strip_all_tags($paraHtml);
            if (\SEOPulse\Core\Text\Words::count($text) > self::MAX_WORDS_PER_PARAGRAPH) {
                ++$longParagraphs;
            }
        }

        return $longParagraphs > 0
            ? AnalysisRules::result($this->getName(), 'long', [$longParagraphs])
            : AnalysisRules::result($this->getName(), 'ok');
    }
}
