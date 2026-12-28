<?php

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery
// phpcs:disable WordPress.DB.DirectDatabaseQuery.NoCaching

/**
 * Audit of the image library: what the Diagnostic shows, in one pass and without a screen (WP-CLI).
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
 * ImageAudit class
 */
class ImageAudit
{
    public const ISSUES = ['missing_alt', 'poor_filename', 'large_size', 'unused'];

    private const PAGE = 500;

    private ImageAltFiller $filler;

    public function __construct(?ImageAltFiller $filler = null)
    {
        $this->filler = $filler ?? new ImageAltFiller();
    }

    /**
     * Walks the library and counts the problems.
     *
     * "unused" is only filled when a complete usage scan exists (see ImageUsageIndex).
     *
     * @return array{summary: array<string, mixed>, items: array<string, array<int, array<string, mixed>>>}
     */
    public function run(): array
    {
        $threshold = ImageSettings::size_threshold_bytes();
        $usage = $this->usage();
        $used = $usage['complete'] ? array_flip($usage['ids']) : [];

        $summary = [
            'total' => 0,
            'missing_alt' => 0,
            'decorative' => 0,
            'poor_filename' => 0,
            'large_size' => 0,
            'unused' => $usage['complete'] ? 0 : null,
            'total_bytes' => 0,
            'size_threshold' => $threshold,
            'formats' => [],
        ];
        $items = array_fill_keys(self::ISSUES, []);
        $after = 0;

        do {
            $rows = $this->page($after, self::PAGE);

            foreach ($rows as $row) {
                $id = (int) $row['id'];
                $after = max($after, $id);
                $file = (string) $row['file'];
                $name = basename($file);
                $ext = strtolower((string) pathinfo($name, PATHINFO_EXTENSION));
                $ext = $ext === 'jpeg' ? 'jpg' : $ext;
                $size = $file !== '' ? $this->file_size($file) : 0;

                ++$summary['total'];
                $summary['total_bytes'] += $size;
                $summary['formats'][$ext] = ($summary['formats'][$ext] ?? 0) + 1;

                $entry = ['id' => $id, 'file' => $file, 'alt' => (string) $row['alt'], 'size' => $size];

                if (trim((string) $row['alt']) === '') {
                    if (!empty($row['decorative'])) {
                        ++$summary['decorative'];
                    } else {
                        ++$summary['missing_alt'];
                        $items['missing_alt'][] = $entry;
                    }
                }

                if (!$this->filler->is_seo_friendly((string) pathinfo($name, PATHINFO_FILENAME))) {
                    ++$summary['poor_filename'];
                    $items['poor_filename'][] = $entry;
                }

                if ($size >= $threshold) {
                    ++$summary['large_size'];
                    $items['large_size'][] = $entry;
                }

                if ($usage['complete'] && !isset($used[$id])) {
                    ++$summary['unused'];
                    $items['unused'][] = $entry;
                }
            }
        } while (count($rows) === self::PAGE);

        ksort($summary['formats']);

        return ['summary' => $summary, 'items' => $items];
    }

    /**
     * @return array{complete: bool, ids: array<int, int>}
     */
    protected function usage(): array
    {
        $index = new ImageUsageIndex();

        return $index->is_complete()
            ? ['complete' => true, 'ids' => $index->used_ids()]
            : ['complete' => false, 'ids' => []];
    }

    /**
     * The next images after an ID.
     *
     * @return array<int, array{id: int, file: string, alt: string, decorative: bool}>
     */
    protected function page(int $after_id, int $limit): array
    {
        global $wpdb;

        $placeholders = ImageAltFiller::mime_placeholders();

        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- placeholders are fixed %s tokens
        // phpcs:disable WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names and fixed SQL fragments only; values go through prepare().
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT p.ID AS id, pm_file.meta_value AS file, pm_alt.meta_value AS alt, pm_deco.meta_value AS decorative
                 FROM {$wpdb->posts} p
                 LEFT JOIN {$wpdb->postmeta} pm_file ON p.ID = pm_file.post_id AND pm_file.meta_key = '_wp_attached_file'
                 LEFT JOIN {$wpdb->postmeta} pm_alt ON p.ID = pm_alt.post_id AND pm_alt.meta_key = '_wp_attachment_image_alt'
                 LEFT JOIN {$wpdb->postmeta} pm_deco ON p.ID = pm_deco.post_id AND pm_deco.meta_key = '" .
                    ImageMediaOptions::DECORATIVE .
                    "'
                 WHERE p.post_type = 'attachment' AND p.post_status = 'inherit'
                   AND p.post_mime_type IN ({$placeholders}) AND p.ID > %d
                 GROUP BY p.ID ORDER BY p.ID ASC LIMIT %d",
                ...array_merge(ImageAltFiller::mime_types(), [$after_id, $limit]),
            ),
        );
        // phpcs:enable WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

        $out = [];

        foreach (is_array($rows) ? $rows : [] as $row) {
            $out[] = [
                'id' => (int) $row->id,
                'file' => (string) $row->file,
                'alt' => (string) $row->alt,
                'decorative' => (string) $row->decorative !== '',
            ];
        }

        return $out;
    }

    /**
     * Size on the disk of a file of the uploads folder (0 when it is not there).
     */
    protected function file_size(string $relative): int
    {
        $uploads = wp_get_upload_dir();
        $path = rtrim((string) ($uploads['basedir'] ?? ''), '/') . '/' . $relative;

        return is_file($path) ? (int) filesize($path) : 0;
    }
}
