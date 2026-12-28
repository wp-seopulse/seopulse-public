<?php

/**
 * Image ALT text auto-filler service
 *
 * Automatically fills alt text on upload and provides batch filling
 * for existing images missing alt attributes.
 *
 * @package SEOPulse\Services
 * @since 1.0.0
 */

declare(strict_types=1);

namespace SEOPulse\Services;

if (!defined('ABSPATH')) {
    exit();
}

/**
 * ImageAltFiller — auto-fills image alt text for SEO
 */
class ImageAltFiller
{
    // ──────────────────────────────────────────────
    // CONSTANTS
    // ──────────────────────────────────────────────

    /** @var string Strategy: derive alt from attachment filename/slug */
    public const STRATEGY_FILENAME = 'filename';

    /** @var string Strategy: derive alt from attachment title */
    public const STRATEGY_TITLE = 'title';

    /** @var string Strategy: derive alt from parent post title */
    public const STRATEGY_PARENT = 'parent';

    /** @var string Option key for Image Alt settings */
    public const OPTION_KEY = 'seopulse_image_alt_settings';

    /** @var array<int, string> Filters run on the name of a file before it is stored (Media screen, then block editor / REST API) */
    public const UPLOAD_PREFILTERS = ['wp_handle_upload_prefilter', 'wp_handle_sideload_prefilter'];

    /** @var int Default batch size (the real one is a setting: see batch_size()) */
    public const BATCH_SIZE = 100;

    /** @var int Max characters for a renamed filename (excluding extension) */
    private const RENAME_MAX_LENGTH = 50;

    /** @var array<string> Patterns indicating non-SEO-friendly filenames */
    private const NON_SEO_PATTERNS = [
        '/^IMG[_-]/i',
        '/^DSC[_-]/i',
        '/^DCIM[_-]/i',
        '/^Screenshot[_-]/i',
        '/^Screen\s?Shot/i',
        '/^photo[_\s-]?\d/i', // "photo_123", not "photo-chat"
        '/^image[_-]?\d/i',
        '/^P\d{7,}/i', // Panasonic-style P1000123
        '/^[A-F0-9]{8,}$/i', // hex hash
        '/^\d{6,}$/', // numbers-only (timestamps etc.)
        '/^[A-Z]{2,4}\d{4,}/', // camera codes like DSCN1234, PANO0001
    ];

    /** @var ImageAltResolver|null Shared text resolver */
    private ?ImageAltResolver $resolver = null;

    /** @var array<string> Image MIME types handled by Image SEO (single source of truth) */
    public const IMAGE_MIME_TYPES = ['image/jpeg', 'image/png', 'image/webp', 'image/gif', 'image/avif'];

    /** @var array<string> File extensions matching IMAGE_MIME_TYPES */
    public const IMAGE_EXTENSIONS = ['jpg', 'jpeg', 'png', 'webp', 'gif', 'avif'];

    /** @var string Option holding the generation counter of the Diagnostic caches */
    public const GENERATION_OPTION = 'seopulse_image_diag_generation';

    // ──────────────────────────────────────────────
    // HOOKS
    // ──────────────────────────────────────────────

    /**
     * Register WordPress hooks for auto-fill on upload
     *
     * @return void
     */
    public function register_hooks(): void
    {
        $settings = $this->get_settings();

        // Two filters: a file sent from the Media screen goes through "upload", one sent by the block editor
        // or the REST API goes through "sideload". Only one of them runs for a given file.
        $prefilters = self::UPLOAD_PREFILTERS;

        // Cleaning the file name does not depend on the alt text switch
        if (!empty($settings['clean_filename'])) {
            foreach ($prefilters as $prefilter) {
                add_filter($prefilter, [$this, 'clean_on_upload'], 9);
            }
        }

        // Hook after attachment metadata is generated (thumbnail sizes are ready)
        if ($this->has_upload_automation($settings)) {
            add_action('wp_generate_attachment_metadata', [$this, 'auto_fill_on_upload'], 10, 2);
        }

        // Image renaming on upload (prefilter fires before file is moved)
        if (!empty($settings['enabled']) && !empty($settings['rename_enabled'])) {
            foreach ($prefilters as $prefilter) {
                add_filter($prefilter, [$this, 'rename_on_upload']);
            }
        }
    }

