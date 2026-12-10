<?php

/**
 * Checks H2 presence, H1-in-content, and heading hierarchy
 *
 * Produces multiple named checks: has_h2_headings, no_h1_in_content, heading_hierarchy.
 * Returns the most severe result; extra checks are bundled as data.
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
 * HeadingStructureCheck class
 */
class HeadingStructureCheck implements ContentCheck
{
    public function getName(): string
    {
        return 'has_h2_headings';
    }

    public function run(AnalysisContext $context): CheckResult
    {
        $headings = $context->headings;
        $minH2    = (int) $context->config['min_h2_count'];
        $h2Count  = (int) $headings['h2']['count'];

        if ($h2Count === 0 && $context->wordCount > 300) {
            $code = 'none';
        } elseif ($h2Count >= $minH2) {
            $code = 'ok';
        } else {
            $code = 'few';
        }

        $main            = AnalysisRules::result($this->getName(), $code, [$h2Count], [], [$minH2]);
        $penalty         = $main->penalty;
        $issues          = $main->issues;
        $recommendations = $main->recommendations;
        $extraChecks     = [];

        $h1Count = (int) $headings['h1']['count'];
        $h1      = $h1Count > 0
            ? AnalysisRules::result('no_h1_in_content', 'multiple', [$h1Count])
            : AnalysisRules::result('no_h1_in_content', 'none');

        $penalty        += $h1->penalty;
        $issues          = array_merge($issues, $h1->issues);
        $recommendations = array_merge($recommendations, $h1->recommendations);
        $extraChecks[]   = ['name' => 'no_h1_in_content', 'status' => $h1->status, 'message' => $h1->message];

        $hierarchy = AnalysisRules::result('heading_hierarchy', self::isHeadingStructureValid($headings['structure']) ? 'ok' : 'bad');

        $penalty        += $hierarchy->penalty;
        $issues          = array_merge($issues, $hierarchy->issues);
        $recommendations = array_merge($recommendations, $hierarchy->recommendations);
        $extraChecks[]   = ['name' => 'heading_hierarchy', 'status' => $hierarchy->status, 'message' => $hierarchy->message];

        return new CheckResult(
            $this->getName(),
            $main->status,
            $main->message,
            $penalty,
            $issues,
            $recommendations,
            ['extra_checks' => $extraChecks],
        );
    }

    private static function isHeadingStructureValid(array $structure): bool
    {
        if (empty($structure)) {
            return true;
        }

        $previousLevel = 1;
        foreach ($structure as $heading) {
            if ($heading['level'] > $previousLevel + 1) {
                return false;
            }
            $previousLevel = $heading['level'];
        }

        return true;
    }
}
