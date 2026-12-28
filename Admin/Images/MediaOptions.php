<?php

/**
 * Per-media image options, shown where a media is edited (media window and attachment page):
 * decorative image, replacement alt text, left out of the sitemap, kept out of renames.
 *
 * @package SEOPulse\Admin\Images
 * @since 2.1.1
 */

declare(strict_types=1);

namespace SEOPulse\Admin\Images;

if (!defined('ABSPATH')) {
    exit();
}

use SEOPulse\Core\Contracts\ExecuteHooksAdmin;
use SEOPulse\Services\ImageMediaOptions;
use WP_Post;

/**
 * MediaOptions class
 */
class MediaOptions implements ExecuteHooksAdmin
{
    public const META_DECORATIVE = ImageMediaOptions::DECORATIVE;

    public const META_ALT_OVERRIDE = ImageMediaOptions::ALT_OVERRIDE;

    public const META_NO_SITEMAP = ImageMediaOptions::NO_SITEMAP;

    public const META_NO_RENAME = ImageMediaOptions::NO_RENAME;

    private const NONCE_ACTION = 'seopulse_media_options';

    private const NONCE_NAME = 'seopulse_media_options_nonce';

    private const MARKER = 'seopulse_media_options';

    public function hooks(): void
    {
        // Media window
        add_filter('attachment_fields_to_edit', [$this, 'add_fields'], 10, 2);
        add_filter('attachment_fields_to_save', [$this, 'save_fields'], 10, 2);

        // Attachment page
        add_action('add_meta_boxes_attachment', [$this, 'add_meta_box']);
        add_action('edit_attachment', [$this, 'save_meta_box']);
    }

    /**
     * Whether the options apply to a media: images only.
     */
    protected function is_image(int $attachment_id): bool
    {
        return function_exists('wp_attachment_is_image') && wp_attachment_is_image($attachment_id);
    }

    /**
     * The fields of the media window.
     *
     * @param array<string, mixed> $form_fields Fields
     * @param WP_Post $post Media
     *
     * @return array<string, mixed>
     */
    public function add_fields($form_fields, $post): array
    {
        $form_fields = is_array($form_fields) ? $form_fields : [];

        if (!($post instanceof WP_Post) || !$this->is_image((int) $post->ID)) {
            return $form_fields;
        }

        $form_fields['seopulse_image_options'] = [
            'label' => __('SEOPulse', 'seopulse'),
            'input' => 'html',
            'html' => $this->fields_html((int) $post->ID, 'attachments[' . (int) $post->ID . ']'),
        ];

        return $form_fields;
    }

    /**
     * Saves the fields of the media window.
     *
     * @param array<string, mixed> $post Media data
     * @param array<string, mixed> $attachment Submitted fields
     *
     * @return array<string, mixed>
     */
    public function save_fields($post, $attachment): array
    {
        $post = is_array($post) ? $post : [];
        $attachment = is_array($attachment) ? $attachment : [];
        $id = (int) ($post['ID'] ?? 0);

        // Only when the form of the options was part of the submission
        if ($id > 0 && !empty($attachment[self::MARKER]) && current_user_can('edit_post', $id)) {
            ImageMediaOptions::save($id, $this->read($attachment));
        }

        return $post;
    }

    public function add_meta_box($post = null): void
    {
        if ($post instanceof WP_Post && !$this->is_image((int) $post->ID)) {
            return;
        }

        add_meta_box(
            'seopulse-image-options',
            __('SEOPulse image options', 'seopulse'),
            [$this, 'render_meta_box'],
            'attachment',
            'side',
            'default',
        );
    }

    public function render_meta_box($post): void
    {
        if (!($post instanceof WP_Post)) {
            return;
        }

        wp_nonce_field(self::NONCE_ACTION, self::NONCE_NAME);

        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped where built
        echo $this->fields_html((int) $post->ID, 'seopulse_media');
    }

    public function save_meta_box($attachment_id): void
    {
        $attachment_id = (int) $attachment_id;

        // phpcs:disable WordPress.Security.NonceVerification.Missing -- the nonce is checked on the next line
        $nonce = isset($_POST[self::NONCE_NAME])
            ? sanitize_text_field(wp_unslash((string) $_POST[self::NONCE_NAME]))
            : '';

        if (
            $attachment_id <= 0 ||
            $nonce === '' ||
            !wp_verify_nonce($nonce, self::NONCE_ACTION) ||
            !current_user_can('edit_post', $attachment_id) ||
            !$this->is_image($attachment_id)
        ) {
            return;
        }

        // phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- validated by the callee.
        $submitted =
            isset($_POST['seopulse_media']) && is_array($_POST['seopulse_media'])
                ? wp_unslash($_POST['seopulse_media'])
                : [];
        // phpcs:enable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
        // phpcs:enable

        if (!empty($submitted[self::MARKER])) {
            ImageMediaOptions::save($attachment_id, $this->read($submitted));
        }
    }

    /**
     * @param array<string, mixed> $submitted
     *
     * @return array<string, mixed>
     */
    private function read(array $submitted): array
    {
        return [
            'decorative' => !empty($submitted['decorative']),
            'no_sitemap' => !empty($submitted['no_sitemap']),
            'no_rename' => !empty($submitted['no_rename']),
            'alt_override' => isset($submitted['alt_override']) ? (string) $submitted['alt_override'] : '',
        ];
    }

    /**
     * The form fields, named under $prefix.
     */
    private function fields_html(int $attachment_id, string $prefix): string
    {
        $name = static fn(string $field): string => esc_attr($prefix . '[' . $field . ']');

        $checkbox = static function (string $field, string $label, bool $checked) use ($name): string {
            return '<label style="display:block;margin:2px 0">' .
                '<input type="checkbox" name="' .
                $name($field) .
                '" value="1"' .
                ($checked ? ' checked' : '') .
                '> ' .
                esc_html($label) .
                '</label>';
        };

        $html = '<input type="hidden" name="' . $name(self::MARKER) . '" value="1">';
        $html .= $checkbox(
            'decorative',
            __('Decorative image (empty alt text on purpose)', 'seopulse'),
            ImageMediaOptions::is_decorative($attachment_id),
        );
        $html .=
            '<label style="display:block;margin:6px 0 2px">' .
            esc_html__('Replacement alt text', 'seopulse') .
            '</label>';
        $html .=
            '<input type="text" class="widefat" name="' .
            $name('alt_override') .
            '" value="' .
            esc_attr((string) get_post_meta($attachment_id, self::META_ALT_OVERRIDE, true)) .
            '">';
        $html .=
            '<p class="description" style="margin:2px 0 6px">' .
            esc_html__('Shown on the site instead of the alt text of the library.', 'seopulse') .
            '</p>';
        $html .= $checkbox(
            'no_sitemap',
            __('Leave out of the sitemap', 'seopulse'),
            ImageMediaOptions::no_sitemap($attachment_id),
        );
        $html .= $checkbox(
            'no_rename',
            __('Keep this file name', 'seopulse'),
            ImageMediaOptions::no_rename($attachment_id),
        );

        return $html;
    }
}