    /**
     * Whether something has to be filled when an image is uploaded.
     *
     * @param array<string, mixed> $settings Image settings
     */
    private function has_upload_automation(array $settings): bool
    {
        return !empty($settings['enabled']) ||
            !empty($settings['auto_title']) ||
            !empty($settings['auto_caption']) ||
            !empty($settings['auto_description']);
    }

    // ──────────────────────────────────────────────
    // AUTO-FILL ON UPLOAD
    // ──────────────────────────────────────────────

    /**
     * Auto-fill alt text when an image is uploaded
     *
     * Hooked to `wp_generate_attachment_metadata` which fires after
     * the attachment post is already created and metadata generated.
     *
     * @param array<string, mixed> $metadata Attachment metadata
     * @param int $attachment_id Attachment post ID
     *
     * @return array<string, mixed> Unmodified metadata (passthrough)
     */
    public function auto_fill_on_upload(array $metadata, int $attachment_id): array
    {
        $post = get_post($attachment_id);

        if (!$post || $post->post_type !== 'attachment') {
            return $metadata;
        }

        // Only process allowed image types
        if (!in_array($post->post_mime_type, self::mime_types(), true)) {
            return $metadata;
        }

        $settings = $this->get_settings();

        if (!empty($settings['enabled'])) {
            $this->fill_alt_on_upload($post, $settings);
        }

        $this->fill_texts_on_upload($post, $settings);

        return $metadata;
    }

    /**
     * Fills the alt text of a new image.
     *
     * @param \WP_Post $post Attachment
     * @param array<string, mixed> $settings Image settings
     */
    private function fill_alt_on_upload(\WP_Post $post, array $settings): void
    {
        // Skip if alt already exists and overwrite is disabled
        if (!($settings['overwrite'] ?? false) && $this->resolver()->library_alt($post->ID) !== '') {
            return;
        }

        $alt_text = $this->generate_alt_text($post, (string) ($settings['strategy'] ?? self::STRATEGY_FILENAME));

        if ($alt_text !== '') {
            update_post_meta($post->ID, '_wp_attachment_image_alt', sanitize_text_field($alt_text));
        }
    }

    /**
     * Fills the title, the caption and the description of a new image.
     *
     * The title WordPress gives by default is the file name, so it counts as
     * empty. A caption or a description that is already there (read from the
     * photo's metadata, for instance) is kept unless "overwrite" is on.
     *
     * @param \WP_Post $post Attachment
     * @param array<string, mixed> $settings Image settings
     */
    protected function fill_texts_on_upload(\WP_Post $post, array $settings): void
    {
        if (
            empty($settings['auto_title']) &&
            empty($settings['auto_caption']) &&
            empty($settings['auto_description'])
        ) {
            return;
        }

        $text = trim($this->resolver()->source_text($post));

        if ($text === '') {
            return;
        }

        $overwrite = !empty($settings['overwrite']);
        $raw_name = $this->raw_file_name($post);
        $changes = [];

        if (!empty($settings['auto_title'])) {
            $title = trim((string) $post->post_title);

            if (
                $overwrite ||
                $title === '' ||
                $title === $raw_name ||
                sanitize_title($title) === sanitize_title($raw_name)
            ) {
                $changes['post_title'] = $text;
            }
        }

        if (!empty($settings['auto_caption']) && ($overwrite || trim((string) $post->post_excerpt) === '')) {
            $changes['post_excerpt'] = $text;
        }

        if (!empty($settings['auto_description']) && ($overwrite || trim((string) $post->post_content) === '')) {
            $changes['post_content'] = $text;
        }

        /**
         * Filters the title, caption and description set on a new image.
         *
         * @param array<string, string> $changes post_title / post_excerpt / post_content to save
         * @param \WP_Post $post Attachment
         */
        $changes = apply_filters('seopulse_image_upload_texts', $changes, $post);

        if (!is_array($changes) || $changes === []) {
            return;
        }

        $allowed = array_intersect_key($changes, array_flip(['post_title', 'post_excerpt', 'post_content']));
        $allowed = array_map(static fn($value): string => sanitize_text_field((string) $value), $allowed);

        if ($allowed !== []) {
            $this->save_post_texts($post->ID, $allowed);
        }
    }

