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
    exit;
}

use SEOPulse\Modules\MetaSeo\Engine\ContextBag;
use SEOPulse\Modules\MetaSeo\Engine\MetaEngine;
use SEOPulse\Services\ImageAltFiller;
use WP_HTML_Tag_Processor;
use WP_Post;

/**
 * ImageSeoRenderer class
 *
 * Fills the `alt` and `title` attributes that are empty, using the formats of
 * the Image SEO settings (template variables such as `%%image.name%%`). An
 * existing alt text or title is never overwritten.
 */
final class ImageSeoRenderer
{
    private const GLOBAL_OPTION = 'seopulse_meta_seo_global';

    /** @var array<string, mixed>|null */
    private ?array $settings = null;

    private ?MetaEngine $engine = null;

    /** @var array<int, array{alt: string, title: string}> Resolved values per attachment */
    private array $resolved = [];

    /**
     * Registers the hooks (nothing is added when Image SEO is disabled).
     */
    public function hooks(): void
    {
        $settings = $this->getSettings();

        if (empty($settings['enable_image_seo'])) {
            return;
        }

        add_filter('wp_get_attachment_image_attributes', [$this, 'filterAttachmentAttributes'], 10, 2);
        add_filter('wp_content_img_tag', [$this, 'filterContentImage'], 10, 3);

        // Renaming twice is harmless: a file name that is already clean is left as is
        if (!empty($settings['image_auto_rename'])) {
            add_filter('wp_handle_upload_prefilter', [new ImageAltFiller(), 'rename_on_upload']);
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
        if (is_admin() || !$attachment instanceof WP_Post) {
            return $attr;
        }

        $values = $this->resolveValues($attachment);

        if (trim((string) ($attr['alt'] ?? '')) === '' && $values['alt'] !== '') {
            $attr['alt'] = $values['alt'];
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

        if ($attachmentId < 1 || is_admin() || !class_exists('WP_HTML_Tag_Processor')) {
            return $image;
        }

        $attachment = get_post((int) $attachmentId);

        if (!$attachment instanceof WP_Post || $attachment->post_type !== 'attachment') {
            return $image;
        }

        $values    = $this->resolveValues($attachment);
        $processor = new WP_HTML_Tag_Processor($image);

        if (!$processor->next_tag('img')) {
            return $image;
        }

        if (trim((string) $processor->get_attribute('alt')) === '' && $values['alt'] !== '') {
            $processor->set_attribute('alt', $values['alt']);
        }

        if (trim((string) $processor->get_attribute('title')) === '' && $values['title'] !== '') {
            $processor->set_attribute('title', $values['title']);
        }

        return $processor->get_updated_html();
    }

    /**
     * Resolves the alt and title formats for an attachment.
     *
     * @return array{alt: string, title: string}
     */
    private function resolveValues(WP_Post $attachment): array
    {
        if (isset($this->resolved[ $attachment->ID ])) {
            return $this->resolved[ $attachment->ID ];
        }

        $settings = $this->getSettings();
        $context  = new ContextBag('singular', null, null, null, null, 1, 1, ['attachment' => $attachment]);

        return $this->resolved[ $attachment->ID ] = [
            'alt'   => $this->resolveFormat((string) ($settings['image_alt_format'] ?? ''), $context),
            'title' => $this->resolveFormat((string) ($settings['image_title_format'] ?? ''), $context),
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
            $option         = get_option(self::GLOBAL_OPTION, []);
            $this->settings = is_array($option) ? $option : [];
        }

        return $this->settings;
    }
}
