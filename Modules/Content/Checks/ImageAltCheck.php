<?php

/**
 * Checks the alt text of the images of the content: present, not too long, not a file name, and the
 * target keyword in at least one of them (file names: ImageFilenamesCheck, media presence: ContentMediaCheck)
 *
 * The same rules run in the editor (assets/src/shared/analysis/checks.ts): keep both in step.
 *
 * @package SEOPulse\Modules\Content\Checks
 * @since 1.0.0
 */

declare(strict_types=1);

namespace SEOPulse\Modules\Content\Checks;

if (!defined('ABSPATH')) {
    exit();
}

use SEOPulse\Modules\Content\AnalysisRules;
use SEOPulse\Modules\Content\CheckResult;
use SEOPulse\Modules\Content\KeywordScoring;

/**
 * ImageAltCheck class
 */
class ImageAltCheck implements ContentCheck
{
    /** Alt text longer than this (characters) is too long for a screen reader and a search engine. */
    public const MAX_ALT_LENGTH = 125;

    public function getName(): string
    {
        return 'images_alt';
    }

    public function run(AnalysisContext $context): CheckResult
    {
        $images = self::inspect($context->content);

        if ($images['total'] === 0) {
            // No image at all: nothing to say (the media check covers it).
            return CheckResult::pass($this->getName(), '');
        }

        if ($images['missing'] > 0) {
            return AnalysisRules::result($this->getName(), 'missing', [$images['missing']]);
        }

        if ($images['weak'] > 0) {
            return AnalysisRules::result($this->getName(), 'weak', [$images['weak']]);
        }

        if (
            $images['alts'] !== [] &&
            !empty($context->focusKeywords) &&
            !KeywordScoring::perKeyword() &&
            !AnalysisContext::hasAnyKeywordIn(implode(' ', $images['alts']), $context->focusKeywords)
        ) {
            return AnalysisRules::result($this->getName(), 'no_keyword');
        }

        return AnalysisRules::result($this->getName(), 'ok');
    }

    /**
     * What the images of a content say about their alt text.
     *
     * Decorative images (role "presentation" or "none", aria-hidden, or marked decorative in the media
     * options) may have an empty alt text: they are not counted. An <img> without a readable alt text
     * is "missing", whether the attribute is absent or empty ("data-alt" is not an alt text).
     *
     * @return array{total: int, missing: int, weak: int, alts: array<int, string>}
     */
    public static function inspect(string $content): array
    {
        $result = ['total' => 0, 'missing' => 0, 'weak' => 0, 'alts' => []];

        preg_match_all('/<img[^>]+>/i', $content, $matches);

        foreach ($matches[0] as $tag) {
            ++$result['total'];

            $attrs = self::attributes($tag);

            if (self::isDecorative($attrs)) {
                continue;
            }

            $alt = trim($attrs['alt'] ?? '');

            if ($alt === '') {
                ++$result['missing'];
                continue;
            }

            $result['alts'][] = $alt;

            // Too long, or the file name of the image: one weak image, whatever the reason
            $too_long = count(preg_split('//u', $alt, -1, PREG_SPLIT_NO_EMPTY) ?: []) > self::MAX_ALT_LENGTH;

            if ($too_long || self::looksLikeFileName($alt, $attrs['src'] ?? ($attrs['data-src'] ?? ''))) {
                ++$result['weak'];
            }
        }

        return $result;
    }

    /**
     * Attributes of an <img> tag, names in lower case.
     *
     * @return array<string, string>
     */
    private static function attributes(string $tag): array
    {
        $attrs = [];

        if (
            preg_match_all(
                '/([a-zA-Z_:][-a-zA-Z0-9_:.]*)\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'>]+))/',
                $tag,
                $found,
                PREG_SET_ORDER,
            )
        ) {
            foreach ($found as $match) {
                $name = strtolower($match[1]);

                if (!isset($attrs[$name])) {
                    $attrs[$name] = $match[2] . ($match[3] ?? '') . ($match[4] ?? '');
                }
            }
        }

        return $attrs;
    }

    /**
     * @param array<string, string> $attrs
     */
    private static function isDecorative(array $attrs): bool
    {
        $role = strtolower(trim($attrs['role'] ?? ''));

        if ($role === 'presentation' || $role === 'none' || strtolower(trim($attrs['aria-hidden'] ?? '')) === 'true') {
            return true;
        }

        // Media option "decorative image" (server only: the editor cannot know it)
        if (
            ($attrs['alt'] ?? null) !== null &&
            trim($attrs['alt']) === '' &&
            preg_match('/(?:^|\s)wp-image-(\d+)(?:\s|$)/', $attrs['class'] ?? '', $id) &&
            function_exists('get_post_meta')
        ) {
            return (string) get_post_meta((int) $id[1], '_seopulse_image_decorative', true) !== '';
        }

        return false;
    }

    /**
     * Whether an alt text is the file name of the image (or ends like a file name).
     */
    private static function looksLikeFileName(string $alt, string $src): bool
    {
        if (preg_match('/\.(?:jpe?g|png|gif|webp|avif|svg|bmp|tiff?)$/i', $alt)) {
            return true;
        }

        $path = (string) preg_replace('/[?#].*$/', '', $src);
        $base = basename($path);
        $base = (string) preg_replace('/\.[A-Za-z0-9]{2,5}$/', '', $base);
        $base = (string) preg_replace('/(?:-scaled)?(?:-\d+x\d+)?$/', '', $base);

        $norm = static fn(string $text): string => (string) preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower($text));

        return $norm($base) !== '' && $norm($base) === $norm($alt);
    }
}