    /**
     * File name of an attachment, without its extension.
     */
    protected function raw_file_name(\WP_Post $post): string
    {
        $file = (string) get_attached_file($post->ID);

        return $file !== '' ? (string) pathinfo(basename($file), PATHINFO_FILENAME) : '';
    }

    /**
     * Saves the title, caption and description of an attachment.
     *
     * @param array<string, string> $texts post_title / post_excerpt / post_content
     */
    protected function save_post_texts(int $attachment_id, array $texts): void
    {
        wp_update_post(array_merge(['ID' => $attachment_id], $texts));
    }

    // ──────────────────────────────────────────────
    // BATCH FILL FOR EXISTING IMAGES
    // ──────────────────────────────────────────────

    /**
     * Fill alt text for existing images in batch
     *
     * The walk is driven by an ID cursor, not by a page offset: when images
     * without alt are the target, every filled image leaves the result set, so
     * an offset would skip the next ones. Each call returns `last_id`; the
     * client sends it back as `$after_id` to get the next batch.
     *
     * @param int $page Unused since 2.1.1, kept for callers of earlier versions
     * @param string|null $strategy Override strategy (null = use settings)
     * @param bool|null $overwrite Override overwrite setting (null = use settings)
     * @param int $after_id Cursor: only images with an ID greater than this one
     *
     * @return array{processed: int, updated: int, skipped: int, total: int, has_more: bool, last_id: int}
     */
    public function batch_fill(
        int $page = 1,
        ?string $strategy = null,
        ?bool $overwrite = null,
        int $after_id = 0,
    ): array {
        $settings = $this->get_settings();
        $strategy = $strategy ?? ($settings['strategy'] ?? self::STRATEGY_FILENAME);
        $overwrite = $overwrite ?? ($settings['overwrite'] ?? false);
        $after_id = max(0, $after_id);

        // One more than the batch size tells whether another batch follows.
        $batch_size = $this->batch_size();
        $image_ids = $this->fetch_batch_ids($after_id, $overwrite, $batch_size + 1);
        $has_more = count($image_ids) > $batch_size;
        $image_ids = array_slice($image_ids, 0, $batch_size);

        $updated = 0;
        $skipped = 0;
        $last_id = $after_id;

        foreach ($image_ids as $attachment_id) {
            $last_id = max($last_id, $attachment_id);
            $alt_text = $this->alt_for_attachment_id($attachment_id, $strategy);

            if ($alt_text !== '') {
                $this->store_alt($attachment_id, $alt_text);
                ++$updated;
            } else {
                ++$skipped;
            }
        }

        return [
            'processed' => count($image_ids),
            'updated' => $updated,
            'skipped' => $skipped,
            'total' => $this->count_remaining($after_id, $overwrite),
            'has_more' => $has_more,
            'last_id' => $last_id,
        ];
    }

    /**
     * Number of images a fill would handle (without changing anything).
     */
    public function count_fillable(bool $overwrite = false): int
    {
        return $this->count_remaining(0, $overwrite);
    }

    /**
     * IDs of the next images to process, in ascending order.
     *
     * @return array<int, int>
     */
    protected function fetch_batch_ids(int $after_id, bool $overwrite, int $limit): array
    {
        global $wpdb;

        $placeholders = self::mime_placeholders();
        $sql =
            "SELECT DISTINCT p.ID FROM {$wpdb->posts} p
             LEFT JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID AND pm.meta_key = '_wp_attachment_image_alt'
             WHERE p.post_type = 'attachment'
             AND p.post_status = 'inherit'
             AND p.post_mime_type IN ({$placeholders})
             AND p.ID > %d
             AND NOT EXISTS (SELECT 1 FROM {$wpdb->postmeta} d WHERE d.post_id = p.ID AND d.meta_key = '_seopulse_image_decorative' AND d.meta_value <> '')" .
            ($overwrite ? '' : " AND (pm.meta_id IS NULL OR pm.meta_value = '')") .
            ' ORDER BY p.ID ASC LIMIT %d';

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
        $ids = $wpdb->get_col($wpdb->prepare($sql, ...self::mime_types(), ...[$after_id, $limit]));

        return array_map('intval', is_array($ids) ? $ids : []);
    }

