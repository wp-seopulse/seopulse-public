<?php

/**
 * Candidates for the internal link suggestions.
 *
 * The list of candidates is searched in the titles and slugs first, in the text only when those give
 * few answers, and cached for a few minutes (see LinkCandidateCache). The contents themselves are then
 * read by primary key.
 *
 * Only public contents: published, without a password, of the allowed types. The text is cut to its
 * first characters: enough to judge relevance, and it keeps the answer light.
 *
 * @package SEOPulse\Modules\Content
 * @since 1.9.5
 */

declare(strict_types=1);

namespace SEOPulse\Modules\Content;

if (!defined('ABSPATH')) {
    exit();
}

final class WpdbLinkCandidateStore implements LinkCandidateStore
{
    /** Characters of text kept per content. */
    private const TEXT_LENGTH = 5000;

    /**
     * @param list<string> $postTypes
     */
    public function __construct(private array $postTypes)
    {
    }

    /**
     * Below this number of title or slug matches, the text of the contents is searched too.
     *
     * Searching the text means reading every content (a LIKE with a leading wildcard cannot use an
     * index), so it is kept for the searches the titles cannot answer.
     */
    private const CONTENT_SEARCH_BELOW = 10;

    public function search(array $terms, array $excludeIds, int $limit): array
    {
        $terms = array_values(array_filter(array_map('strval', $terms), static fn(string $t): bool => $t !== ''));
        if ($terms === [] || $this->postTypes === []) {
            return [];
        }

        $limit = max(1, min(200, $limit));
        $excludeIds = array_values(array_filter(array_map('intval', $excludeIds), static fn(int $id): bool => $id > 0));
        sort($excludeIds);

        $ids = $this->candidateIds($terms, $excludeIds, $limit);

        return $this->load($ids);
    }

    /**
     * IDs of the candidates, most likely first: title and slug matches, then (when those are few)
     * text matches. The list is cached for a few minutes and dropped at every content change.
     *
     * @param list<string> $terms
     * @param list<int>    $excludeIds
     * @return list<int>
     */
    private function candidateIds(array $terms, array $excludeIds, int $limit): array
    {
        $ttl = LinkCandidateCache::ttl();
        $key =
            'seopulse_lc_' .
            substr(
                hash(
                    'sha256',
                    wp_json_encode([$this->postTypes, $terms, $excludeIds, $limit, LinkCandidateCache::generation()]) ?:
                    '',
                ),
                0,
                32,
            );

        if ($ttl > 0) {
            $cached = get_transient($key);

            if (is_array($cached)) {
                return array_values(array_map('intval', $cached));
            }
        }

        $ids = $this->idsMatching($terms, $excludeIds, $limit, ['post_title', 'post_name']);

        /**
         * Number of title or slug matches under which the text of the contents is searched too.
         *
         * @since 2.1.2
         * @param int $minimum Default 10. 1 searches the text only when no title matches; a large value always
         *     searches it.
         */
        $minimum = max(
            1,
            (int) apply_filters('seopulse_internal_links_content_search_below', self::CONTENT_SEARCH_BELOW),
        );

        if (count($ids) < min($minimum, $limit)) {
            $more = $this->idsMatching($terms, array_merge($excludeIds, $ids), $limit - count($ids), ['post_content']);
            $ids = array_merge($ids, $more);
        }

        if ($ttl > 0) {
            set_transient($key, $ids, $ttl);
        }

        return $ids;
    }

    /**
     * @param list<string> $terms
     * @param list<int>    $excludeIds
     * @param list<string> $columns Columns searched (fixed names, never user input).
     * @return list<int>
     */
    private function idsMatching(array $terms, array $excludeIds, int $limit, array $columns): array
    {
        global $wpdb;

        if ($limit < 1) {
            return [];
        }

        $likes = array_map(static fn(string $t): string => '%' . $wpdb->esc_like($t) . '%', $terms);
        $typeMarks = implode(',', array_fill(0, count($this->postTypes), '%s'));
        $args = $this->postTypes;

        $excludeSql = '';
        if ($excludeIds !== []) {
            $excludeSql = ' AND ID NOT IN (' . implode(',', array_fill(0, count($excludeIds), '%d')) . ')';
            $args = array_merge($args, $excludeIds);
        }

        $conditions = [];
        foreach ($columns as $column) {
            $conditions[] = implode(' OR ', array_fill(0, count($likes), $column . ' LIKE %s'));
            $args = array_merge($args, $likes);
        }
        $matchSql = '(' . implode(') OR (', $conditions) . ')';
        $args[] = $limit;

        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- placeholders and column names (a fixed list) are generated above, values are passed to prepare().
        $sql = $wpdb->prepare(
            "SELECT ID
             FROM {$wpdb->posts}
             WHERE post_status = 'publish'
               AND post_password = ''
               AND post_type IN ($typeMarks)
               $excludeSql
               AND ($matchSql)
             ORDER BY post_date DESC
             LIMIT %d",
            $args,
        );
        // phpcs:enable

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- the list is cached above, and dropped at every content change. table names and fixed SQL fragments only; values go through prepare().
        $ids = $wpdb->get_col((string) $sql);

        return array_values(array_map('intval', (array) $ids));
    }

    /**
     * Reads the candidates by primary key, in the order of the list. A content that is no longer
     * public (the list may be a few minutes old) is left out.
     *
     * @param list<int> $ids
     * @return list<array{id:int,title:string,slug:string,type:string,content:string}>
     */
    private function load(array $ids): array
    {
        global $wpdb;

        if ($ids === []) {
            return [];
        }

        $typeMarks = implode(',', array_fill(0, count($this->postTypes), '%s'));
        $idMarks = implode(',', array_fill(0, count($ids), '%d'));
        $args = array_merge([self::TEXT_LENGTH], $ids, $this->postTypes);

        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- placeholders are generated above, values are passed to prepare().
        $sql = $wpdb->prepare(
            "SELECT ID, post_title, post_name, post_type, LEFT(post_content, %d) AS excerpt
             FROM {$wpdb->posts}
             WHERE ID IN ($idMarks)
               AND post_status = 'publish'
               AND post_password = ''
               AND post_type IN ($typeMarks)",
            $args,
        );
        // phpcs:enable

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- the text must be the one of now. table names and fixed SQL fragments only; values go through prepare().
        $rows = $wpdb->get_results((string) $sql, ARRAY_A);

        $byId = [];
        foreach ((array) $rows as $row) {
            $byId[(int) $row['ID']] = [
                'id' => (int) $row['ID'],
                'title' => (string) $row['post_title'],
                'slug' => (string) $row['post_name'],
                'type' => (string) $row['post_type'],
                'content' => (string) $row['excerpt'],
            ];
        }

        $out = [];
        foreach ($ids as $id) {
            if (isset($byId[$id])) {
                $out[] = $byId[$id];
            }
        }

        return $out;
    }
}
