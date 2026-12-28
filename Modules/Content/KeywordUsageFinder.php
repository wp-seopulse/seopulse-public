<?php

/**
 * Finds the other contents that target the same keywords (cannibalisation).
 *
 * Rules:
 *  - keywords are compared after normalisation (accents, case, punctuation), see KeywordMatcher;
 *  - the first keyword is the main one. It is a *blocking* conflict only when another content has
 *    the same keyword as its own main keyword; every other overlap is a *warning*:
 *    my main keyword used as a secondary one elsewhere, or one of my secondary keywords used anywhere;
 *  - the current content, its translations, trashed contents and revisions never count;
 *  - a content the current user cannot edit is counted but not named (no title, no link).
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
use SEOPulse\Core\Text\KeywordMatcher;

final class KeywordUsageFinder
{
    /** Contents named per keyword. */
    public const PER_KEYWORD = 5;

    /** @var callable(int): ?array{title:string,status:string,statusLabel:string,type:string,typeLabel:string,editUrl:string} */
    private $describe;

    /** @var callable(int): bool */
    private $canEdit;

    /**
     * @param callable(int): ?array<string,string> $describe Facts about a content (null when it cannot be read).
     * @param callable(int): bool                  $canEdit  Whether the current user may see and open it.
     */
    public function __construct(private KeywordUsageStore $store, callable $describe, callable $canEdit)
    {
        $this->describe = $describe;
        $this->canEdit = $canEdit;
    }

    /**
     * The finder wired on WordPress: wpdb store, real post data, current user capabilities.
     */
    public static function forSite(): self
    {
        /**
         * Statuses of the contents that count as "using" a keyword.
         *
         * @since 1.9.5
         * @param string[] $statuses Default: publish, future, draft, pending, private.
         */
        $statuses = (array) apply_filters('seopulse_keyword_usage_statuses', [
            'publish',
            'future',
            'draft',
            'pending',
            'private',
        ]);

        /**
         * Post types searched for keyword conflicts.
         *
         * @since 1.9.5
         * @param string[] $post_types Default: every public post type.
         */
        $types = (array) apply_filters(
            'seopulse_keyword_usage_post_types',
            array_values(get_post_types(['public' => true])),
        );

        return new self(
            new WpdbKeywordUsageStore(
                array_values(array_map('strval', $statuses)),
                array_values(array_map('strval', $types)),
            ),
            [self::class, 'describePost'],
            static fn(int $id): bool => current_user_can('edit_post', $id),
        );
    }

    /**
     * @param list<string> $keywords     As typed, the first one is the main keyword.
     * @param string       $focusMetaKey Keyword meta key of the content's language (PostMeta::FOCUS_KEYWORDS on a
     *     single-language site).
     * @param list<int>    $alsoExclude  More contents to leave out (translations).
     * @return array{results: list<array<string,mixed>>, blocking: bool, warnings: bool}
     */
    public function find(
        int $postId,
        array $keywords,
        string $focusMetaKey = PostMeta::FOCUS_KEYWORDS,
        array $alsoExclude = [],
    ): array {
        $exclude = array_values(array_unique(array_merge([$postId], array_map('intval', $alsoExclude))));
        $keys = KeywordIndex::indexKeysToRead($focusMetaKey);

        $results = [];
        $seen = [];
        $blocking = false;
        $warnings = false;

        foreach (array_values($keywords) as $position => $keyword) {
            $normalized = KeywordMatcher::normalize((string) $keyword);
            if ($normalized === '' || in_array($normalized, $seen, true)) {
                continue;
            }
            $seen[] = $normalized;

            $isMain = $position === 0;
            $rows = $this->store->find($normalized, $keys, $exclude, self::PER_KEYWORD + 1);

            $conflicts = [];
            $hidden = 0;
            $severity = 'none';

            foreach (array_slice($rows, 0, self::PER_KEYWORD) as $row) {
                $matchesAs = $row['is_primary'] ? 'primary' : 'secondary';
                $isBlocking = $isMain && $row['is_primary'];
                $severity = $isBlocking || $severity === 'blocking' ? 'blocking' : 'warning';

                if (!($this->canEdit)($row['post_id'])) {
                    ++$hidden;
                    continue;
                }

                $facts = ($this->describe)($row['post_id']);
                if ($facts === null) {
                    ++$hidden;
                    continue;
                }

                $conflicts[] = ['id' => $row['post_id'], 'matchesAs' => $matchesAs] + $facts;
            }

            $blocking = $blocking || $severity === 'blocking';
            $warnings = $warnings || $severity !== 'none';

            $results[] = [
                'keyword' => (string) $keyword,
                'normalized' => $normalized,
                'role' => $isMain ? 'primary' : 'secondary',
                'severity' => $severity,
                'conflicts' => $conflicts,
                'hidden' => $hidden,
                'hasMore' => count($rows) > self::PER_KEYWORD,
            ];
        }

        return ['results' => $results, 'blocking' => $blocking, 'warnings' => $warnings];
    }

    /**
     * Contents that are translations of a content and must not count as conflicts.
     *
     * @return list<int>
     */
    public static function translationsOf(int $postId): array
    {
        $ids = [];

        if (function_exists('pll_get_post_translations')) {
            $translations = pll_get_post_translations($postId);
            if (is_array($translations)) {
                $ids = array_map('intval', array_values($translations));
            }
        }

        /**
         * Contents to leave out of the keyword conflicts of a content (its translations).
         * Polylang is handled; add WPML or other translation plugins here.
         *
         * @since 1.9.5
         * @param int[] $ids     Contents to exclude.
         * @param int   $post_id The content being checked.
         */
        $ids = apply_filters('seopulse_keyword_usage_excluded_ids', $ids, $postId);

        return array_values(
            array_filter(array_map('intval', (array) $ids), static fn(int $id): bool => $id > 0 && $id !== $postId),
        );
    }

    /**
     * @return array{title:string,status:string,statusLabel:string,type:string,typeLabel:string,editUrl:string}|null
     */
    public static function describePost(int $postId): ?array
    {
        $post = get_post($postId);
        if (!($post instanceof \WP_Post)) {
            return null;
        }

        $status = get_post_status_object($post->post_status);
        $type = get_post_type_object($post->post_type);
        $title = get_the_title($post);

        return [
            'title' =>
                $title !== ''
                    ? $title
                    : sprintf(
                        /* translators: %d: content ID */
                        __('(no title) #%d', 'seopulse'),
                        $postId,
                    ),
            'status' => $post->post_status,
            'statusLabel' => $status !== null ? (string) $status->label : $post->post_status,
            'type' => $post->post_type,
            'typeLabel' => $type !== null ? (string) $type->labels->singular_name : $post->post_type,
            'editUrl' => (string) get_edit_post_link($postId, 'raw'),
        ];
    }
}
