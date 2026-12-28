<?php

/**
 * Checks that the content has media: images, video, audio or an embed (map, social post…).
 *
 * Replaces the former "has_images" part of ImageAltCheck, which only looked at <img> tags. Alt text
 * and file names stay in ImageAltCheck; this check only asks whether there is any media at all.
 *
 * Weight: 6 points when there is no media. More than a title tweak (1 point): media keep readers on
 * the page, break up long text, and make the page eligible for image and video results. Less than
 * a missing alt text on every image (8) or a too-short content (up to 20): a page can rank well
 * without media, so this is a nudge and not a blocker.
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
use SEOPulse\Modules\Content\MediaInventory;

class ContentMediaCheck implements ContentCheck
{
    public const PENALTY = 6;

    public function getName(): string
    {
        return 'content_media';
    }

    public function run(AnalysisContext $context): CheckResult
    {
        if (
            !apply_filters(
                'seopulse_content_media_check_enabled',
                $context->post->post_type !== 'attachment',
                $context->post,
            )
        ) {
            return CheckResult::pass($this->getName(), '');
        }

        $media = MediaInventory::count($context->content);
        $required = max(1, (int) ($context->config['min_media'] ?? ($context->config['min_images'] ?? 1)));
        $data = ['media' => $media];

        if ($media['total'] >= $required) {
            return AnalysisRules::result($this->getName(), 'ok', [$this->summary($media)], $data);
        }

        if ($media['total'] === 0) {
            return AnalysisRules::result($this->getName(), 'none', [], $data);
        }

        return AnalysisRules::result($this->getName(), 'few', [$this->summary($media), $required], $data);
    }

    /**
     * @param array{images:int, videos:int, audio:int, embeds:int, galleries:int, total:int} $media
     */
    private function summary(array $media): string
    {
        $plurals = AnalysisRules::plurals();
        $parts = [];

        foreach (['images' => 'image', 'videos' => 'video', 'audio' => 'audio', 'embeds' => 'embed'] as $key => $name) {
            if ($media[$key] > 0) {
                $parts[] = AnalysisRules::fill($plurals[$name], [$media[$key]]);
            }
        }

        return implode(', ', $parts);
    }
}
