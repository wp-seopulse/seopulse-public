<?php

/**
 * Where the keyword index is read: one method, so the logic above it can be tested without a database.
 *
 * @package SEOPulse\Modules\Content
 * @since 1.9.5
 */

declare(strict_types=1);

namespace SEOPulse\Modules\Content;

if (!defined('ABSPATH')) {
    exit;
}

interface KeywordUsageStore
{
    /**
     * Other contents that have a normalised keyword in their index.
     *
     * A content is returned once, with `is_primary` true when the keyword is its main one. Trashed
     * contents, revisions and the excluded IDs never come back; the main ones come first, then the
     * most recently modified.
     *
     * @param string       $normalizedKeyword Keyword, already normalised.
     * @param list<string> $indexKeys         Index meta keys to read (see KeywordIndex::indexKey()).
     * @param list<int>    $excludeIds        Contents to leave out.
     * @param int          $limit             Maximum number of rows.
     * @return list<array{post_id: int, is_primary: bool}>
     */
    public function find(string $normalizedKeyword, array $indexKeys, array $excludeIds, int $limit): array;
}
