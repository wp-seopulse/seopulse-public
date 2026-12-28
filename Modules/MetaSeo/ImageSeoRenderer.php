<?php

/**
 * Image SEO — applies the alt / title formats and the auto rename of the
 * "Image SEO" settings (Titles & Metas).
 *
 * @package SEOPulse\Modules\MetaSeo
 * @since 1.9.2
 */

declare(strict_types=1);

namespace SEOPulse\Modules\MetaSeo;

if (!defined('ABSPATH')) {
    exit();
}

use SEOPulse\Modules\MetaSeo\Engine\ContextBag;
use SEOPulse\Core\Traits\FocusKeywordTrait;
use SEOPulse\Modules\MetaSeo\Engine\MetaEngine;
use SEOPulse\Services\ImageAltCache;
use SEOPulse\Services\ImageAltFiller;
use SEOPulse\Services\ImageAltResolver;
use SEOPulse\Services\ImageMediaOptions;
use SEOPulse\Services\ImageSettings;
use WP_HTML_Tag_Processor;
use WP_Post;

/**
 * ImageSeoRenderer class
 *
 * Fills the `alt` and `title` attributes that are empty. An existing alt text
 * or title is never overwritten. An empty alt gets, in this order:
 *
 * 1. the alt text saved in the media library;
 * 2. the alt format of the Image SEO settings (variables such as `%%image.name%%`);
 * 3. the target keyword of the post that shows the image, when that option is on.
 *
 * The title gets the title format. Decorative images (role="presentation" or
 * aria-hidden) are left alone.
 *
 * Per-media options come first and work even when the formats are off: an image marked decorative
 * always gets an empty alt text, and a replacement alt text is shown instead of the library one.
 */
final class ImageSeoRenderer
{
    use FocusKeywordTrait;

    /** @var array<string, mixed>|null */
    private ?array $settings = null;

    private ?MetaEngine $engine = null;

    private ?ImageAltResolver $resolver = null;

    private ?ImageAltCache $cache = null;

    /** @var array<int, array{alt: string, title: string}> Resolved values per attachment */
    private array $resolved = [];

    /**
     * Registers the hooks (nothing is added when Image SEO is disabled).
     */
    public function hooks(): void
    {
        $settings = $this->getSettings();

        // Always on: the options of a media apply whatever the formats
        add_filter('wp_get_attachment_image_attributes', [$this, 'filterAttachmentAttributes'], 10, 2);
        add_filter('wp_content_img_tag', [$this, 'filterContentImage'], 10, 3);

        if (empty($settings['enable_image_seo'])) {
            return;
        }

        // Renaming twice is harmless: a file name that is already clean is left as is
        if (!empty($settings['image_auto_rename'])) {
            $filler = new ImageAltFiller();

            // Media screen ("upload") and block editor / REST API ("sideload")
            add_filter('wp_handle_upload_prefilter', [$filler, 'rename_on_upload']);
            add_filter('wp_handle_sideload_prefilter', [$filler, 'rename_on_upload']);
        }
    }

    /**
     * Fills empty alt / title of images printed by wp_get_attachment_image().
     *
     * @param array<string, string> $attr Image attributes.
     * @param WP_Post $attachment Attachment post.
     *
     * @return array<string, string>
     */
    public function filterAttachmentAttributes(array $attr, $attachment): array
    {
        if (is_admin() || !($attachment instanceof WP_Post)) {
            return $attr;
        }

        // Options of the media
        if (ImageMediaOptions::is_decorative($attachment->ID)) {
            $attr['alt'] = '';

            return $attr;
        }

        $override = ImageMediaOptions::alt_override($attachment->ID);

        if ($override !== '') {
            $attr['alt'] = $override;
        }

        if (!$this->enabled()) {
            return $attr;
        }

        $values = $this->resolveValues($attachment);

        if (trim((string) ($attr['alt'] ?? '')) === '' && !$this->isDecorativeAttributes($attr)) {
            $alt = $values['alt'] !== '' ? $values['alt'] : $this->thumbnailKeyword($attachment->ID);

            if ($alt !== '') {
                $attr['alt'] = $alt;
            }
        }

        if (trim((string) ($attr['title'] ?? '')) === '' && $values['title'] !== '') {
            $attr['title'] = $values['title'];
        }

        return $attr;
    }