    /**
     * Number of images still to process after the cursor.
     */
    protected function count_remaining(int $after_id, bool $overwrite): int
    {
        global $wpdb;

        $placeholders = self::mime_placeholders();
        $sql =
            "SELECT COUNT(DISTINCT p.ID) FROM {$wpdb->posts} p
             LEFT JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID AND pm.meta_key = '_wp_attachment_image_alt'
             WHERE p.post_type = 'attachment'
             AND p.post_status = 'inherit'
             AND p.post_mime_type IN ({$placeholders})
             AND p.ID > %d
             AND NOT EXISTS (SELECT 1 FROM {$wpdb->postmeta} d WHERE d.post_id = p.ID AND d.meta_key = '_seopulse_image_decorative' AND d.meta_value <> '')" .
            ($overwrite ? '' : " AND (pm.meta_id IS NULL OR pm.meta_value = '')");

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
        return (int) $wpdb->get_var($wpdb->prepare($sql, ...self::mime_types(), ...[$after_id]));
    }

    /**
     * Alt text an attachment would get with a strategy ('' when none).
     */
    protected function alt_for_attachment_id(int $attachment_id, string $strategy): string
    {
        $post = get_post($attachment_id);

        if (!($post instanceof \WP_Post)) {
            return '';
        }

        return trim($this->generate_alt_text($post, $strategy));
    }

    /**
     * Saves the alt text of an attachment.
     */
    protected function store_alt(int $attachment_id, string $alt_text): void
    {
        update_post_meta($attachment_id, '_wp_attachment_image_alt', sanitize_text_field($alt_text));
    }

    /**
     * MIME types handled by Image SEO.
     *
     * @return array<int, string>
     */
    public static function mime_types(): array
    {
        /**
         * Filters the image MIME types handled by Image SEO.
         *
         * @param array<int, string> $types Default types (JPEG, PNG, WebP, GIF, AVIF)
         */
        $types = apply_filters('seopulse_image_mime_types', self::IMAGE_MIME_TYPES);

        if (!is_array($types)) {
            return self::IMAGE_MIME_TYPES;
        }

        $types = array_values(
            array_unique(
                array_filter(
                    array_map('strval', $types),
                    static fn(string $type): bool => (bool) preg_match('#^image/[a-z0-9.+-]+$#', $type),
                ),
            ),
        );

        return $types === [] ? self::IMAGE_MIME_TYPES : $types;
    }

    /**
     * File extensions handled by Image SEO.
     *
     * @return array<int, string>
     */
    public static function image_extensions(): array
    {
        /**
         * Filters the image file extensions handled by Image SEO.
         *
         * @param array<int, string> $extensions Default extensions
         */
        $extensions = apply_filters('seopulse_image_extensions', self::IMAGE_EXTENSIONS);

        if (!is_array($extensions)) {
            return self::IMAGE_EXTENSIONS;
        }

        $extensions = array_values(
            array_unique(
                array_filter(
                    array_map(static fn($ext): string => strtolower(ltrim((string) $ext, '.')), $extensions),
                    static fn(string $ext): bool => (bool) preg_match('/^[a-z0-9]{2,5}$/', $ext),
                ),
            ),
        );

        return $extensions === [] ? self::IMAGE_EXTENSIONS : $extensions;
    }

    /**
     * SQL placeholders for the handled MIME types ("%s, %s, ...").
     */
    public static function mime_placeholders(): string
    {
        return implode(', ', array_fill(0, count(self::mime_types()), '%s'));
    }

    // ──────────────────────────────────────────────
    // DIAGNOSTICS
    // ──────────────────────────────────────────────

