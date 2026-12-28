<?php

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery
// phpcs:disable WordPress.DB.DirectDatabaseQuery.NoCaching

/**
 * Finds and rewrites the media addresses stored in the database.
 *
 * Used by the safe rename: content and excerpts of every post, custom fields (page builders included,
 * JSON and serialized values understood) and options (widgets, theme settings). Revisions are left alone.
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
 * ImageReferenceStore class
 */
class ImageReferenceStore
{
    private const CHUNK = 200;

    private const ITEMS_SHOWN = 10;

    /** Custom fields that describe the file itself, never an address in content. */
    private const META_SKIP = ['_wp_attached_file', '_wp_attachment_metadata', '_wp_attachment_backup_sizes'];

    /**
     * Looks for the old addresses and, when asked, replaces them.
     *
     * @param array<string, string> $map Old path => new path (paths start with the uploads folder,
     *     "/wp-content/uploads/2024/05/pic.jpg")
     * @param bool $apply False only counts what would change
     *
     * @return array{posts: array{rows: int, replacements: int}, postmeta: array{rows: int, replacements: int},
     *     options: array{rows: int, replacements: int}, items: array<int, array{type: string, id: int, title: string}>}
     */
    public function rewrite(array $map, bool $apply): array
    {
        $result = [
            'posts' => ['rows' => 0, 'replacements' => 0],
            'postmeta' => ['rows' => 0, 'replacements' => 0],
            'options' => ['rows' => 0, 'replacements' => 0],
            'items' => [],
        ];

        $needles = self::needles($map);

        if ($needles === []) {
            return $result;
        }

        $this->rewrite_posts($map, $needles, $apply, $result);
        $this->rewrite_postmeta($map, $needles, $apply, $result);
        $this->rewrite_options($map, $needles, $apply, $result);

        return $result;
    }

    /**
     * Beginnings of the old paths, without the extension, the size and "-scaled": one per image.
     *
     * @param array<string, string> $map
     *
     * @return array<int, string>
     */
    public static function needles(array $map): array
    {
        $needles = [];

        foreach (array_keys($map) as $old) {
            $root = (string) preg_replace('/(?:-\d+x\d+)?\.[A-Za-z0-9]+$/', '', $old);
            $root = (string) preg_replace('/-scaled$/', '', $root);

            if ($root !== '') {
                $needles[$root] = $root;
            }
        }

        return array_values($needles);
    }

    /**
     * SQL condition (and its values) that selects the rows of a column which may hold one of the addresses.
     *
     * @param array<int, string> $needles
     *
     * @return array{0: string, 1: array<int, string>}
     */
    private function condition(string $column, array $needles): array
    {
        global $wpdb;

        $parts = [];
        $values = [];

        foreach ($needles as $needle) {
            $parts[] = "$column LIKE %s";
            $values[] = '%' . $wpdb->esc_like($needle) . '%';
            $parts[] = "$column LIKE %s";
            $values[] = '%' . $wpdb->esc_like(str_replace('/', '\\/', $needle)) . '%';
        }

        return ['(' . implode(' OR ', $parts) . ')', $values];
    }

    /**
     * @param array<string, string> $map
     * @param array<int, string> $needles
     * @param array<string, mixed> $result
     */
    private function rewrite_posts(array $map, array $needles, bool $apply, array &$result): void
    {
        global $wpdb;

        [$content_sql, $content_values] = $this->condition('post_content', $needles);
        [$excerpt_sql, $excerpt_values] = $this->condition('post_excerpt', $needles);

        $after = 0;

        do {
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- fragments built from fixed strings, values prepared
            // phpcs:disable WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names and fixed SQL fragments only; values go through prepare().
            $rows = $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT ID, post_title, post_content, post_excerpt FROM {$wpdb->posts}
                     WHERE ID > %d AND post_type NOT IN ('revision', 'attachment', 'auto-draft')
                       AND ($content_sql OR $excerpt_sql)
                     ORDER BY ID ASC LIMIT %d",
                    ...array_merge([$after], $content_values, $excerpt_values, [self::CHUNK]),
                ),
            );
            // phpcs:enable WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

            $rows = is_array($rows) ? $rows : [];

