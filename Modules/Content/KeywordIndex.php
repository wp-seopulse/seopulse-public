<?php

/**
 * Normalised keyword index, kept up to date when keywords change.
 *
 * Why an index and not a search in the stored keywords: the keywords are stored as a serialised
 * array per content, which can only be searched with LIKE (slow, inexact: "ski" would find
 * "skiing", accents differ). The index stores each keyword once, already normalised with
 * KeywordMatcher, in plain post meta rows, so the lookup is an exact equality on rows of a single
 * meta key:
 *
 *  - `_seopulse_kw_idx`  : one row per normalised keyword of the content (main one included);
 *  - `_seopulse_kw_main` : one row, the normalised main keyword.
 *
 * On a multilingual site each language has its own keywords, so the keys carry the same suffix as
 * the keyword meta key (`_seopulse_kw_idx_fr`): a translation never conflicts with its original.
 *
 * Compromise against a dedicated table: no schema, no migration, nothing to drop on uninstall (the
 * rows are post meta). The price is a scan of the index rows of the keyword on each lookup, which is
 * fine up to tens of thousands of contents; a table with a real index on the keyword is the next
 * step if a site is much larger.
 *
 * The index is rebuilt for a content when one of its keyword fields changes (at the end of the
 * request, once), and for existing contents by a background job of 200 contents per run.
 *
 * @package SEOPulse\Modules\Content
 * @since 1.9.5
 */

declare(strict_types=1);

namespace SEOPulse\Modules\Content;

if (!defined('ABSPATH')) {
    exit();
}

use SEOPulse\Core\Constants\PostMeta;
use SEOPulse\Core\Contracts\ExecuteHooks;
use SEOPulse\Core\Text\KeywordMatcher;

class KeywordIndex implements ExecuteHooks
{
    public const INDEX_PREFIX = '_seopulse_kw_idx';
    public const MAIN_PREFIX = '_seopulse_kw_main';

    public const VERSION_OPTION = 'seopulse_kw_index_version';
    public const CURRENT_VERSION = 1;
    public const CURSOR_OPTION = 'seopulse_kw_index_cursor';
    public const CRON_HOOK = 'seopulse_kw_index_backfill';

    private const BATCH_SIZE = 200;
    private const MAX_KEYWORDS = 10;

    /** Other plugins' keyword fields, read as a fallback like FocusKeywordTrait does. */
    private const FOREIGN_KEYS = ['_yoast_wpseo_focuskw', 'rank_math_focus_keyword'];

    /** @var array<int, true> Contents to re-index at the end of the request. */
    private static array $queue = [];

    private static bool $shutdownHooked = false;

    public function hooks(): void
    {
        add_action('added_post_meta', [$this, 'onMetaChange'], 10, 4);
        add_action('updated_post_meta', [$this, 'onMetaChange'], 10, 4);
        add_action('deleted_post_meta', [$this, 'onMetaChange'], 10, 4);
        add_action(self::CRON_HOOK, [$this, 'runBackfill']);
        add_action('admin_init', [$this, 'maybeScheduleBackfill']);
    }

    // ------------------------------------------------------------------
    // Keys
    // ------------------------------------------------------------------

    /** Index key for a keyword meta key (`_seopulse_focus_keywords_fr` → `_seopulse_kw_idx_fr`). */
    public static function indexKey(string $focusMetaKey): string
    {
        return self::INDEX_PREFIX . substr($focusMetaKey, strlen(PostMeta::FOCUS_KEYWORDS));
    }

    public static function mainKey(string $focusMetaKey): string
    {
        return self::MAIN_PREFIX . substr($focusMetaKey, strlen(PostMeta::FOCUS_KEYWORDS));
    }

    /**
     * Index keys to read for a keyword meta key. On a multilingual site the base key is read too, because
     * contents saved before the language keys existed only have base keywords.
     *
     * @return list<string>
     */
    public static function indexKeysToRead(string $focusMetaKey): array
    {
        $keys = [self::indexKey($focusMetaKey)];
        if ($focusMetaKey !== PostMeta::FOCUS_KEYWORDS) {
            $keys[] = self::indexKey(PostMeta::FOCUS_KEYWORDS);
        }

        return $keys;
    }

    // ------------------------------------------------------------------
    // Normalisation
    // ------------------------------------------------------------------

    /**
     * Normalised, unique keywords in their original order (the first one is the main one).
     *
     * @param array<int, mixed> $keywords
     * @return list<string>
     */
    public static function normalizeList(array $keywords): array
    {
        $out = [];
        foreach ($keywords as $keyword) {
            if (!is_string($keyword)) {
                continue;
            }
            $normalized = KeywordMatcher::normalize($keyword);
            if ($normalized !== '' && !in_array($normalized, $out, true)) {
                $out[] = $normalized;
            }
            if (count($out) >= self::MAX_KEYWORDS) {
                break;
            }
        }

        return $out;
    }

    // ------------------------------------------------------------------
    // Keeping the index up to date
    // ------------------------------------------------------------------

    /**
     * @param mixed $metaIds   Meta ID (or IDs when deleted).
     * @param mixed $postId    Content ID.
     * @param mixed $metaKey   Meta key.
     * @param mixed $metaValue Meta value.
     */
    public function onMetaChange($metaIds, $postId, $metaKey = '', $metaValue = null): void
    {
        unset($metaIds, $metaValue);

        $postId = (int) $postId;
        if ($postId <= 0 || !is_string($metaKey) || !self::isWatchedKey($metaKey)) {
            return;
        }

        self::$queue[$postId] = true;

        if (!self::$shutdownHooked) {
            self::$shutdownHooked = true;
            add_action('shutdown', [self::class, 'flushQueue']);
        }
    }

