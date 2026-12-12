<?php

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery
// phpcs:disable WordPress.DB.DirectDatabaseQuery.NoCaching

/**
 * REST API controller for Image Diagnostic
 *
 * Provides endpoints for listing, filtering, and bulk-acting on images.
 *
 * @package SEOPulse\Api
 * @since 1.0.0
 */

declare(strict_types=1);

namespace SEOPulse\Api\Images;

if (!defined('ABSPATH')) {
    exit;
}

use SEOPulse\Core\Abstracts\RestController;
use SEOPulse\Core\Csv\CsvEscaper;
use SEOPulse\Admin\Images\MediaOptions;
use SEOPulse\Services\ImageAltFiller;
use SEOPulse\Services\ImageRenamer;
use SEOPulse\Services\ImageSettings;
use SEOPulse\Services\ImageUsageIndex;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * ImageDiagnosticController class
 *
 * Endpoints:
 *  GET    /seopulse/v1/image-diagnostic          — list images with filters
 *  POST   /seopulse/v1/image-diagnostic/bulk-alt  — bulk fill alt on selected IDs
 *  POST   /seopulse/v1/image-diagnostic/bulk-rename — bulk rename selected IDs
 *  POST   /seopulse/v1/image-diagnostic/edit-alt  — inline edit alt for one image
 *  GET    /seopulse/v1/image-diagnostic/export    — CSV export
 */
class ImageDiagnosticController extends RestController
{
    /** @var ImageAltFiller */
    private ImageAltFiller $filler;

    /** @var int Items per page */
    private const PER_PAGE = 50;

    /** @var int Images renamed in one call */
    private const RENAME_BATCH = 10;

    public function __construct()
    {
        $this->rest_base = 'image-diagnostic';
        $this->filler    = new ImageAltFiller();
    }

    /** ADM-01: delegable with seopulse_manage_metaseo. */

    protected function capabilityArea(): string

    {

        return 'metaseo';

    }


    /**
     * Register REST API routes
     *
     * @return void
     */
    public function register_routes(): void
    {
        // List images with filters + pagination
        register_rest_route(
            $this->namespace,
            '/' . $this->rest_base,
            [
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => [$this, 'list_images'],
                'permission_callback' => [$this, 'check_admin_permissions'],
                'args'                => [
                    'page'    => [
                        'type'              => 'integer',
                        'default'           => 1,
                        'minimum'           => 1,
                        'sanitize_callback' => 'absint',
                    ],
                    'filter'  => [
                        'type'              => 'string',
                        'default'           => '',
                        'sanitize_callback' => 'sanitize_text_field',
                    ],
                    'search'  => [
                        'type'              => 'string',
                        'default'           => '',
                        'sanitize_callback' => 'sanitize_text_field',
                    ],
                    'orderby' => [
                        'type'              => 'string',
                        'default'           => 'date',
                        'enum'              => ['date', 'title', 'filesize'],
                        'sanitize_callback' => 'sanitize_text_field',
                    ],
                    'order'   => [
                        'type'              => 'string',
                        'default'           => 'DESC',
                        'enum'              => ['ASC', 'DESC'],
                        'sanitize_callback' => 'sanitize_text_field',
                    ],
                ],
            ],
        );

        // Bulk fill alt text
        register_rest_route(
            $this->namespace,
            '/' . $this->rest_base . '/bulk-alt',
            [
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => [$this, 'bulk_fill_alt'],
                'permission_callback' => [$this, 'check_admin_permissions'],
            ],
        );

        // Bulk rename
        register_rest_route(
            $this->namespace,
            '/' . $this->rest_base . '/bulk-rename',
            [
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => [$this, 'bulk_rename'],
                'permission_callback' => [$this, 'check_admin_permissions'],
            ],
        );

        // Real usage scan
        register_rest_route(
            $this->namespace,
            '/' . $this->rest_base . '/usage-scan',
            [
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => [$this, 'usage_scan'],
                'permission_callback' => [$this, 'check_admin_permissions'],
            ],
        );

        // Journal of the renames, and undo
        register_rest_route(
            $this->namespace,
            '/' . $this->rest_base . '/rename-log',
            [
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => [$this, 'rename_log'],
                'permission_callback' => [$this, 'check_admin_permissions'],
            ],
        );

        register_rest_route(
            $this->namespace,
            '/' . $this->rest_base . '/rename-undo',
            [
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => [$this, 'rename_undo'],
                'permission_callback' => [$this, 'check_admin_permissions'],
            ],
        );

        // Inline edit alt
        register_rest_route(
            $this->namespace,
            '/' . $this->rest_base . '/edit-alt',
            [
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => [$this, 'edit_alt'],
                'permission_callback' => [$this, 'check_admin_permissions'],
            ],
        );

        // CSV export
        register_rest_route(
            $this->namespace,
            '/' . $this->rest_base . '/export',
            [
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => [$this, 'export_csv'],
                'permission_callback' => [$this, 'check_admin_permissions'],
            ],
        );
    }

