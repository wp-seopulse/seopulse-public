<?php

/**
 * Checks that the images of the content have an alt text (file names: ImageFilenamesCheck, media presence: ContentMediaCheck)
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
 * ImageAltCheck class
 */
class ImageAltCheck implements ContentCheck
{
    public function getName(): string
    {
        return 'images_alt';
    }

    public function run(AnalysisContext $context): CheckResult
    {
        preg_match_all('/<img[^>]+>/i', $context->content, $imgMatches);

        $imagesWithoutAlt = 0;
        foreach ($imgMatches[0] as $imgTag) {
            if (!preg_match('/alt=["\'][^"\']+["\']/i', $imgTag)) {
                ++$imagesWithoutAlt;
            }
        }

        if ($imagesWithoutAlt > 0) {
            return AnalysisRules::result($this->getName(), 'missing', [$imagesWithoutAlt]);
        }

        // No image at all: nothing to say (the media check covers it).
        if ($imgMatches[0] === []) {
            return CheckResult::pass($this->getName(), '');
        }

        return AnalysisRules::result($this->getName(), 'ok');
    }
}
