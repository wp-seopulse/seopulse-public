<?php

/**
 * Checks for excessively long sentences (readability)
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
 * SentenceLengthCheck class
 */
class SentenceLengthCheck implements ContentCheck
{
    private const MAX_WORDS_PER_SENTENCE  = 25;
    private const LONG_SENTENCE_THRESHOLD = 0.25; // 25% of sentences too long triggers warning

    public function getName(): string
    {
        return 'sentence_length';
    }

    public function run(AnalysisContext $context): CheckResult
    {
        $text = $context->textContent;

        if (mb_strlen($text) < 10) {
            return CheckResult::pass($this->getName(), '');
        }

        $sentences = preg_split('/[.!?]+/', $text, -1, PREG_SPLIT_NO_EMPTY);
        $sentences = array_filter($sentences, fn ($s) => \SEOPulse\Core\Text\Words::count(trim($s)) > 2);
        $total     = count($sentences);

        if ($total === 0) {
            return CheckResult::pass($this->getName(), '');
        }

        $longSentences = 0;
        foreach ($sentences as $sentence) {
            if (\SEOPulse\Core\Text\Words::count(trim($sentence)) > self::MAX_WORDS_PER_SENTENCE) {
                ++$longSentences;
            }
        }

        if ($longSentences / $total > self::LONG_SENTENCE_THRESHOLD) {
            return AnalysisRules::result($this->getName(), 'long', [$longSentences, $total]);
        }

        return AnalysisRules::result($this->getName(), 'ok');
    }
}