    // ──────────────────────────────────────────────
    // LIST IMAGES
    // ──────────────────────────────────────────────

    /**
     * List images with filtering, search, and pagination
     *
     * @param WP_REST_Request $request Request
     * @return WP_REST_Response
     */
    public function list_images(WP_REST_Request $request): WP_REST_Response
    {
        global $wpdb;

        $page    = max(1, (int) $request->get_param('page'));
        $filter  = (string) $request->get_param('filter');
        $search  = (string) $request->get_param('search');
        $orderby = (string) $request->get_param('orderby');
        $order   = strtoupper((string) $request->get_param('order')) === 'ASC' ? 'ASC' : 'DESC';
        $offset  = ($page - 1) * self::PER_PAGE;

        $mime_placeholders = ImageAltFiller::mime_placeholders();

        $where_clauses = [
            "p.post_type = 'attachment'",
            "p.post_status = 'inherit'",
            "p.post_mime_type IN ($mime_placeholders)",
        ];
        $params        = ImageAltFiller::mime_types();

        if (!empty($search)) {
            $like            = '%' . $wpdb->esc_like($search) . '%';
            $where_clauses[] = '(p.post_title LIKE %s OR pm_file.meta_value LIKE %s)';
            $params[]        = $like;
            $params[]        = $like;
        }

        switch ($filter) {
            case 'missing_alt':
                // An image marked decorative has an empty alt on purpose
                $where_clauses[] = "(pm_alt.meta_value IS NULL OR pm_alt.meta_value = '')";
                $where_clauses[] = "(pm_deco.meta_value IS NULL OR pm_deco.meta_value = '')";
                break;
            case 'unattached':
                // Not attached to any post. The image may still be used elsewhere
                // (featured image, widget, page builder): see the "unused" filter for real usage.
                $where_clauses[] = 'p.post_parent = 0';
                break;
        }

        $order_map = [
            'title_ASC'     => 'p.post_title ASC',
            'title_DESC'    => 'p.post_title DESC',
            'filesize_ASC'  => 'p.post_date ASC',   // Approx; real filesize sort in PHP
            'filesize_DESC' => 'p.post_date DESC',
        ];
        $order_key = "{$orderby}_{$order}";
        $order_sql = $order_map[$order_key] ?? ($order === 'ASC' ? 'p.post_date ASC' : 'p.post_date DESC');

        $where_sql = implode(' AND ', $where_clauses);
        $from_sql  = "FROM {$wpdb->posts} p
                     LEFT JOIN {$wpdb->postmeta} pm_alt ON p.ID = pm_alt.post_id AND pm_alt.meta_key = '_wp_attachment_image_alt'
                     LEFT JOIN {$wpdb->postmeta} pm_file ON p.ID = pm_file.post_id AND pm_file.meta_key = '_wp_attached_file'
                     LEFT JOIN {$wpdb->postmeta} pm_deco ON p.ID = pm_deco.post_id AND pm_deco.meta_key = '" . MediaOptions::META_DECORATIVE . "'";

        $usage = new ImageUsageIndex();

        if ($filter === 'unused' && !$usage->is_complete()) {
            // The real usage is not known yet: the panel offers to scan the site
            return $this->success(
                [
                    'items'            => [],
                    'total'            => 0,
                    'page'             => 1,
                    'per_page'         => self::PER_PAGE,
                    'total_pages'      => 0,
                    'rename_enabled'   => $this->filler->is_bulk_rename_enabled(),
                    'size_threshold'   => ImageSettings::size_threshold_bytes(),
                    'usage'            => $usage->status(),
                    'usage_needs_scan' => true,
                ],
            );
        }

        if (in_array($filter, ['poor_filename', 'large_size', 'unused'], true)) {
            // These two filters cannot be written in SQL: scan every match so the
            // total and the pages are exact.
            $matching = $this->matching_ids($filter, $from_sql, $where_sql, $params, $order_sql, $search);
            $total    = count($matching);
            $ids      = array_slice($matching, $offset, self::PER_PAGE);
        } else {
            // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- $where_sql, $from_sql and $order_sql are built from fixed fragments; values go through prepare().
            $total = (int) $wpdb->get_var(
                $wpdb->prepare("SELECT COUNT(*) $from_sql WHERE $where_sql", ...$params),
            );

            $ids = $wpdb->get_col(
                $wpdb->prepare(
                    "SELECT p.ID $from_sql WHERE $where_sql ORDER BY $order_sql LIMIT %d OFFSET %d",
                    ...array_merge($params, [self::PER_PAGE, $offset]),
                ),
            );
            // phpcs:enable
        }

        $items = [];
        foreach ($ids as $id) {
            $item = $this->build_image_item((int) $id);
            if ($item !== null) {
                $items[] = $item;
            }
        }

        return $this->success(
            [
                'items'          => $items,
                'total'          => $total,
                'page'           => $page,
                'per_page'       => self::PER_PAGE,
                'total_pages'    => (int) ceil($total / self::PER_PAGE),
                'rename_enabled' => $this->filler->is_bulk_rename_enabled(),
                'size_threshold' => ImageSettings::size_threshold_bytes(),
                'usage'          => $usage->status(),
            ],
        );
    }

