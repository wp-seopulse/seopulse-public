<?php

/**
 * WP-CLI command: wp seopulse images
 *
 * Audit of the image library, alt text filling, safe rename and usage scan, without opening the Diagnostic.
 *
 * @package SEOPulse\Core\CLI
 * @since 2.1.1
 */

declare(strict_types=1);

namespace SEOPulse\Core\CLI;

if (!defined('ABSPATH')) {
    exit();
}

use SEOPulse\Core\Module\ModuleManager;
use SEOPulse\Services\ImageAltFiller;
use SEOPulse\Services\ImageAudit;
use SEOPulse\Services\ImageRenamer;
use SEOPulse\Services\ImageUsageIndex;

/**
 * Image SEO tools.
 */
class ImagesCommand extends BaseCommand
{
    /**
     * Counts the problems of the image library: missing alt text, poor file names, heavy files, unused images.
     *
     * ## OPTIONS
     *
     * [--issue=<issue>]
     * : List the images with one problem instead of the summary. Options: missing_alt, poor_filename, large_size,
     * unused
     *
     * [--format=<format>]
     * : Output format. Options: table, json, csv. Default: table
     *
     * ## EXAMPLES
     *
     *     # Summary of the library
     *     wp seopulse images audit
     *
     *     # The images that have no alt text, as CSV
     *     wp seopulse images audit --issue=missing_alt --format=csv
     *
     * @param array<string> $args Positional arguments
     * @param array<string, mixed> $assoc Associative arguments
     * @return void
     */
    public function audit(array $args, array $assoc): void
    {
        $this->require_module();

        $issue = isset($assoc['issue']) ? (string) $assoc['issue'] : '';

        if ($issue !== '' && !in_array($issue, ImageAudit::ISSUES, true)) {
            $this->error('Unknown issue "' . $issue . '". Use: ' . implode(', ', ImageAudit::ISSUES) . '.');
        }

        $result = (new ImageAudit())->run();

        if ($issue !== '') {
            if ($issue === 'unused' && $result['summary']['unused'] === null) {
                $this->error(
                    'Run "wp seopulse images scan-usage" first: the unused images are only known after a '
                        . 'complete scan.',
                );
            }

            $rows = array_map(
                static fn(array $item): array => [
                    'id' => $item['id'],
                    'file' => $item['file'],
                    'size_kb' => (int) round($item['size'] / 1024),
                    'alt' => $item['alt'],
                ],
                $result['items'][$issue],
            );

            $this->format_items($rows, ['id', 'file', 'size_kb', 'alt'], $assoc);

            return;
        }

        $summary = $result['summary'];
        $rows = [
            ['metric' => 'images', 'value' => $summary['total']],
            ['metric' => 'missing_alt', 'value' => $summary['missing_alt']],
            ['metric' => 'decorative', 'value' => $summary['decorative']],
            ['metric' => 'poor_filename', 'value' => $summary['poor_filename']],
            [
                'metric' => 'large_size (> ' . (int) round($summary['size_threshold'] / 1024) . ' KB)',
                'value' => $summary['large_size'],
            ],
            ['metric' => 'unused', 'value' => $summary['unused'] ?? 'run scan-usage'],
            ['metric' => 'total_size_mb', 'value' => round($summary['total_bytes'] / 1048576, 1)],
        ];

        foreach ($summary['formats'] as $format => $count) {
            $rows[] = ['metric' => 'format_' . $format, 'value' => $count];
        }

        $this->format_items($rows, ['metric', 'value'], $assoc);
    }

    /**
     * Fills the missing alt text with the strategy of the Image SEO settings. Images marked decorative are skipped.
     *
     * ## OPTIONS
     *
     * [--overwrite]
     * : Replace the alt text that already exists.
     *
     * [--strategy=<strategy>]
     * : Where the text comes from. Default: the setting. Options: filename, title, parent_title
     *
     * [--dry-run]
     * : Count what would be filled, change nothing.
     *
     * [--yes]
     * : Do not ask for confirmation when overwriting.
     *
     * ## EXAMPLES
     *
     *     wp seopulse images fill-alt
     *     wp seopulse images fill-alt --strategy=title --dry-run
     *
     * @subcommand fill-alt
     *
     * @param array<string> $args Positional arguments
     * @param array<string, mixed> $assoc Associative arguments
     * @return void
     */
    public function fill_alt(array $args, array $assoc): void
    {
        $this->require_module();

        $overwrite = isset($assoc['overwrite']);
        $strategy = isset($assoc['strategy']) ? (string) $assoc['strategy'] : null;
        $dry_run = isset($assoc['dry-run']);
        $filler = new ImageAltFiller();

        if ($overwrite && !$dry_run) {
            $this->confirm('This replaces the alt text of every image. Continue?');
        }

        if ($dry_run) {
            $this->log(
                sprintf('%d image(s) would be handled. Nothing was changed.', $filler->count_fillable($overwrite)),
            );

            return;
        }

        $updated = 0;
        $skipped = 0;
        $after = 0;

        do {
            $batch = $filler->batch_fill(1, $strategy, $overwrite, $after);

            $updated += $batch['updated'];
            $skipped += $batch['skipped'];
            $after = $batch['last_id'];
        } while ($batch['has_more']);

        ImageAltFiller::bump_generation();

        $this->success(sprintf('%d alt text(s) filled, %d image(s) skipped.', $updated, $skipped));
    }

