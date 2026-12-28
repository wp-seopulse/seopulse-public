<?php

/**
 * Checks that the images of the content have descriptive file names (server side: it reads the image URLs)
 *
 * Split from ImageAltCheck in 1.9.5 so that the alt text check can also run in the editor.
 *
 * @package SEOPulse\Modules\Content\Checks
 * @since 1.0.0
 */

declare(strict_types=1);

namespace SEOPulse\Modules\Content\Checks;

if (!defined('ABSPATH')) {
    exit();
}

use SEOPulse\Modules\Content\CheckResult;

/**
 * ImageFilenamesCheck class
 */
class ImageFilenamesCheck implements ContentCheck
{
    /**
     * Patterns for non-descriptive filenames
     */
    private const BAD_FILENAME_PATTERN = '/^((IMG|DSC|DSCN|DSCF|Screenshot|Capture)[\s_\-]?\d|(Screenshot|Capture)[\s_\-]d.?ecran|(image|photo|picture|unnamed|untitled|file|download|media)[\s_\-]?\d*$)/i';

    public function getName(): string
    {
        return 'image_filenames';
    }

    public function run(AnalysisContext $context): CheckResult
    {
        preg_match_all('/<img[^>]+>/i', $context->content, $imgMatches);

        $imageCount = count($imgMatches[0]);
        $nonDescriptiveFilenames = 0;

        foreach ($imgMatches[0] as $imgTag) {
            if (preg_match('/src=["\']([^"\']+)["\']/i', $imgTag, $srcMatch)) {
                $filename = pathinfo(wp_parse_url($srcMatch[1], PHP_URL_PATH) ?? '', PATHINFO_FILENAME);
                if (preg_match(self::BAD_FILENAME_PATTERN, $filename)) {
                    ++$nonDescriptiveFilenames;
                }
            }
        }

        if ($nonDescriptiveFilenames > 0) {
            return CheckResult::warning(
                $this->getName(),
                /* translators: %d: number of images with non-descriptive filenames */
                sprintf(__('%d image(s) with non-descriptive filename', 'seopulse'), $nonDescriptiveFilenames),
                3,
                [],
                [
                    [
                        'type' => 'image_filenames',
                        'priority' => 'low',
                        'message' => sprintf(
                            /* translators: %d: number of images with non-descriptive filenames */
                            _n(
                                '%d image has a non-descriptive filename (e.g. IMG_001, Screenshot).',
                                '%d images have non-descriptive filenames (e.g. IMG_001, Screenshot).',
                                $nonDescriptiveFilenames,
                                'seopulse',
                            ),
                            $nonDescriptiveFilenames,
                        ),
                        'action' => __(
                            'Rename image files with descriptive, keyword-rich names before uploading',
                            'seopulse',
                        ),
                        'estimated_impact' => 3,
                    ],
                ],
            );
        }

        if ($imageCount > 0) {
            return CheckResult::pass($this->getName(), __('All image filenames are descriptive', 'seopulse'));
        }

        return CheckResult::pass($this->getName(), '');
    }
}
