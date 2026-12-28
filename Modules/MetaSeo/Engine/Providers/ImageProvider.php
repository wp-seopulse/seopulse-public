<?php

/**
 * Image variable provider (image.*).
 *
 * @package SEOPulse\Modules\MetaSeo\Engine\Providers
 * @since 1.9.2
 */

declare(strict_types=1);

namespace SEOPulse\Modules\MetaSeo\Engine\Providers;

if (!defined('ABSPATH')) {
    exit();
}

use SEOPulse\Modules\MetaSeo\Engine\ContextBag;
use SEOPulse\Modules\MetaSeo\Engine\VariableDefinition;
use SEOPulse\Modules\MetaSeo\Engine\VariableProviderInterface;

/**
 * ImageProvider — resolves image.* variables for an attachment.
 *
 * The attachment is the context post when it is an attachment, or the
 * `attachment` extra of the context (WP_Post or ID).
 */
final class ImageProvider implements VariableProviderInterface
{
    private const VARIABLES = ['name', 'filename', 'title', 'caption', 'description', 'alt', 'parent_title'];

    public function supports(string $variable): bool
    {
        return in_array($variable, self::VARIABLES, true);
    }

    public function resolve(string $variable, ContextBag $context): ?string
    {
        $attachment = $this->getAttachment($context);

        if (!$attachment) {
            return '';
        }

        return match ($variable) {
            'name' => $this->humanize($this->getFilename($attachment)),
            'filename' => $this->getFilename($attachment),
            'title' => $attachment->post_title,
            'caption' => $attachment->post_excerpt,
            'description' => $attachment->post_content,
            'alt' => (string) get_post_meta($attachment->ID, '_wp_attachment_image_alt', true),
            'parent_title' => $attachment->post_parent ? get_the_title($attachment->post_parent) : '',
            default => null,
        };
    }

    public function getDefinitions(): array
    {
        return [
            new VariableDefinition(
                'name',
                __('Image name (humanized file name)', 'seopulse'),
                'Blue Running Shoes',
                'image',
            ),
            new VariableDefinition(
                'filename',
                __('Image file name without extension', 'seopulse'),
                'blue-running-shoes',
                'image',
            ),
            new VariableDefinition('title', __('Image title', 'seopulse'), 'Blue running shoes', 'image'),
            new VariableDefinition('caption', __('Image caption', 'seopulse'), 'Our best seller', 'image'),
            new VariableDefinition(
                'description',
                __('Image description', 'seopulse'),
                'Side view of the shoes',
                'image',
            ),
            new VariableDefinition('alt', __('Current alternative text', 'seopulse'), 'Blue running shoes', 'image'),
            new VariableDefinition(
                'parent_title',
                __('Title of the post the image is attached to', 'seopulse'),
                'Running shoes',
                'image',
            ),
        ];
    }

    private function getAttachment(ContextBag $context): ?\WP_Post
    {
        $extra = $context->getExtra('attachment');

        if ($extra instanceof \WP_Post) {
            return $extra;
        }

        if (is_numeric($extra)) {
            $post = get_post((int) $extra);

            return $post && $post->post_type === 'attachment' ? $post : null;
        }

        $post = $context->getPost();

        return $post && $post->post_type === 'attachment' ? $post : null;
    }

    private function getFilename(\WP_Post $attachment): string
    {
        $file = get_attached_file($attachment->ID);

        return $file ? pathinfo(basename($file), PATHINFO_FILENAME) : '';
    }

    private function humanize(string $slug): string
    {
        $text = trim((string) preg_replace('/[\s_-]+/', ' ', $slug));

        return $text === '' ? '' : ucwords($text);
    }
}