    /**
     * Renames image files to SEO-friendly names and rewrites every address (content, custom fields, options). A 301
     * redirect is added when the Redirections module is on. Each rename can be undone.
     *
     * ## OPTIONS
     *
     * [<attachment_id>...]
     * : Images to rename. Default: every image whose file name is not SEO-friendly.
     *
     * [--name=<name>]
     * : New file name, without extension (a single image only).
     *
     * [--no-redirect]
     * : Do not add 301 redirects.
     *
     * [--dry-run]
     * : Show what would be renamed and rewritten, change nothing.
     *
     * [--limit=<number>]
     * : Rename at most this many images. Default: 50
     *
     * [--yes]
     * : Do not ask for confirmation.
     *
     * ## EXAMPLES
     *
     *     wp seopulse images rename --dry-run
     *     wp seopulse images rename 123 --name=red-oak-chair
     *     wp seopulse images rename --limit=20 --yes
     *
     * @param array<string> $args Positional arguments
     * @param array<string, mixed> $assoc Associative arguments
     * @return void
     */
    public function rename(array $args, array $assoc): void
    {
        $this->require_module();

        $filler = new ImageAltFiller();

        if (!$filler->is_bulk_rename_enabled()) {
            $this->error('Renaming existing files is turned off. Turn it on in the Image SEO settings first.');
        }

        $renamer = new ImageRenamer();
        $ids = array_values(array_filter(array_map('absint', $args)));
        $name = isset($assoc['name']) ? sanitize_file_name((string) $assoc['name']) : '';
        $limit = max(1, (int) ($assoc['limit'] ?? 50));

        if ($name !== '' && count($ids) !== 1) {
            $this->error('--name needs exactly one image ID.');
        }

        if ($ids === []) {
            $ids = $this->poorly_named_ids($filler, $limit);
        }

        $ids = array_slice($ids, 0, $limit);

        if ($ids === []) {
            $this->success('Every image already has a clean file name.');

            return;
        }

        $dry_run = isset($assoc['dry-run']);

        if (!$dry_run) {
            $this->confirm(sprintf('Rename %d image file(s) and rewrite their addresses?', count($ids)));
        }

        $rows = [];
        $done = 0;
        $failed = 0;

        foreach ($ids as $id) {
            $base = $name !== '' ? $name : $renamer->suggest($id);

            if ($base instanceof \WP_Error) {
                ++$failed;
                $rows[] = ['id' => $id, 'new_name' => '', 'rewritten' => '', 'status' => $base->get_error_message()];
                continue;
            }

            if ($dry_run) {
                $preview = $renamer->preview($id, $base);

                if ($preview instanceof \WP_Error) {
                    ++$failed;
                    $rows[] = [
                        'id' => $id,
                        'new_name' => $base,
                        'rewritten' => '',
                        'status' => $preview->get_error_message(),
                    ];
                    continue;
                }

                $refs = $preview['references'];
                $rows[] = [
                    'id' => $id,
                    'new_name' => $preview['new_base'],
                    'rewritten' => $refs['posts']['rows'] + $refs['postmeta']['rows'] + $refs['options']['rows'],
                    'status' => 'ready',
                ];
                continue;
            }

            $entry = $renamer->rename($id, $base, !isset($assoc['no-redirect']));

            if ($entry instanceof \WP_Error) {
                ++$failed;
                $rows[] = [
                    'id' => $id,
                    'new_name' => $base,
                    'rewritten' => '',
                    'status' => $entry->get_error_message(),
                ];
                continue;
            }

            ++$done;
            $rows[] = [
                'id' => $id,
                'new_name' => $entry['new_base'],
                'rewritten' => array_sum($entry['replaced']),
                'status' => 'renamed (undo: ' . $entry['id'] . ')',
            ];
        }

        $this->format_items($rows, ['id', 'new_name', 'rewritten', 'status'], $assoc);

        if ($dry_run) {
            $this->log('Nothing was changed.');

            return;
        }

        $message = sprintf('%d image(s) renamed, %d failed.', $done, $failed);

        if ($failed > 0 && $done === 0) {
            $this->error($message);
        }

        $this->success($message . ' Undo one with: wp seopulse images undo <undo id>');
    }

