<?php

/**
 * Media library (list view): "Alt text" column, sort on it and a bulk action
 * that fills the missing alt text.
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
use SEOPulse\Services\ImageAltFiller;
use WP_Post;
use WP_Query;

/**
 * MediaLibraryAlt class
 */
class MediaLibraryAlt implements ExecuteHooksAdmin
{
    public const COLUMN = 'seopulse_alt';

    public const BULK_ACTION = 'seopulse_fill_alt';

    private const ALT_KEY = '_wp_attachment_image_alt';

    private ?ImageAltFiller $filler = null;

    /**
     * Registers admin hooks.
     */
    public function hooks(): void
    {
        add_filter('manage_media_columns', [$this, 'add_column']);
        add_action('manage_media_custom_column', [$this, 'render_column'], 10, 2);
        add_filter('manage_upload_sortable_columns', [$this, 'sortable_columns']);
        add_action('pre_get_posts', [$this, 'sort_by_alt']);
        add_filter('bulk_actions-upload', [$this, 'add_bulk_action']);
        add_filter('handle_bulk_actions-upload', [$this, 'handle_bulk_action'], 10, 3);
        add_action('admin_notices', [$this, 'bulk_notice']);
        add_action('admin_enqueue_scripts', [$this, 'enqueue_styles']);
    }

    /**
     * Adds the "Alt text" column after the title.
     *
     * @param array<string, string> $columns Media list columns
     *
     * @return array<string, string>
     */
    public function add_column($columns): array
    {
        $columns = is_array($columns) ? $columns : [];
        $new = [];

        foreach ($columns as $key => $label) {
            $new[$key] = $label;

            if ($key === 'title') {
                $new[self::COLUMN] = __('Alt text', 'seopulse');
            }
        }

        if (!isset($new[self::COLUMN])) {
            $new[self::COLUMN] = __('Alt text', 'seopulse');
        }

        return $new;
    }

    /**
     * Prints the alt text of an image, or a "Missing" label.
     *
     * @param string $column Column key
     * @param int $post_id Attachment ID
     */
    public function render_column($column, $post_id): void
    {
        if ($column !== self::COLUMN) {
            return;
        }

        $post_id = (int) $post_id;

        if (!$this->is_image($post_id)) {
            echo '<span aria-hidden="true">&mdash;</span>';

            return;
        }

        $alt = trim((string) get_post_meta($post_id, self::ALT_KEY, true));

        if ($alt === '' && (string) get_post_meta($post_id, MediaOptions::META_DECORATIVE, true) !== '') {
            echo '<span>' . esc_html__('Decorative', 'seopulse') . '</span>';

            return;
        }

        if ($alt === '') {
            echo '<span class="seopulse-alt-missing">' . esc_html__('Missing', 'seopulse') . '</span>';

            return;
        }

        echo '<span title="' . esc_attr($alt) . '">' . esc_html(wp_trim_words($alt, 12)) . '</span>';
    }

    /**
     * @param array<string, mixed> $columns Sortable columns
     *
     * @return array<string, mixed>
     */
    public function sortable_columns($columns): array
    {
        $columns = is_array($columns) ? $columns : [];

        $columns[self::COLUMN] = self::COLUMN;

        return $columns;
    }

    /**
     * Sorts the media list by alt text. Images without an alt text stay in the list.
     */
    public function sort_by_alt($query): void
    {
        if (!($query instanceof WP_Query) || !is_admin() || !$query->is_main_query()) {
            return;
        }

        if ((string) $query->get('orderby') !== self::COLUMN) {
            return;
        }

        $has_alt = [
            'relation' => 'OR',
            self::COLUMN => ['key' => self::ALT_KEY, 'compare' => 'EXISTS'],
            'seopulse_no' => ['key' => self::ALT_KEY, 'compare' => 'NOT EXISTS'],
        ];

        $existing = $query->get('meta_query');

        $query->set(
            'meta_query',
            is_array($existing) && $existing !== [] ? ['relation' => 'AND', $existing, $has_alt] : $has_alt,
        );
        $query->set('orderby', self::COLUMN);
    }

    /**
     * @param array<string, string> $actions Bulk actions
     *
     * @return array<string, string>
     */
    public function add_bulk_action($actions): array
    {
        $actions = is_array($actions) ? $actions : [];

        $actions[self::BULK_ACTION] = __('Fill missing alt text', 'seopulse');

        return $actions;
    }

    /**
     * Fills the missing alt text of the selected images.
     *
     * An image that already has an alt text is left as it is, and so is an
     * image the user may not edit.
     *
     * @param string $redirect_to Redirect URL
     * @param string $action Bulk action
     * @param array<int, int|string> $ids Selected attachment IDs
     */
    public function handle_bulk_action($redirect_to, $action, $ids): string
    {
        $redirect_to = (string) $redirect_to;

        if ($action !== self::BULK_ACTION || !is_array($ids)) {
            return $redirect_to;
        }

        $filler = $this->filler ??= new ImageAltFiller();
        $strategy = (string) ($filler->get_settings()['strategy'] ?? ImageAltFiller::STRATEGY_FILENAME);
        $updated = 0;
        $skipped = 0;

        foreach (array_map('absint', $ids) as $id) {
            $post = $this->is_image($id) ? get_post($id) : null;

            if (
                !($post instanceof WP_Post) ||
                !current_user_can('edit_post', $id) ||
                trim((string) get_post_meta($id, self::ALT_KEY, true)) !== ''
            ) {
                ++$skipped;
                continue;
            }

            $alt = $filler->generate_alt_text($post, $strategy);

            if ($alt === '') {
                ++$skipped;
                continue;
            }

            update_post_meta($id, self::ALT_KEY, sanitize_text_field($alt));
            ++$updated;
        }

        return add_query_arg(['seopulse_alt_updated' => $updated, 'seopulse_alt_skipped' => $skipped], $redirect_to);
    }

    /**
     * Result of the bulk action.
     */
    public function bulk_notice(): void
    {
        // The values are only printed as numbers.
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only routing flag, or the nonce is verified by the caller.
        if (!isset($_GET['seopulse_alt_updated']) || !current_user_can('upload_files')) {
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended
            return;
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $updated = absint(wp_unslash($_GET['seopulse_alt_updated']));
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $skipped = absint(wp_unslash($_GET['seopulse_alt_skipped'] ?? 0));

        printf(
            '<div class="notice notice-success is-dismissible"><p>%s</p></div>',
            esc_html(
                sprintf(
                    /* translators: 1: number of images filled, 2: number of images left as they were */
                    __('Alt text added to %1$d image(s); %2$d left as they were.', 'seopulse'),
                    $updated,
                    $skipped,
                ),
            ),
        );
    }

    /**
     * Colors the "Missing" label.
     */
    public function enqueue_styles(string $hook): void
    {
        if ($hook !== 'upload.php') {
            return;
        }

        wp_add_inline_style(
            'common',
            '.column-seopulse_alt{width:18%}.seopulse-alt-missing{color:#b32d2e;font-weight:600}',
        );
    }

    private function is_image(int $attachment_id): bool
    {
        return $attachment_id > 0 && in_array(get_post_mime_type($attachment_id), ImageAltFiller::mime_types(), true);
    }
}
