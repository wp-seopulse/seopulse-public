<?php

/**
 * Creates a 301 when the address of published content changes (SEO-02).
 *
 * Triggered by a slug edit, a changed parent page or anything else that moves the permalink of a
 * post that was already published. Chains and loops are avoided by {@see SlugRedirectPlanner}.
 *
 * @package SEOPulse
 * @since   1.9.5
 */

declare(strict_types=1);

namespace SEOPulse\Modules\Redirections;

use SEOPulse\Core\Settings\Preferences;
use WP_Post;

if (!defined('ABSPATH')) {
    exit();
}

final class SlugRedirectWatcher
{
    private ?RedirectRepository $repository;

    public function __construct(?RedirectRepository $repository = null)
    {
        $this->repository = $repository;
    }

    public function hooks(): void
    {
        add_action('post_updated', [$this, 'onPostUpdated'], 10, 3);
    }

    /**
     * @param int $postId Post ID.
     * @param WP_Post $after Post after the update.
     * @param WP_Post $before Post before the update.
     */
    public function onPostUpdated(int $postId, WP_Post $after, WP_Post $before): void
    {
        if (!$this->shouldWatch($after, $before)) {
            return;
        }

        $oldUrl = (string) get_permalink($before);
        $newUrl = (string) get_permalink($after);

        // Plain permalinks ("?p=12") have nothing to redirect: the address does not carry the slug.
        if (
            '' === $oldUrl ||
            '' === $newUrl ||
            $oldUrl === $newUrl ||
            str_contains($oldUrl, '?') ||
            str_contains($newUrl, '?')
        ) {
            return;
        }

        $oldPath = (string) wp_parse_url($oldUrl, PHP_URL_PATH);
        $newPath = (string) wp_parse_url($newUrl, PHP_URL_PATH);

        $repository = $this->repository ??= new RedirectRepository();

        if (!$repository->tableExists()) {
            return;
        }

        $rules = array_merge(
            $repository->findBySource($oldPath),
            $repository->findBySource($newPath),
            $repository->findByTarget([$oldUrl, $oldPath]),
        );

        foreach (SlugRedirectPlanner::plan($oldPath, $newPath, $oldUrl, $newUrl, $this->unique($rules)) as $op) {
            switch ($op['op']) {
                case 'delete':
                    $repository->delete((int) $op['id']);
                    break;
                case 'retarget':
                    $repository->update((int) $op['id'], ['target_url' => $op['target']]);
                    break;
                case 'create':
                    $repository->create([
                        'source_url' => $op['source'],
                        'target_url' => $op['target'],
                        'redirect_type' => 301,
                        'match_type' => 'exact',
                        'group_name' => 'SEOPulse',
                        'category' => 'slug-change',
                        'description' => sprintf(
                            /* translators: %s: post title */
                            __('Created automatically: the address of "%s" changed.', 'seopulse'),
                            $after->post_title,
                        ),
                    ]);
                    break;
            }
        }
    }

    /**
     * Whether a change of this post can leave a dead address behind.
     */
    private function shouldWatch(WP_Post $after, WP_Post $before): bool
    {
        if (!get_option(Preferences::AUTO_REDIRECT_SLUG_OPTION, true)) {
            return false;
        }

        // Only content that was already public: a draft has no inbound links to preserve.
        if ('publish' !== $before->post_status || 'publish' !== $after->post_status) {
            return false;
        }

        if (wp_is_post_revision($after->ID) || wp_is_post_autosave($after->ID)) {
            return false;
        }

        $type = get_post_type_object($after->post_type);

        if (null === $type || empty($type->public)) {
            return false;
        }

        /**
         * Filters whether a changed address creates a redirect.
         *
         * @since 1.9.5
         * @param bool $enabled Whether to redirect.
         * @param WP_Post $after Post after the update.
         * @param WP_Post $before Post before the update.
         */
        return (bool) apply_filters('seopulse_auto_redirect_slug', true, $after, $before);
    }

    /**
     * @param array<int,array<string,mixed>> $rules
     * @return list<array<string,mixed>>
     */
    private function unique(array $rules): array
    {
        $byId = [];

        foreach ($rules as $rule) {
            $byId[(int) ($rule['id'] ?? 0)] = $rule;
        }

        return array_values($byId);
    }
}
