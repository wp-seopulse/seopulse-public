<?php

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery
// phpcs:disable WordPress.DB.DirectDatabaseQuery.NoCaching

/**
 * Which media files are really used.
 *
 * "Not attached to a post" does not mean "not used": an image can be a featured image, sit in a widget,
 * in a gallery, in a page builder field, in the theme settings or be the site logo. This scan walks the
 * content, the custom fields and the options in small steps and keeps the list of media IDs it met.
 *
 * The scan is cautious on purpose: whatever may be a media reference counts as a use, so "unused" never
 * lists an image that is in fact needed. Trashed and draft content counts as use too.
 *
 * @package SEOPulse\Services
 * @since 2.1.1
 */

declare(strict_types=1);

namespace SEOPulse\Services;

if (!defined('ABSPATH')) {
    exit();
}

/**
 * ImageUsageIndex class
 */
class ImageUsageIndex
{
    public const OPTION = 'seopulse_image_usage';

    /** Posts read by one step: the batch size of the Images settings, up to this many. */
    private const MAX_POSTS_PER_STEP = 200;

    private const OPTIONS_PER_STEP = 60;

    /** Custom field keys (besides every key that does not start with an underscore) that hold media IDs. */
    private const META_ID_KEYS = ['_thumbnail_id', '_product_image_gallery'];

    /** Custom fields that never point at content media. */
    private const META_SKIP = [
        '_wp_attached_file',
        '_wp_attachment_metadata',
        '_wp_attachment_backup_sizes',
        '_wp_attachment_image_alt',
        '_edit_lock',
        '_edit_last',
        '_wp_old_slug',
        '_wp_old_date',
    ];

    /** Option keys, in serialized settings, that hold media IDs. */
    private const OPTION_ID_KEYS = [
        'custom_logo',
        'site_icon',
        'site_logo',
        'attachment_id',
        'attachmentid',
        'image_id',
        'imageid',
        'ids',
        'media_id',
        'mediaid',
    ];

    /**
     * What is known about the last scan (the list of IDs is left out).
     *
     * @return array{status: string, phase: string, cursor: int, scanned: int, started: int, finished: int,
     *     used_count: int}
     */
    public function status(): array
    {
        $state = $this->load();

        return [
            'status' => (string) $state['status'],
            'phase' => (string) $state['phase'],
            'cursor' => (int) $state['cursor'],
            'scanned' => (int) $state['scanned'],
            'started' => (int) $state['started'],
            'finished' => (int) $state['finished'],
            'used_count' => count($state['used']),
        ];
    }

    public function is_complete(): bool
    {
        return $this->load()['status'] === 'done';
    }

    /**
     * IDs of the media met by the last complete scan.
     *
     * @return array<int, int>
     */
    public function used_ids(): array
    {
        return array_map('intval', array_keys($this->load()['used']));
    }

    /**
     * Whether a media is used. Null while no scan has completed.
     */
    public function is_used(int $attachment_id): ?bool
    {
        $state = $this->load();

        return $state['status'] === 'done' ? isset($state['used'][$attachment_id]) : null;
    }

    /**
     * Starts again from the first post.
     */
    public function reset(): void
    {
        $this->save($this->blank());
    }

    /**
     * Runs one small step of the scan and returns its status.
     *
     * @return array{status: string, phase: string, cursor: int, scanned: int, started: int, finished: int,
     *     used_count: int}
     */
    public function step(): array
    {
        $state = $this->load();

        if ($state['status'] === 'done') {
            $state = $this->blank();
        }

        if ($state['status'] === 'idle') {
            $state['status'] = 'running';
            $state['started'] = $this->now();
        }

        if ($state['phase'] === 'posts') {
            $state = $this->scan_posts($state);
        } elseif ($state['phase'] === 'options') {
            $state = $this->scan_options($state);
        }

        if ($state['phase'] === 'done') {
            $state['status'] = 'done';
            $state['finished'] = $this->now();
            // Only real media count, whatever the scan met
            $state['used'] = array_fill_keys($this->existing_attachment_ids(array_keys($state['used'])), true);
        }

        $this->save($state);

        return $this->status();
    }