    /**
     * Fills empty alt / title of images found in the post content.
     *
     * @param string $image The `<img>` tag.
     * @param string $context Filter context.
     * @param int $attachmentId Attachment ID (0 when unknown).
     */
    public function filterContentImage($image, $context = '', $attachmentId = 0): string
    {
        $image = (string) $image;

        if (is_admin() || !class_exists('WP_HTML_Tag_Processor')) {
            return $image;
        }

        $values = ['alt' => '', 'title' => ''];
        $attachment = (int) $attachmentId > 0 ? get_post((int) $attachmentId) : null;
        $known = $attachment instanceof WP_Post && $attachment->post_type === 'attachment';
        $decorative = $known && ImageMediaOptions::is_decorative($attachment->ID);
        $override = $known ? ImageMediaOptions::alt_override($attachment->ID) : '';

        if ($known && $this->enabled() && !$decorative) {
            $values = $this->resolveValues($attachment);
        }

        // Nothing to apply: no option on this media, and the formats are off or have nothing for it
        if (
            !$decorative &&
            $override === '' &&
            (!$this->enabled() || ($values === ['alt' => '', 'title' => ''] && !$this->keywordAltEnabled()))
        ) {
            return $image;
        }

        $processor = new WP_HTML_Tag_Processor($image);

        if (!$processor->next_tag('img')) {
            return $image;
        }

        if ($decorative) {
            $processor->set_attribute('alt', '');

            return $processor->get_updated_html();
        }

        if ($override !== '') {
            $processor->set_attribute('alt', $override);
        }

        if (!$this->enabled()) {
            return $processor->get_updated_html();
        }

        if (trim((string) $processor->get_attribute('alt')) === '' && !$this->isDecorativeTag($processor)) {
            $alt = $values['alt'] !== '' ? $values['alt'] : $this->contentKeyword();

            if ($alt !== '') {
                $processor->set_attribute('alt', $alt);
            }
        }

        if ($values['title'] !== '' && trim((string) $processor->get_attribute('title')) === '') {
            $processor->set_attribute('title', $values['title']);
        }

        return $processor->get_updated_html();
    }

    /**
     * Target keyword for the featured image of the post being displayed.
     */
    private function thumbnailKeyword(int $attachmentId): string
    {
        if (!$this->keywordAltEnabled()) {
            return '';
        }

        $post = get_post();

        if (!($post instanceof WP_Post) || (int) get_post_thumbnail_id($post) !== $attachmentId) {
            return '';
        }

        return $this->mainKeyword($post);
    }

    /**
     * Target keyword for an image shown in the content of the post being displayed.
     */
    private function contentKeyword(): string
    {
        if (!$this->keywordAltEnabled()) {
            return '';
        }

        $post = get_post();

        return $post instanceof WP_Post ? $this->mainKeyword($post) : '';
    }

    private function enabled(): bool
    {
        return !empty($this->getSettings()['enable_image_seo']);
    }

    private function keywordAltEnabled(): bool
    {
        return !empty($this->getSettings()['image_alt_from_keyword']);
    }

    private function mainKeyword(WP_Post $post): string
    {
        if ($post->post_type === 'attachment') {
            return '';
        }

        $keywords = $this->get_focus_keywords($post);

        return $keywords === [] ? '' : trim((string) $keywords[0]);
    }

    /**
     * @param array<string, mixed> $attr
     */
    private function isDecorativeAttributes(array $attr): bool
    {
        return ($attr['role'] ?? '') === 'presentation' || ($attr['aria-hidden'] ?? '') === 'true';
    }

    private function isDecorativeTag(WP_HTML_Tag_Processor $processor): bool
    {
        return $processor->get_attribute('role') === 'presentation' ||
            $processor->get_attribute('aria-hidden') === 'true';
    }

    /**
     * Resolves the alt and title formats for an attachment.
     *
     * @return array{alt: string, title: string}
     */
    private function resolveValues(WP_Post $attachment): array
    {
        if (isset($this->resolved[$attachment->ID])) {
            return $this->resolved[$attachment->ID];
        }

        $settings = $this->getSettings();

        $this->resolver ??= new ImageAltResolver();
        $this->cache ??= new ImageAltCache();

        $altFormat = (string) ($settings['image_alt_format'] ?? '');
        $titleFormat = (string) ($settings['image_title_format'] ?? '');
        $signature = $this->cache->signature($attachment, $altFormat, $titleFormat);
        $built = $this->cache->get($attachment->ID, $signature);

        if ($built === null) {
            $context = new ContextBag('singular', null, null, null, null, 1, 1, ['attachment' => $attachment]);
            $built = [
                'alt' => $this->resolveFormat($altFormat, $context),
                'title' => $this->resolveFormat($titleFormat, $context),
            ];

            $this->cache->set($attachment->ID, $signature, $built);
        }

        // The alt saved in the library is read each time: it can change without the attachment being saved
        $libraryAlt = $this->resolver->library_alt($attachment->ID);

        return $this->resolved[$attachment->ID] = [
            'alt' => $libraryAlt !== '' ? $libraryAlt : $built['alt'],
            'title' => $built['title'],
        ];
    }

    private function resolveFormat(string $format, ContextBag $context): string
    {
        $format = trim($format);

        if ($format === '') {
            return '';
        }

        $this->engine ??= MetaEngine::shared();

        return trim(sanitize_text_field($this->engine->resolve($format, $context, 'raw')));
    }

    /**
     * @return array<string, mixed>
     */
    private function getSettings(): array
    {
        if ($this->settings === null) {
            $this->settings = ImageSettings::display_flat();
        }

        return $this->settings;
    }
}