    /**
     * IDs of the images matching a filter that needs PHP (file name or file size).
     *
     * The list is kept for two minutes so paging does not rescan the library;
     * renaming a file or changing the library settings starts a fresh scan.
     *
     * @param array<int, string> $params Values for the WHERE placeholders
     *
     * @return array<int, int>
     */
    private function matching_ids(string $filter, string $from_sql, string $where_sql, array $params, string $order_sql, string $search): array
    {
        global $wpdb;

        $cache_key = 'seopulse_imgdiag_' . md5(
            (string) wp_json_encode([$filter, $search, $order_sql, (string) get_option(ImageAltFiller::GENERATION_OPTION, '0'), ImageSettings::size_threshold_bytes(), (new ImageUsageIndex())->status()['finished']]),
        );
        $cached    = get_transient($cache_key);

        if (is_array($cached)) {
            return array_map('intval', $cached);
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- fixed fragments; values go through prepare().
        $rows = $wpdb->get_results(
            $wpdb->prepare("SELECT p.ID, pm_file.meta_value AS file $from_sql WHERE $where_sql ORDER BY $order_sql", ...$params),
        );

        $uploads = wp_get_upload_dir();
        $base    = trailingslashit((string) ($uploads['basedir'] ?? ''));
        $ids     = [];
        $used    = $filter === 'unused' ? array_flip((new ImageUsageIndex())->used_ids()) : [];
        $limit   = ImageSettings::size_threshold_bytes();

        foreach (is_array($rows) ? $rows : [] as $row) {
            $id   = (int) $row->ID;
            $file = (string) $row->file;

            if (isset($ids[ $id ])) {
                continue;
            }

            if ($filter === 'unused') {
                if (isset($used[ $id ])) {
                    continue;
                }
            } elseif ($filter === 'poor_filename') {
                if ($this->filler->is_seo_friendly((string) pathinfo(basename($file), PATHINFO_FILENAME))) {
                    continue;
                }
            } else {
                $path = $base . $file;
                $size = $file !== '' && is_file($path) ? (int) filesize($path) : 0;

                if ($size < $limit) {
                    continue;
                }
            }

            $ids[ $id ] = $id;
        }

        $ids = array_values($ids);

        set_transient($cache_key, $ids, 2 * MINUTE_IN_SECONDS);

        return $ids;
    }

    /**
     * Bulk fill alt text for selected image IDs
     *
     * @param WP_REST_Request $request Request
     * @return WP_REST_Response|WP_Error
     */
    public function bulk_fill_alt(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $ids = $request->get_param('ids');

        if (empty($ids) || !is_array($ids)) {
            return $this->error(__('No images selected.', 'seopulse'), 400);
        }

        $ids      = array_map('absint', $ids);
        $settings = $this->filler->get_settings();
        $strategy = $settings['strategy'] ?? 'filename';
        $updated  = 0;
        $skipped  = 0;

        foreach ($ids as $attachment_id) {
            $post = get_post($attachment_id);
            if (!$post || $post->post_type !== 'attachment' || !$this->can_edit_image($attachment_id)) {
                ++$skipped;
                continue;
            }

            $existing_alt = get_post_meta($attachment_id, '_wp_attachment_image_alt', true);
            if (!empty($existing_alt) || (string) get_post_meta($attachment_id, MediaOptions::META_DECORATIVE, true) !== '') {
                ++$skipped;
                continue;
            }

            $alt = $this->filler->generate_alt_text($post, (string) $strategy);

            if (!empty($alt)) {
                update_post_meta($attachment_id, '_wp_attachment_image_alt', sanitize_text_field($alt));
                ++$updated;
            } else {
                ++$skipped;
            }
        }

        return $this->success(
            [
                'updated' => $updated,
                'skipped' => $skipped,
                'total'   => count($ids),
            ],
        );
    }

    // ──────────────────────────────────────────────
    // RENAME (preview, apply, journal, undo)
    // ──────────────────────────────────────────────

    /**
     * Renames selected images to SEO-friendly file names.
     *
     * With "dry_run" nothing changes: each image comes back with its new name and what a rename
     * would rewrite. Otherwise every file of the image is renamed, the addresses are rewritten
     * everywhere and a journal entry is kept so the rename can be undone.
     *
     * @param WP_REST_Request $request Request
     * @return WP_REST_Response|WP_Error
     */
    public function bulk_rename(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        if (!$this->filler->is_bulk_rename_enabled()) {
            return $this->error(
                __('Renaming existing files is turned off. Turn it on in Image SEO settings first.', 'seopulse'),
                403,
                [],
                'seopulse_rename_disabled',
            );
        }

        $ids = $request->get_param('ids');

        if (empty($ids) || !is_array($ids)) {
            return $this->error(__('No images selected.', 'seopulse'), 400);
        }

        // A few images per call: every rename scans the database for the old addresses
        $ids = array_slice(array_values(array_unique(array_map('absint', $ids))), 0, self::RENAME_BATCH);

        $dry_run  = (bool) $request->get_param('dry_run');
        $redirect = $request->get_param('redirect') === null ? true : (bool) $request->get_param('redirect');
        $names    = is_array($request->get_param('names')) ? $request->get_param('names') : [];
        $renamer  = $this->renamer();

        $renamed = 0;
        $skipped = 0;
        $errors  = 0;
        $items   = [];

        foreach ($ids as $attachment_id) {
            $item = ['id' => $attachment_id, 'status' => 'skipped'];

            if (!$this->can_edit_image($attachment_id)) {
                ++$skipped;
                $items[] = $item;
                continue;
            }

            $file      = (string) get_post_meta($attachment_id, '_wp_attached_file', true);
            $extension = strtolower((string) pathinfo($file, PATHINFO_EXTENSION));
            $basename  = (string) pathinfo($file, PATHINFO_FILENAME);
            $chosen    = isset($names[ $attachment_id ]) ? sanitize_file_name((string) $names[ $attachment_id ]) : '';

            if (!in_array($extension, ImageAltFiller::image_extensions(), true) || ($chosen === '' && $this->filler->is_seo_friendly($basename))) {
                ++$skipped;
                $items[] = $item;
                continue;
            }

            $new_base = $chosen !== '' ? $chosen : $renamer->suggest($attachment_id);

            if ($new_base instanceof WP_Error) {
                ++$errors;
                $items[] = ['id' => $attachment_id, 'status' => 'error', 'code' => $new_base->get_error_code(), 'message' => $new_base->get_error_message()];
                continue;
            }

            $item['filename'] = basename($file);
            $item['new_name'] = $new_base;

            if ($dry_run) {
                $preview = $renamer->preview($attachment_id, $new_base);

                if ($preview instanceof WP_Error) {
                    ++$errors;
                    $items[] = $item + ['status' => 'error', 'code' => $preview->get_error_code(), 'message' => $preview->get_error_message()];
                    continue;
                }

                $items[] = array_merge(
                    $item,
                    [
                        'status'     => 'ready',
                        'new_name'   => $preview['new_base'],
                        'files'      => count($preview['files']),
                        'posts'      => $preview['references']['posts']['rows'],
                        'postmeta'   => $preview['references']['postmeta']['rows'],
                        'options'    => $preview['references']['options']['rows'],
                        'examples'   => $preview['references']['items'],
                        'redirects'  => $preview['redirects'],
                    ],
                );
                continue;
            }

            $entry = $renamer->rename($attachment_id, $new_base, $redirect);

            if ($entry instanceof WP_Error) {
                ++$errors;
                $items[] = $item + ['status' => 'error', 'code' => $entry->get_error_code(), 'message' => $entry->get_error_message()];
                continue;
            }

            ++$renamed;
            $items[] = array_merge($item, ['status' => 'renamed', 'new_name' => $entry['new_base'], 'entry' => $entry['id']]);
        }

        return $this->success(
            [
                'dry_run' => $dry_run,
                'renamed' => $renamed,
                'skipped' => $skipped,
                'errors'  => $errors,
                'total'   => count($ids),
                'items'   => $items,
                'batch'   => self::RENAME_BATCH,
            ],
        );
    }

    /**
     * One step of the usage scan. "reset" starts again from the first post.
     */
    public function usage_scan(WP_REST_Request $request): WP_REST_Response
    {
        $usage = new ImageUsageIndex();

        if ($request->get_param('reset') || $usage->status()['status'] === 'idle') {
            $usage->reset();
        }

        $status = $usage->step();

        if ($usage->is_complete()) {
            ImageAltFiller::bump_generation();
        }

        return $this->success(['usage' => $status]);
    }

    /**
     * The journal of the renames, newest first.
     */
    public function rename_log(WP_REST_Request $request): WP_REST_Response
    {
        $entries = [];

        foreach ($this->renamer()->log() as $entry) {
            $entries[] = [
                'id'            => (int) $entry['id'],
                'time'          => (int) $entry['time'],
                'attachment_id' => (int) $entry['attachment_id'],
                'old_name'      => (string) $entry['old_base'],
                'new_name'      => (string) $entry['new_base'],
                'files'         => count((array) $entry['files']),
                'replaced'      => (int) array_sum((array) $entry['replaced']),
                'redirects'     => count((array) $entry['redirects']),
                'undone'        => (int) ($entry['undone'] ?? 0),
            ];
        }

        return $this->success(['entries' => $entries]);
    }

    /**
     * Undoes one rename of the journal.
     *
     * @return WP_REST_Response|WP_Error
     */
    public function rename_undo(WP_REST_Request $request)
    {
        $entry_id = absint($request->get_param('id'));

        foreach ($this->renamer()->log() as $entry) {
            if ((int) $entry['id'] === $entry_id && !$this->can_edit_image((int) $entry['attachment_id'])) {
                return $this->error(__('You are not allowed to edit this image.', 'seopulse'), 403);
            }
        }

        $result = $this->renamer()->undo($entry_id);

        if ($result instanceof WP_Error) {
            return $this->error($result->get_error_message(), 409, [], $result->get_error_code());
        }

        return $this->success(['id' => $entry_id, 'undone' => (int) $result['undone']]);
    }

    protected function renamer(): ImageRenamer
    {
        return new ImageRenamer();
    }

    // ──────────────────────────────────────────────
    // INLINE EDIT ALT
    // ──────────────────────────────────────────────

    /**
     * Inline edit alt text for a single image
     *
     * @param WP_REST_Request $request Request
     * @return WP_REST_Response|WP_Error
     */
    public function edit_alt(WP_REST_Request $request)
    {
        $id  = absint($request->get_param('id'));
        $alt = sanitize_text_field((string) ($request->get_param('alt') ?? ''));

        if ($id <= 0) {
            return $this->error(__('Invalid image ID.', 'seopulse'), 400);
        }

        $post = get_post($id);
        if (!$post || $post->post_type !== 'attachment') {
            return $this->error(__('Image not found.', 'seopulse'), 404);
        }

        if (!$this->can_edit_image($id)) {
            return $this->error(__('You are not allowed to edit this image.', 'seopulse'), 403);
        }

        update_post_meta($id, '_wp_attachment_image_alt', $alt);

        return $this->success(
            [
                'id'  => $id,
                'alt' => $alt,
            ],
        );
    }

    // ──────────────────────────────────────────────
    // CSV EXPORT
    // ──────────────────────────────────────────────

    /**
     * Export all images as CSV
     *
     * @param WP_REST_Request $request Request
     * @return WP_REST_Response
     */
    public function export_csv(WP_REST_Request $request): WP_REST_Response
    {
        global $wpdb;

        $mime_types   = ImageAltFiller::mime_types();
        $placeholders = ImageAltFiller::mime_placeholders();

        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $placeholders is a hardcoded set of %s tokens; values go through prepare().
        $ids = $wpdb->get_col(
            $wpdb->prepare(
                "SELECT ID FROM {$wpdb->posts}
                 WHERE post_type = 'attachment'
                 AND post_mime_type IN ($placeholders)
                 AND post_status = 'inherit'
                 ORDER BY post_date DESC",
                ...$mime_types,
            ),
        );

        $rows   = [];
        $rows[] = ['ID', 'Filename', 'Alt Text', 'File Size (KB)', 'SEO Friendly', 'Parent Post', 'Date'];

        foreach ($ids as $id) {
            $item = $this->build_image_item((int) $id);
            if ($item === null) {
                continue;
            }

            $rows[] = [
                $item['id'],
                $item['filename'],
                $item['alt'],
                round($item['filesize'] / 1024, 1),
                $item['seo_friendly'] ? __('Yes', 'seopulse') : __('No', 'seopulse'),
                $item['parent_title'] ?? '',
                $item['date'],
            ];
        }

        // Build CSV string
        $csv = '';
        foreach ($rows as $row) {
            $csv .= implode(
                ',',
                array_map(
                    function ($field) {
                        $field = str_replace('"', '""', CsvEscaper::cell($field));

                        return '"' . $field . '"';
                    },
                    $row,
                ),
            ) . "\n";
        }

        return new WP_REST_Response(
            [
                'success' => true,
                'data'    => [
                    'csv'      => $csv,
                    'filename' => 'seopulse-image-diagnostic-' . gmdate('Y-m-d') . '.csv',
                ],
            ],
        );
    }

    // ──────────────────────────────────────────────
    // HELPERS
    // ──────────────────────────────────────────────

    /**
     * Whether the current user may edit one image (the zone right is not enough).
     */
    private function can_edit_image(int $attachment_id): bool
    {
        return $attachment_id > 0 && current_user_can('edit_post', $attachment_id);
    }

    /**
     * Build a single image item array for the response
     *
     * @param int $attachment_id Attachment ID
     * @return array<string, mixed>|null
     */
    private function build_image_item(int $attachment_id): ?array
    {
        $post = get_post($attachment_id);
        if (!$post) {
            return null;
        }

        $file      = get_attached_file($attachment_id);
        $filename  = $file ? basename($file) : '';
        $basename  = pathinfo($filename, PATHINFO_FILENAME);
        $filesize  = $file && file_exists($file) ? (int) filesize($file) : 0;
        $alt       = (string) get_post_meta($attachment_id, '_wp_attachment_image_alt', true);
        $thumb_url = wp_get_attachment_image_url($attachment_id, 'thumbnail');

        $parent_title = '';
        if ($post->post_parent > 0) {
            $parent = get_post($post->post_parent);
            if ($parent) {
                $parent_title = $parent->post_title;
            }
        }

        $meta   = wp_get_attachment_metadata($attachment_id);
        $meta   = is_array($meta) ? $meta : [];
        $format = strtolower((string) pathinfo($filename, PATHINFO_EXTENSION));

        return [
            'id'           => $attachment_id,
            'filename'     => $filename,
            'alt'          => $alt,
            'decorative'   => (string) get_post_meta($attachment_id, MediaOptions::META_DECORATIVE, true) !== '',
            'width'        => (int) ($meta['width'] ?? 0),
            'height'       => (int) ($meta['height'] ?? 0),
            'format'       => $format === 'jpeg' ? 'jpg' : $format,
            'filesize'     => $filesize,
            'seo_friendly' => $this->filler->is_seo_friendly($basename),
            'parent_id'    => $post->post_parent,
            'parent_title' => $parent_title,
            'thumbnail'    => $thumb_url ?: '',
            'date'         => $post->post_date,
            'edit_url'     => get_edit_post_link($attachment_id, 'raw') ?: '',
        ];
    }
}