    /**
     * Get summary of images missing alt text
     *
     * @return array{total_images: int, missing_alt: int, has_alt: int}
     */
    public function get_diagnostics(): array
    {
        global $wpdb;

        $placeholders = self::mime_placeholders();

        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- table names and fixed SQL fragments only; values go through prepare().
        $total = (int) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->posts}
                 WHERE post_type = 'attachment'
                 AND post_mime_type IN ({$placeholders})
                 AND post_status = 'inherit'",
                ...self::mime_types(),
            ),
        );
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- table names and fixed SQL fragments only; values go through prepare().
        $has_alt = (int) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(DISTINCT p.ID)
                 FROM {$wpdb->posts} p
                 LEFT JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id AND pm.meta_key = '_wp_attachment_image_alt'
                 WHERE p.post_type = 'attachment'
                 AND p.post_mime_type IN ({$placeholders})
                 AND p.post_status = 'inherit'
                 AND (
                     pm.meta_value != ''
                     OR EXISTS (SELECT 1 FROM {$wpdb->postmeta} d WHERE d.post_id = p.ID AND d.meta_key = '_seopulse_image_decorative' AND d.meta_value <> '')
                 )",
                ...self::mime_types(),
            ),
        );
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
        // phpcs:enable

        return [
            'total_images' => $total,
            'missing_alt' => $total - $has_alt,
            'has_alt' => $has_alt,
        ];
    }

    // ──────────────────────────────────────────────
    // ALT TEXT GENERATION
    // ──────────────────────────────────────────────

    /**
     * Generate alt text for an attachment based on the chosen strategy
     *
     * @param \WP_Post $post Attachment post
     * @param string $strategy Strategy to use
     *
     * @return string Generated alt text (may be empty)
     */
    public function generate_alt_text(\WP_Post $post, string $strategy): string
    {
        // An image marked decorative keeps its empty alt text on purpose
        if (
            function_exists('get_post_meta') &&
            (string) get_post_meta($post->ID, '_seopulse_image_decorative', true) !== ''
        ) {
            return '';
        }

        return $this->resolver()->generate($post, $strategy);
    }

    /**
     * The shared text resolver.
     */
    protected function resolver(): ImageAltResolver
    {
        return $this->resolver ??= new ImageAltResolver();
    }

    // ──────────────────────────────────────────────
    // IMAGE RENAMING ON UPLOAD
    // ──────────────────────────────────────────────

    /**
     * Rename uploaded image file to an SEO-friendly slug
     *
     * Hooked to `wp_handle_upload_prefilter` and `wp_handle_sideload_prefilter`, which fire before the file
     * is moved to wp-content/uploads. Modifying the name here means
     * WordPress stores the file with the new name — no URL rewriting needed.
     *
     * @param array{name: string, type: string, tmp_name: string, error: int, size: int} $file Upload data
     *
     * @return array{name: string, type: string, tmp_name: string, error: int, size: int}
     */
    public function rename_on_upload(array $file): array
    {
        // Only process allowed image types
        $mime = $file['type'] ?? '';
        if (!in_array($mime, self::mime_types(), true)) {
            return $file;
        }

        $original = $file['name'];
        $extension = strtolower(pathinfo($original, PATHINFO_EXTENSION));
        $basename = pathinfo($original, PATHINFO_FILENAME);

        // Skip if filename is already SEO-friendly
        if ($this->is_seo_friendly($basename)) {
            return $file;
        }

        $new_name = $this->generate_seo_filename($basename, $extension);

        /**
         * Filters the file name given to an uploaded image by the SEO rename.
         *
         * @param string $new_name New file name, with its extension
         * @param string $original Name of the uploaded file
         */
        $new_name = (string) apply_filters('seopulse_image_upload_filename', $new_name, $original);

        if ($new_name !== '' && $new_name !== $original) {
            $file['name'] = $new_name;
        }

        return $file;
    }

    /**
     * Cleans the name of any uploaded file: no accents, no capitals, no spaces.
     *
     * Unlike the SEO rename this keeps the words of the name and works on every
     * file type. A name with nothing left once cleaned is not touched.
     *
     * @param array{name: string, type: string, tmp_name: string, error: int, size: int} $file Upload data
     *
     * @return array{name: string, type: string, tmp_name: string, error: int, size: int}
     */
    public function clean_on_upload(array $file): array
    {
        $original = (string) ($file['name'] ?? '');

        if ($original === '') {
            return $file;
        }

        $cleaned = $this->clean_filename($original);

        /**
         * Filters the cleaned name of an uploaded file.
         *
         * @param string $cleaned Name after cleaning, with its extension
         * @param string $original Name of the uploaded file
         */
        $cleaned = (string) apply_filters('seopulse_image_cleaned_filename', $cleaned, $original);

        if ($cleaned !== '' && $cleaned !== $original) {
            $file['name'] = $cleaned;
        }

        return $file;
    }

    /**
     * "Café Été (1).JPG" becomes "cafe-ete-1.jpg".
     *
     * @param string $filename File name with its extension
     *
     * @return string Cleaned name, or the name unchanged when nothing usable is left
     */
    public function clean_filename(string $filename): string
    {
        $extension = strtolower((string) pathinfo($filename, PATHINFO_EXTENSION));
        $basename = (string) pathinfo($filename, PATHINFO_FILENAME);

        $clean = strtolower(remove_accents($basename));
        $clean = preg_replace('/[\s._]+/', '-', $clean) ?? '';
        $clean = preg_replace('/[^a-z0-9-]/', '', $clean) ?? '';
        $clean = trim((string) preg_replace('/-+/', '-', $clean), '-');

        if ($clean === '') {
            return $filename;
        }

        return $extension === '' ? $clean : $clean . '.' . $extension;
    }

    /**
     * Check if a filename is already SEO-friendly
     *
     * A SEO-friendly filename:
     * - Does not match known camera/screenshot patterns
     * - Contains at least one word character separated by dashes
     * - Is not purely numeric or a hex hash
     *
     * @param string $basename Filename without extension
     *
     * @return bool
     */
    public function is_seo_friendly(string $basename): bool
    {
        foreach (self::NON_SEO_PATTERNS as $pattern) {
            if (preg_match($pattern, $basename)) {
                return false;
            }
        }

        // Must contain at least one alphabetic word of 3+ chars separated by dashes/underscores
        if (!preg_match('/[a-z]{3,}/i', $basename)) {
            return false;
        }

        return true;
    }

    /**
     * Generate an SEO-friendly filename for an image
     *
     * Strategy:
     * 1. If a parent post ID is available (uploading from editor), use {post-slug}-{counter}
     * 2. Otherwise, sanitize the current filename
     *
     * @param string $basename Original filename without extension
     * @param string $extension File extension (jpg, png, webp)
     *
     * @return string New filename with extension
     */
    private function generate_seo_filename(string $basename, string $extension): string
    {
        // Check if we're uploading from a post editor context.
        // Only read $_REQUEST['post_id'] after verifying the WordPress upload nonce.
        $post_id = 0;
        if (
            isset($_REQUEST['post_id'], $_REQUEST['_wpnonce']) &&
            wp_verify_nonce(sanitize_text_field(wp_unslash($_REQUEST['_wpnonce'])), 'media-form')
        ) {
            $post_id = absint($_REQUEST['post_id']);
        }

        $parent = $post_id > 0 ? get_post($post_id) : null;
        $slug = $this->build_base_slug($basename, $parent instanceof \WP_Post ? $parent : null);

        // Append a counter to avoid collisions
        $slug = $this->make_unique_filename($slug, $extension);

        return $slug . '.' . $extension;
    }

    /**
     * Base slug of a renamed file: the parent post slug when there is one,
     * else the cleaned file name. Shared by the upload rename and the
     * Diagnostic rename so both give the same result.
     *
     * @param string $basename File name without extension
     * @param \WP_Post|null $parent Post the image belongs to
     */
    public function build_base_slug(string $basename, ?\WP_Post $parent = null): string
    {
        $slug = '';

        if ($parent instanceof \WP_Post) {
            if ((string) $parent->post_name !== '') {
                $slug = (string) $parent->post_name;
            } elseif ((string) $parent->post_title !== '') {
                $slug = sanitize_title((string) $parent->post_title);
            }
        }

        if ($slug === '') {
            $slug = $this->slugify_filename($basename);
        }

        // Truncate slug to max length
        if (mb_strlen($slug) > self::RENAME_MAX_LENGTH) {
            $slug = mb_substr($slug, 0, self::RENAME_MAX_LENGTH);
            // Don't end on a partial word — trim back to last dash
            $last_dash = strrpos($slug, '-');
            if ($last_dash !== false && $last_dash > 10) {
                $slug = substr($slug, 0, $last_dash);
            }
        }

        return $slug;
    }

    /**
     * Turns a raw file name into a clean ASCII slug.
     *
     * Accents are transliterated, not dropped:
     * "Café Été" → "cafe-ete", "IMG_2025 Façade rénovée" → "2025-facade-renovee".
     * A name with no Latin letter left (CJK, for instance) becomes "image".
     *
     * @param string $basename Raw file name without extension
     *
     * @return string Sanitized slug
     */
    public function slugify_filename(string $basename): string
    {
        // Strip known camera prefixes
        $clean = preg_replace(
            '/^(IMG|DSC|DCIM|DSCN|PANO|Screenshot|Screen\s?Shot|photo|image)[_\-\s]*/i',
            '',
            $basename,
        );
        $clean = $clean ?? $basename;

        // sanitize_title() keeps underscores and turns accents into ASCII
        $clean = str_replace('_', '-', $clean);
        $clean = sanitize_title($clean);

        // Drop what could not be transliterated (percent-encoded bytes)
        $clean = preg_replace('/%[0-9a-f]{2}/i', '', $clean) ?? $clean;
        $clean = preg_replace('/[^a-z0-9\-]/', '', strtolower($clean)) ?? '';
        $clean = preg_replace('/-+/', '-', $clean) ?? '';
        $clean = trim($clean, '-');

        // If still empty or purely numeric, use a generic slug
        if ($clean === '' || preg_match('/^\d+$/', $clean)) {
            $clean = 'image';
        }

        return $clean;
    }

    /**
     * Append a counter to the slug to ensure no file collision
     *
     * Checks a directory (the current uploads directory by default) for
     * existing files and increments the counter until a unique name is found.
     *
     * @param string $slug Base slug
     * @param string $extension File extension
     * @param string|null $dir Directory to check (null = current uploads directory)
     *
     * @return string Slug with counter (e.g., "my-article-01")
     */
    public function make_unique_filename(string $slug, string $extension, ?string $dir = null): string
    {
        if ($dir === null) {
            $upload_dir = wp_upload_dir();
            $dir = (string) $upload_dir['path'];
        }

        $dir = trailingslashit($dir);

        // Start with -01 suffix
        $counter = 1;
        $candidate = $slug . '-' . str_pad((string) $counter, 2, '0', STR_PAD_LEFT);

        while (file_exists($dir . $candidate . '.' . $extension)) {
            ++$counter;
            $candidate = $slug . '-' . str_pad((string) $counter, 2, '0', STR_PAD_LEFT);

            // Safety: bail after 999 to avoid infinite loop
            if ($counter > 999) {
                $candidate = $slug . '-' . wp_generate_password(4, false);
                break;
            }
        }

        return $candidate;
    }

    // ──────────────────────────────────────────────
    // SETTINGS
    // ──────────────────────────────────────────────

    /**
     * Images handled by one step of Batch Fill (a setting, 100 by default).
     */
    protected function batch_size(): int
    {
        return ImageSettings::batch_size();
    }

    /**
     * Get image alt settings
     *
     * @return array{enabled: bool, strategy: string, overwrite: bool, rename_enabled: bool, bulk_rename_enabled:
     *     bool, auto_title: bool, auto_caption: bool, auto_description: bool, clean_filename: bool}
     */
    public function get_settings(): array
    {
        /** @var array{enabled: bool, strategy: string, overwrite: bool, rename_enabled: bool, bulk_rename_enabled: bool, auto_title: bool, auto_caption: bool, auto_description: bool, clean_filename: bool} */
        return ImageSettings::upload();
    }

    /**
     * Save image alt settings
     *
     * @param array<string, mixed> $settings Settings to save
     *
     * @return bool
     */
    public function save_settings(array $settings): bool
    {
        ImageSettings::save(['upload' => $settings]);

        return true;
    }

    // ──────────────────────────────────────────────
    // HELPERS
    // ──────────────────────────────────────────────

    /**
     * Whether renaming existing files from the Diagnostic is allowed.
     *
     * Off by default: renaming moves the file on disk and only the parent
     * post is updated, so images used elsewhere would break.
     */
    public function is_bulk_rename_enabled(): bool
    {
        return !empty($this->get_settings()['bulk_rename_enabled']);
    }

    /**
     * Invalidates the cached Diagnostic lists (call after a file changes).
     */
    public static function bump_generation(): void
    {
        update_option(self::GENERATION_OPTION, (string) microtime(true), false);
    }
}