    /**
     * @param array<string, mixed> $state
     *
     * @return array<string, mixed>
     */
    private function scan_posts(array $state): array
    {
        $posts = $this->post_batch((int) $state['cursor'], $this->posts_per_step());

        if ($posts === []) {
            $state['phase'] = 'options';
            $state['cursor'] = 0;

            return $state;
        }

        $base = $this->uploads_base_url();
        $files = [];
        $ids = [];
        $last = (int) $state['cursor'];

        foreach ($posts as $post) {
            $last = max($last, (int) $post['ID']);

            foreach ([(string) $post['post_content'], (string) $post['post_excerpt']] as $text) {
                $found = ImageReferences::extract($text, $base);
                $ids = array_merge($ids, $found['ids']);
                $files = array_merge($files, $found['files']);
            }
        }

        $post_ids = array_map(static fn(array $post): int => (int) $post['ID'], $posts);

        foreach ($this->meta_for_posts($post_ids) as $row) {
            $key = (string) $row['meta_key'];

            if (in_array($key, self::META_SKIP, true)) {
                continue;
            }

            $value = (string) $row['meta_value'];

            if (in_array($key, self::META_ID_KEYS, true) || !str_starts_with($key, '_')) {
                $ids = array_merge($ids, ImageReferences::id_list($value));
            }

            $found = ImageReferences::extract($value, $base);
            $ids = array_merge($ids, $found['ids']);
            $files = array_merge($files, $found['files']);
        }

        foreach ($this->attachment_ids_for_files(array_values(array_unique($files))) as $id) {
            $ids[] = $id;
        }

        foreach ($ids as $id) {
            $state['used'][(int) $id] = true;
        }

        $state['cursor'] = $last;
        $state['scanned'] += count($posts);

        return $state;
    }

    /**
     * @param array<string, mixed> $state
     *
     * @return array<string, mixed>
     */
    private function scan_options(array $state): array
    {
        $rows = $this->options_batch((int) $state['cursor'], self::OPTIONS_PER_STEP);

        if ($rows === []) {
            $state['phase'] = 'done';

            return $state;
        }

        $base = $this->uploads_base_url();
        $files = [];
        $ids = [];
        $last = (int) $state['cursor'];

        foreach ($rows as $row) {
            $last = max($last, (int) $row['option_id']);
            $name = (string) $row['option_name'];
            $value = (string) $row['option_value'];

            if (in_array($name, ['site_icon', 'site_logo'], true)) {
                $ids = array_merge($ids, ImageReferences::id_list($value));
                continue;
            }

            $found = ImageReferences::extract($value, $base);
            $ids = array_merge($ids, $found['ids']);
            $files = array_merge($files, $found['files']);

            if (preg_match('/^(?:a:\d+:\{|O:\d+:")/', $value)) {
                // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- stored option, no classes allowed
                $data = @unserialize($value, ['allowed_classes' => false]);

                if (is_array($data)) {
                    $this->walk_option($data, $ids);
                }
            }
        }

        foreach ($this->attachment_ids_for_files(array_values(array_unique($files))) as $id) {
            $ids[] = $id;
        }

        foreach ($ids as $id) {
            $state['used'][(int) $id] = true;
        }

        $state['cursor'] = $last;
        $state['scanned'] += count($rows);

        return $state;
    }

    /**
     * @param array<mixed> $data Unserialized option
     * @param array<int, int> $ids Collected IDs
     */
    private function walk_option(array $data, array &$ids): void
    {
        foreach ($data as $key => $value) {
            $named = is_string($key) && in_array(strtolower($key), self::OPTION_ID_KEYS, true);

            if (is_array($value)) {
                if ($named) {
                    foreach ($value as $item) {
                        if (is_int($item) || (is_string($item) && ctype_digit($item))) {
                            $ids[] = (int) $item;
                        }
                    }
                }

                $this->walk_option($value, $ids);
                continue;
            }

            if ($named && (is_int($value) || (is_string($value) && ctype_digit($value)))) {
                $ids[] = (int) $value;
            }
        }
    }

    /**
     * Posts read by one step of the scan.
     */
    protected function posts_per_step(): int
    {
        return min(self::MAX_POSTS_PER_STEP, ImageSettings::batch_size());
    }

    // ──────────────────────────────────────────────
    // STATE
    // ──────────────────────────────────────────────