    /**
     * Undoes a rename from the journal: files, addresses and redirects are put back.
     *
     * ## OPTIONS
     *
     * [<entry_id>]
     * : Journal entry to undo (shown by "rename"). Without it, the journal is listed.
     *
     * ## EXAMPLES
     *
     *     wp seopulse images undo
     *     wp seopulse images undo 7
     *
     * @param array<string> $args Positional arguments
     * @param array<string, mixed> $assoc Associative arguments
     * @return void
     */
    public function undo(array $args, array $assoc): void
    {
        $this->require_module();

        $renamer = new ImageRenamer();

        if ($args === []) {
            $rows = [];

            foreach ($renamer->log() as $entry) {
                $rows[] = [
                    'entry' => $entry['id'],
                    'image' => $entry['attachment_id'],
                    'from' => $entry['old_base'],
                    'to' => $entry['new_base'],
                    'status' => !empty($entry['undone']) ? 'undone' : 'done',
                ];
            }

            $this->format_items($rows, ['entry', 'image', 'from', 'to', 'status'], $assoc);

            return;
        }

        $result = $renamer->undo(absint($args[0]));

        if ($result instanceof \WP_Error) {
            $this->error($result->get_error_message());
        }

        $this->success('Rename undone.');
    }

    /**
     * Scans the content, custom fields and options to find which images are really used. Needed for the "unused"
     * results.
     *
     * ## EXAMPLES
     *
     *     wp seopulse images scan-usage
     *
     * @subcommand scan-usage
     *
     * @param array<string> $args Positional arguments
     * @param array<string, mixed> $assoc Associative arguments
     * @return void
     */
    public function scan_usage(array $args, array $assoc): void
    {
        $this->require_module();

        $index = new ImageUsageIndex();
        $index->reset();

        do {
            $status = $index->step();
        } while ($status['status'] === 'running');

        ImageAltFiller::bump_generation();

        $this->success(
            sprintf('%d image(s) found in use after scanning %d item(s).', $status['used_count'], $status['scanned']),
        );
    }

    /**
     * IDs of the images whose file name is not SEO-friendly, oldest first.
     *
     * @return array<int, int>
     */
    private function poorly_named_ids(ImageAltFiller $filler, int $limit): array
    {
        $ids = [];
        $after = 0;

        do {
            $page = $this->image_page($after);

            foreach ($page as $id => $file) {
                $after = max($after, $id);

                if (
                    in_array(
                        strtolower((string) pathinfo($file, PATHINFO_EXTENSION)),
                        ImageAltFiller::image_extensions(),
                        true,
                    ) &&
                    !$filler->is_seo_friendly((string) pathinfo($file, PATHINFO_FILENAME))
                ) {
                    $ids[] = $id;
                }
            }
        } while (count($page) === 500 && count($ids) < $limit);

        return $ids;
    }

    /**
     * @return array<int, string> Attachment ID => file, after an ID
     */
    private function image_page(int $after_id): array
    {
        global $wpdb;

        $placeholders = ImageAltFiller::mime_placeholders();

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- placeholders are fixed %s tokens
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names and fixed SQL fragments only; values go through prepare().
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT p.ID AS id, pm.meta_value AS file FROM {$wpdb->posts} p
                 INNER JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id AND pm.meta_key = '_wp_attached_file'
                 WHERE p.post_type = 'attachment' AND p.post_status = 'inherit'
                   AND p.post_mime_type IN ({$placeholders}) AND p.ID > %d
                 ORDER BY p.ID ASC LIMIT 500",
                ...array_merge(ImageAltFiller::mime_types(), [$after_id]),
            ),
        );
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

        $out = [];

        foreach (is_array($rows) ? $rows : [] as $row) {
            $out[(int) $row->id] = (string) $row->file;
        }

        return $out;
    }

    private function require_module(): void
    {
        if (!ModuleManager::instance()->isModuleEnabled('images')) {
            $this->error('The Images module is turned off.');
        }
    }
}
