<?php

/**
 * Warns when the focus keywords are already the target of other contents (cannibalisation).
 *
 * Only a conflict on the main keyword with another content's main keyword counts as an error
 * (6 points, high priority); any other overlap is a warning that costs nothing. Nothing is said
 * while the keyword index is still being built, so a site is never told "unique" by mistake.
 * Turn the check off with `add_filter( 'seopulse_keyword_unique_check_enabled', '__return_false' )`.
 *
 * @package SEOPulse\Modules\Content\Checks
 * @since 1.9.5
 */

declare(strict_types=1);

namespace SEOPulse\Modules\Content\Checks;

if (!defined('ABSPATH')) {
    exit();
}

use SEOPulse\Modules\I18n\FocusKeywordLocalization;
use SEOPulse\Modules\I18n\LanguageDetector;
use SEOPulse\Modules\Content\CheckResult;
use SEOPulse\Modules\Content\KeywordIndex;
use SEOPulse\Modules\Content\KeywordUsageFinder;

class KeywordUniqueCheck implements ContentCheck
{
    public const PENALTY = 6;

    public function getName(): string
    {
        return 'keyword_unique';
    }

    public function run(AnalysisContext $context): CheckResult
    {
        if ($context->primaryKeyword === '') {
            return CheckResult::pass($this->getName(), '');
        }

        /**
         * Turns the "keyword already used" check on or off.
         *
         * @since 1.9.5
         * @param bool     $enabled Default true.
         * @param \WP_Post $post    The analysed post.
         */
        if (!apply_filters('seopulse_keyword_unique_check_enabled', true, $context->post) || !KeywordIndex::isReady()) {
            return CheckResult::pass($this->getName(), '');
        }

        $postId = (int) $context->post->ID;
        $found = KeywordUsageFinder::forSite()->find(
            $postId,
            $context->focusKeywords,
            FocusKeywordLocalization::meta_key(LanguageDetector::for_post($postId)),
            KeywordUsageFinder::translationsOf($postId),
        );

        if (!$found['warnings']) {
            return CheckResult::pass(
                $this->getName(),
                __('The focus keywords are not used by other contents', 'seopulse'),
            );
        }

        $names = [];
        foreach ($found['results'] as $result) {
            foreach ($result['conflicts'] as $conflict) {
                $names[$conflict['id']] = $conflict['title'];
            }
        }

        $namesText =
            $names !== []
                ? sprintf(
                    /* translators: %s: titles of the other contents */
                    __('Already targeted by: %s.', 'seopulse'),
                    implode(' · ', array_slice(array_values($names), 0, 5)),
                )
                : __('The other contents using it are not editable by you.', 'seopulse');

        if ($found['blocking']) {
            return CheckResult::error(
                $this->getName(),
                __('The main focus keyword is already the main keyword of another content', 'seopulse'),
                self::PENALTY,
                [
                    [
                        'type' => 'keyword_cannibalization',
                        'severity' => 'high',
                        'message' => __('Several contents compete for the same main keyword', 'seopulse'),
                    ],
                ],
                [
                    [
                        'type' => 'keyword_unique',
                        'priority' => 'high',
                        'message' =>
                            $namesText .
                            ' ' .
                            __('Contents competing for one keyword can hurt each other in search results.', 'seopulse'),
                        'action' => __('Choose a different main keyword, or merge the contents', 'seopulse'),
                        'estimated_impact' => self::PENALTY,
                    ],
                ],
                ['results' => $found['results']],
            );
        }

        return CheckResult::warning(
            $this->getName(),
            __('Some focus keywords are also used by other contents', 'seopulse'),
            0,
            [],
            [
                [
                    'type' => 'keyword_unique',
                    'priority' => 'low',
                    'message' =>
                        $namesText .
                        ' ' .
                        __('Check that these contents do not target the same search intent.', 'seopulse'),
                    'action' => __('Review the keywords of these contents', 'seopulse'),
                    'estimated_impact' => 1,
                ],
            ],
            ['results' => $found['results']],
        );
    }
}