    /**
     * @return array<string, mixed>
     */
    private function blank(): array
    {
        return [
            'status' => 'idle',
            'phase' => 'posts',
            'cursor' => 0,
            'scanned' => 0,
            'started' => 0,
            'finished' => 0,
            'used' => [],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function load(): array
    {
        $stored = get_option(self::OPTION, []);

        return is_array($stored) ? array_merge($this->blank(), $stored) : $this->blank();
    }

    /**
     * @param array<string, mixed> $state
     */
    private function save(array $state): void
    {
        // Not autoloaded: only the Diagnostic reads it
        update_option(self::OPTION, $state, false);
    }

    protected function now(): int
    {
        return time();
    }

    // ──────────────────────────────────────────────
    // DATABASE (replaced in tests)
    // ──────────────────────────────────────────────

    protected function uploads_base_url(): string
    {
        $uploads = wp_get_upload_dir();

        return (string) ($uploads['baseurl'] ?? '');
    }

    /**
     * @return array<int, array{ID: int, post_content: string, post_excerpt: string}>
     */
    protected function post_batch(int $after_id, int $limit): array
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT ID, post_content, post_excerpt FROM {$wpdb->posts}
                 WHERE ID > %d AND post_type NOT IN ('revision', 'attachment', 'auto-draft')
                 ORDER BY ID ASC LIMIT %d",
                $after_id,
                $limit,
            ),
            ARRAY_A,
        );

        return is_array($rows) ? $rows : [];
    }

    /**
     * @param array<int, int> $post_ids
     *
     * @return array<int, array{post_id: int, meta_key: string, meta_value: string}>
     */
    protected function meta_for_posts(array $post_ids): array
    {
        global $wpdb;

        if ($post_ids === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($post_ids), '%d'));

        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- placeholders built above, table name
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- table names and fixed SQL fragments only; values go through prepare().
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT post_id, meta_key, meta_value FROM {$wpdb->postmeta} WHERE post_id IN ($placeholders)",
                ...$post_ids,
            ),
            ARRAY_A,
        );
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

        return is_array($rows) ? $rows : [];
    }

    /**
     * @return array<int, array{option_id: int, option_name: string, option_value: string}>
     */
    protected function options_batch(int $after_id, int $limit): array
    {
        global $wpdb;

        $uploads = (string) parse_url($this->uploads_base_url(), PHP_URL_PATH);
        $like = '%' . $wpdb->esc_like(trim($uploads, '/') . '/') . '%';
        $escaped = '%' . $wpdb->esc_like(str_replace('/', '\\/', trim($uploads, '/')) . '\\/') . '%';

        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT option_id, option_name, option_value FROM {$wpdb->options}
                 WHERE option_id > %d
                   AND option_name NOT LIKE %s AND option_name NOT LIKE %s AND option_name NOT LIKE %s
                   AND (option_value LIKE %s OR option_value LIKE %s OR option_name IN ('site_icon', 'site_logo')
                        OR option_name LIKE %s OR option_name LIKE %s)
                 ORDER BY option_id ASC LIMIT %d",
                $after_id,
                $wpdb->esc_like('_transient_') . '%',
                $wpdb->esc_like('_site_transient_') . '%',
                $wpdb->esc_like('seopulse_') . '%',
                $like,
                $escaped,
                $wpdb->esc_like('theme_mods_') . '%',
                $wpdb->esc_like('widget_') . '%',
                $limit,
            ),
            ARRAY_A,
        );

        return is_array($rows) ? $rows : [];
    }

    /**
     * IDs of the media stored under one of these paths (relative to the uploads folder).
     *
     * @param array<int, string> $files
     *
     * @return array<int, int>
     */
    protected function attachment_ids_for_files(array $files): array
    {
        global $wpdb;

        if ($files === []) {
            return [];
        }

        $ids = [];

        foreach (array_chunk($files, 200) as $chunk) {
            $placeholders = implode(',', array_fill(0, count($chunk), '%s'));

            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- placeholders built above, table name
            // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- table names and fixed SQL fragments only; values go through prepare().
            $found = $wpdb->get_col(
                $wpdb->prepare(
                    "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_value IN ($placeholders)",
                    ...$chunk,
                ),
            );
            // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

            foreach (is_array($found) ? $found : [] as $id) {
                $ids[] = (int) $id;
            }
        }

        return $ids;
    }

    /**
     * Keeps the IDs that are media of the library.
     *
     * @param array<int, int|string> $ids
     *
     * @return array<int, int>
     */
    protected function existing_attachment_ids(array $ids): array
    {
        global $wpdb;

        $ids = array_values(array_filter(array_map('intval', $ids)));
        $out = [];

        foreach (array_chunk($ids, 500) as $chunk) {
            $placeholders = implode(',', array_fill(0, count($chunk), '%d'));

            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- placeholders built above, table name
            // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- table names and fixed SQL fragments only; values go through prepare().
            $found = $wpdb->get_col(
                $wpdb->prepare(
                    "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'attachment' AND ID IN ($placeholders)",
                    ...$chunk,
                ),
            );
            // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

            foreach (is_array($found) ? $found : [] as $id) {
                $out[] = (int) $id;
            }
        }

        return $out;
    }
}
