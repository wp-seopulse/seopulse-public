<?php

/**
 * Keyword index read with one prepared query on wp_postmeta joined to wp_posts.
 *
 * The index is stored as rows `_seopulse_kw_idx` (one per normalised keyword of a content) and
 * `_seopulse_kw_main` (one row, the normalised main keyword). The lookup is an equality on
 * meta_key + meta_value, never a LIKE on serialised data: it reads only the index rows, it is
 * exact, and it does not depend on how the keywords were originally typed.
 *
 * @package SEOPulse\Modules\Content
 * @since 1.9.5
 */

declare(strict_types=1);

namespace SEOPulse\Modules\Content;

if (!defined('ABSPATH')) {
    exit();
}

final class WpdbKeywordUsageStore implements KeywordUsageStore
{
    /**
     * @param list<string> $statuses
     * @param list<string> $postTypes
     */
    public function __construct(private array $statuses, private array $postTypes)
    {
    }

    public function find(string $normalizedKeyword, array $indexKeys, array $excludeIds, int $limit): array
    {
        global $wpdb;

        if ($normalizedKeyword === '' || $indexKeys === [] || $this->statuses === [] || $this->postTypes === []) {
            return [];
        }

        $limit = max(1, min(50, $limit));

        $keyMarks = implode(',', array_fill(0, count($indexKeys), '%s'));
        $statusMarks = implode(',', array_fill(0, count($this->statuses), '%s'));
        $typeMarks = implode(',', array_fill(0, count($this->postTypes), '%s'));

        $args = [KeywordIndex::INDEX_PREFIX, KeywordIndex::MAIN_PREFIX];
        $args = array_merge($args, $indexKeys, [$normalizedKeyword], $this->statuses, $this->postTypes);

        $excludeSql = '';
        $excludeIds = array_values(array_filter(array_map('intval', $excludeIds), static fn(int $id): bool => $id > 0));
        if ($excludeIds !== []) {
            $excludeSql = ' AND pm.post_id NOT IN (' . implode(',', array_fill(0, count($excludeIds), '%d')) . ')';
            $args = array_merge($args, $excludeIds);
        }

        $args[] = $limit;

        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- placeholders are generated above, values are passed to prepare().
        // phpcs:disable WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- table names and fixed SQL fragments only; values go through prepare().
        $sql = $wpdb->prepare(
            "SELECT pm.post_id AS post_id, MAX(mm.meta_id IS NOT NULL) AS is_primary
             FROM {$wpdb->postmeta} pm
             INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
             LEFT JOIN {$wpdb->postmeta} mm ON mm.post_id = pm.post_id AND mm.meta_key = REPLACE(pm.meta_key, %s, %s) AND mm.meta_value = pm.meta_value
             WHERE pm.meta_key IN ($keyMarks)
               AND pm.meta_value = %s
               AND p.post_status IN ($statusMarks)
               AND p.post_type IN ($typeMarks)
               $excludeSql
             GROUP BY pm.post_id
             ORDER BY is_primary DESC, MAX(p.post_modified_gmt) DESC
             LIMIT %d",
            $args,
        );
        // phpcs:enable WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
        // phpcs:enable

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- the index is read live on purpose: a cached answer would be wrong right after an edit. table names and fixed SQL fragments only; values go through prepare().
        $rows = $wpdb->get_results((string) $sql, ARRAY_A);

        $out = [];
        foreach ((array) $rows as $row) {
            $out[] = ['post_id' => (int) $row['post_id'], 'is_primary' => (int) $row['is_primary'] === 1];
        }

        return $out;
    }
}
