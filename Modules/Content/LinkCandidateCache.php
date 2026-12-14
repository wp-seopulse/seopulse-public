<?php

/**
 * Version counter of the internal link candidates cache.
 *
 * The suggestions of internal links search the contents of the site; the answer (a short list of
 * IDs) is kept for a few minutes. Every change to a content raises this counter, which is part of
 * the cache key, so a stale list is never served after an edit, with or without a persistent
 * object cache.
 *
 * @package SEOPulse\Modules\Content
 * @since 2.1.2
 */

declare(strict_types=1);

namespace SEOPulse\Modules\Content;

use SEOPulse\Core\Contracts\ExecuteHooks;

if (!defined('ABSPATH')) {
    exit;
}

final class LinkCandidateCache implements ExecuteHooks
{
    public const GENERATION_OPTION = 'seopulse_links_generation';

    /** Cache lifetime of a candidate list, in seconds. */
    public const DEFAULT_TTL = 600;

    private static bool $bumped = false;

    public function hooks(): void
    {
        add_action('save_post', [$this, 'onSave'], 10, 1);
        add_action('deleted_post', [$this, 'bump']);
        add_action('transition_post_status', [$this, 'bump']);
    }

    /**
     * @param int $postId Saved content.
     */
    public function onSave($postId): void
    {
        if (wp_is_post_revision((int) $postId) || wp_is_post_autosave((int) $postId)) {
            return;
        }

        $this->bump();
    }

    /**
     * Raises the counter (at most once per request).
     */
    public function bump(): void
    {
        if (self::$bumped) {
            return;
        }

        self::$bumped = true;

        // Not autoloaded: read only when suggestions are asked for.
        update_option(self::GENERATION_OPTION, (string) microtime(true), false);
    }

    public static function generation(): string
    {
        return (string) get_option(self::GENERATION_OPTION, '0');
    }

    /**
     * Cache lifetime in seconds (0 = no cache).
     */
    public static function ttl(): int
    {
        /**
         * Filters how long a list of internal link candidates is kept.
         *
         * @since 2.1.2
         * @param int $seconds Lifetime in seconds, 0 turns the cache off.
         */
        return max(0, (int) apply_filters('seopulse_internal_links_cache_ttl', self::DEFAULT_TTL));
    }
}