            foreach ($rows as $row) {
                $after = (int) $row->ID;

                [$content, $n1] = ImageReferences::replace((string) $row->post_content, $map);
                [$excerpt, $n2] = ImageReferences::replace((string) $row->post_excerpt, $map);

                if ($n1 + $n2 === 0) {
                    continue;
                }

                ++$result['posts']['rows'];
                $result['posts']['replacements'] += $n1 + $n2;

                if (count($result['items']) < self::ITEMS_SHOWN) {
                    $result['items'][] = [
                        'type' => 'post',
                        'id' => (int) $row->ID,
                        'title' => (string) $row->post_title,
                    ];
                }

                if ($apply) {
                    $wpdb->update(
                        $wpdb->posts,
                        ['post_content' => $content, 'post_excerpt' => $excerpt],
                        ['ID' => (int) $row->ID],
                    );

                    if (function_exists('clean_post_cache')) {
                        clean_post_cache((int) $row->ID);
                    }
                }
            }
        } while (count($rows) === self::CHUNK);
    }

    /**
     * @param array<string, string> $map
     * @param array<int, string> $needles
     * @param array<string, mixed> $result
     */
    private function rewrite_postmeta(array $map, array $needles, bool $apply, array &$result): void
    {
        global $wpdb;

        [$sql, $values] = $this->condition('meta_value', $needles);

        $after = 0;

        do {
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- fragments built from fixed strings, values prepared
            // phpcs:disable WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names and fixed SQL fragments only; values go through prepare().
            $rows = $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT meta_id, post_id, meta_key, meta_value FROM {$wpdb->postmeta}
                     WHERE meta_id > %d AND $sql ORDER BY meta_id ASC LIMIT %d",
                    ...array_merge([$after], $values, [self::CHUNK]),
                ),
            );
            // phpcs:enable WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

            $rows = is_array($rows) ? $rows : [];

            foreach ($rows as $row) {
                $after = (int) $row->meta_id;

                if (in_array((string) $row->meta_key, self::META_SKIP, true)) {
                    continue;
                }

                [$value, $n] = ImageReferences::replace((string) $row->meta_value, $map);

                if ($n === 0) {
                    continue;
                }

                ++$result['postmeta']['rows'];
                $result['postmeta']['replacements'] += $n;

                if ($apply) {
                    $wpdb->update($wpdb->postmeta, ['meta_value' => $value], ['meta_id' => (int) $row->meta_id]);
                    wp_cache_delete((int) $row->post_id, 'post_meta');
                }
            }
        } while (count($rows) === self::CHUNK);
    }

    /**
     * @param array<string, string> $map
     * @param array<int, string> $needles
     * @param array<string, mixed> $result
     */
    private function rewrite_options(array $map, array $needles, bool $apply, array &$result): void
    {
        global $wpdb;

        [$sql, $values] = $this->condition('option_value', $needles);

        $after = 0;

        do {
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- fragments built from fixed strings, values prepared
            // phpcs:disable WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names and fixed SQL fragments only; values go through prepare().
            $rows = $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT option_id, option_name, option_value FROM {$wpdb->options}
                     WHERE option_id > %d AND option_name NOT LIKE %s AND option_name NOT LIKE %s AND option_name NOT LIKE %s
                       AND $sql ORDER BY option_id ASC LIMIT %d",
                    ...array_merge(
                        [
                            $after,
                            $wpdb->esc_like('_transient_') . '%',
                            $wpdb->esc_like('_site_transient_') . '%',
                            $wpdb->esc_like('seopulse_image_') . '%',
                        ],
                        $values,
                        [self::CHUNK],
                    ),
                ),
            );
            // phpcs:enable WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

            $rows = is_array($rows) ? $rows : [];

            foreach ($rows as $row) {
                $after = (int) $row->option_id;

                [$value, $n] = ImageReferences::replace((string) $row->option_value, $map);

                if ($n === 0) {
                    continue;
                }

                ++$result['options']['rows'];
                $result['options']['replacements'] += $n;

                if ($apply) {
                    $wpdb->update($wpdb->options, ['option_value' => $value], ['option_id' => (int) $row->option_id]);
                    wp_cache_delete((string) $row->option_name, 'options');
                    wp_cache_delete('alloptions', 'options');
                    wp_cache_delete('notoptions', 'options');
                }
            }
        } while (count($rows) === self::CHUNK);
    }
}