    public static function isWatchedKey(string $key): bool
    {
        return str_starts_with($key, PostMeta::FOCUS_KEYWORDS) ||
            $key === PostMeta::FOCUS_KEYWORD ||
            $key === PostMeta::META_SEO ||
            in_array($key, self::FOREIGN_KEYS, true);
    }

    public static function flushQueue(): void
    {
        $ids = array_keys(self::$queue);
        self::$queue = [];
        foreach ($ids as $id) {
            self::reindex((int) $id);
        }
    }

    /**
     * Rebuilds the index rows of one content.
     */
    public static function reindex(int $postId): void
    {
        if ($postId <= 0 || wp_is_post_revision($postId) || wp_is_post_autosave($postId)) {
            return;
        }

        $sets = self::keywordSets($postId);

        // Language keys that no longer hold keywords lose their index rows.
        $existing = array_filter(
            (array) get_post_custom_keys($postId),
            static fn($k): bool => is_string($k) &&
                (str_starts_with($k, self::INDEX_PREFIX) || str_starts_with($k, self::MAIN_PREFIX)),
        );
        $keep = [];

        foreach ($sets as $focusKey => $keywords) {
            $normalized = self::normalizeList($keywords);
            $indexKey = self::indexKey($focusKey);
            $mainKey = self::mainKey($focusKey);

            delete_post_meta($postId, $indexKey);
            delete_post_meta($postId, $mainKey);

            foreach ($normalized as $value) {
                add_post_meta($postId, $indexKey, $value, false);
            }
            if ($normalized !== []) {
                add_post_meta($postId, $mainKey, $normalized[0], true);
                $keep[] = $indexKey;
                $keep[] = $mainKey;
            }
        }

        foreach ($existing as $key) {
            if (!in_array($key, $keep, true)) {
                delete_post_meta($postId, $key);
            }
        }
    }

    /**
     * Raw keywords of a content by keyword meta key: the base key (with the fallbacks of
     * FocusKeywordTrait) and every language key.
     *
     * @return array<string, list<string>>
     */
    public static function keywordSets(int $postId): array
    {
        $sets = [];

        foreach ((array) get_post_custom_keys($postId) as $key) {
            if (is_string($key) && str_starts_with($key, PostMeta::FOCUS_KEYWORDS . '_')) {
                $value = get_post_meta($postId, $key, true);
                if (is_array($value) && $value !== []) {
                    $sets[$key] = array_values(array_map('strval', $value));
                }
            }
        }

        $base = self::baseKeywords($postId);
        if ($base !== []) {
            $sets[PostMeta::FOCUS_KEYWORDS] = $base;
        }

        return $sets;
    }

    /**
     * @return list<string>
     */
    private static function baseKeywords(int $postId): array
    {
        $multi = get_post_meta($postId, PostMeta::FOCUS_KEYWORDS, true);
        if (is_array($multi) && $multi !== []) {
            return array_values(array_map('strval', $multi));
        }

        $single = get_post_meta($postId, PostMeta::FOCUS_KEYWORD, true);
        if (is_string($single) && $single !== '') {
            return [$single];
        }

        $metaSeo = get_post_meta($postId, PostMeta::META_SEO, true);
        if (is_array($metaSeo) && !empty($metaSeo['keywords']) && is_string($metaSeo['keywords'])) {
            return [$metaSeo['keywords']];
        }

        foreach (self::FOREIGN_KEYS as $key) {
            $value = get_post_meta($postId, $key, true);
            if (is_string($value) && $value !== '') {
                return [$value];
            }
        }

        return [];
    }

    // ------------------------------------------------------------------
    // Existing contents
    // ------------------------------------------------------------------

    public static function isReady(): bool
    {
        return (int) get_option(self::VERSION_OPTION, 0) >= self::CURRENT_VERSION;
    }

    public function maybeScheduleBackfill(): void
    {
        if (self::isReady() || wp_next_scheduled(self::CRON_HOOK) !== false) {
            return;
        }

        wp_schedule_single_event(time() + 30, self::CRON_HOOK);
    }

    public function runBackfill(): void
    {
        if (self::backfillBatch(self::BATCH_SIZE)) {
            wp_schedule_single_event(time() + 15, self::CRON_HOOK);
        }
    }

    /**
     * Indexes the next contents. Returns true when more remain.
     */
    public static function backfillBatch(int $size): bool
    {
        global $wpdb;

        $cursor = (int) get_option(self::CURSOR_OPTION, 0);
        $types = array_values(get_post_types(['public' => true]));

        if ($types === []) {
            update_option(self::VERSION_OPTION, self::CURRENT_VERSION, false);

            return false;
        }

        $marks = implode(',', array_fill(0, count($types), '%s'));
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- placeholders are generated above.
        // phpcs:disable WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- table names and fixed SQL fragments only; values go through prepare().
        $ids = $wpdb->get_col(
            $wpdb->prepare(
                "SELECT ID FROM {$wpdb->posts}
             WHERE ID > %d AND post_type IN ($marks) AND post_status NOT IN ('trash','auto-draft')
             ORDER BY ID ASC LIMIT %d",
                array_merge([$cursor], $types, [$size]),
            ),
        );
        // phpcs:enable WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
        // phpcs:enable

        foreach ((array) $ids as $id) {
            self::reindex((int) $id);
            $cursor = (int) $id;
        }

        $more = count((array) $ids) >= $size;

        update_option(self::CURSOR_OPTION, $cursor, false);
        if (!$more) {
            update_option(self::VERSION_OPTION, self::CURRENT_VERSION, false);
        }

        return $more;
    }
}
