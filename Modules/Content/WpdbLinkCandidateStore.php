<?php

/**
 * Candidates for the internal link suggestions, read with one prepared query.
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
    exit;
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

    public function search(array $terms, array $excludeIds, int $limit): array
    {
        global $wpdb;

        $terms = array_values(array_filter(array_map('strval', $terms), static fn (string $t): bool => $t !== ''));
        if ($terms === [] || $this->postTypes === []) {
            return [];
        }

        $limit      = max(1, min(200, $limit));
        $excludeIds = array_values(array_filter(array_map('intval', $excludeIds), static fn (int $id): bool => $id > 0));

        $likes      = array_map(static fn (string $t): string => '%' . $wpdb->esc_like($t) . '%', $terms);
        $titleSql   = implode(' OR ', array_fill(0, count($likes), 'post_title LIKE %s'));
        $contentSql = implode(' OR ', array_fill(0, count($likes), 'post_content LIKE %s'));
        $typeMarks  = implode(',', array_fill(0, count($this->postTypes), '%s'));

        // Arguments in the order the placeholders appear below.
        $args = [self::TEXT_LENGTH];
        $args = array_merge($args, $this->postTypes);

        $excludeSql = '';
        if ($excludeIds !== []) {
            $excludeSql = ' AND ID NOT IN (' . implode(',', array_fill(0, count($excludeIds), '%d')) . ')';
            $args       = array_merge($args, $excludeIds);
        }

        $args = array_merge($args, $likes, $likes, $likes, [$limit]);

        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- placeholders are generated above, values are passed to prepare().
        $sql = $wpdb->prepare(
            "SELECT ID, post_title, post_name, post_type, LEFT(post_content, %d) AS excerpt
             FROM {$wpdb->posts}
             WHERE post_status = 'publish'
               AND post_password = ''
               AND post_type IN ($typeMarks)
               $excludeSql
               AND (($titleSql) OR ($contentSql))
             ORDER BY CASE WHEN ($titleSql) THEN 0 ELSE 1 END, post_date DESC
             LIMIT %d",
            $args,
        );
        // phpcs:enable

        $rows = $wpdb->get_results((string) $sql, ARRAY_A); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- suggestions must reflect the contents as they are now.

        $out = [];
        foreach ((array) $rows as $row) {
            $out[] = [
                'id'      => (int) $row['ID'],
                'title'   => (string) $row['post_title'],
                'slug'    => (string) $row['post_name'],
                'type'    => (string) $row['post_type'],
                'content' => (string) $row['excerpt'],
            ];
        }

        return $out;
    }
}
