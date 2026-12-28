<?php

/**
 * The redirection of one post, set from its editor.
 *
 * It is a normal rule of the Redirections module (table `seopulse_redirects`, exact match on the address of
 * the post), so it shows in the Redirections screen, counts its hits and is applied by the same engine. The post
 * only keeps a pointer to the rule (`_seopulse_post_redirect_rule`).
 *
 * The rule follows the post: when the address of the post changes, its source moves to the new address and the
 * old address keeps redirecting to the same destination (no chain, no lost inbound link).
 *
 * @package SEOPulse\Modules\Redirections
 * @since   2.0.0
 */

declare(strict_types=1);

namespace SEOPulse\Modules\Redirections;

use SEOPulse\Core\Module\ModuleManager;
use WP_Error;
use WP_Post;

if (!defined('ABSPATH')) {
    exit();
}

final class PostRedirect
{
    /** Post meta holding the ID of the rule (never the URL itself). */
    public const META_RULE = '_seopulse_post_redirect_rule';

    /** Category of the rules created here: how the Redirections screen tells them apart. */
    public const CATEGORY = 'post-redirect';

    /** Redirect codes the editor offers. */
    public const TYPES = [301, 302, 307, 308];

    /** Meta keys used before 2.0.0 (written by the importers, never applied by the engine). */
    private const LEGACY_URL = '_seopulse_redirect_url';
    private const LEGACY_TYPE = '_seopulse_redirect_type';

    /** Option set once the legacy meta values have all been moved to rules. */
    public const LEGACY_DONE_OPTION = 'seopulse_post_redirect_legacy_done';

    private ?RedirectRepository $repository;

    /** @var (\Closure(): bool)|null */
    private ?\Closure $enabled;

    /**
     * @param RedirectRepository|null $repository Rules storage (default: the shared one).
     * @param (\Closure(): bool)|null $enabled Whether the Redirections module is on (default: ask the module manager).
     */
    public function __construct(?RedirectRepository $repository = null, ?\Closure $enabled = null)
    {
        $this->repository = $repository;
        $this->enabled = $enabled;
    }

    public function hooks(): void
    {
        // Before the slug watcher (priority 10): the rule must move first.
        add_action('post_updated', [$this, 'onPostUpdated'], 5, 3);
        add_action('before_delete_post', [$this, 'onPostDeleted']);

        // The slug watcher would send the old address of a post that has its own redirect to the new one.
        add_filter('seopulse_auto_redirect_slug', [$this, 'filterSlugWatcher'], 10, 2);

        add_action('admin_notices', [$this, 'renderFlashedError']);

        if (is_admin() && !get_option(self::LEGACY_DONE_OPTION, false)) {
            add_action('admin_init', [$this, 'convertLegacyBatch']);
        }
    }

    /**
     * Whether the rule can be stored and applied: the module is on and its table exists.
     */
    public function isAvailable(): bool
    {
        $enabled = $this->enabled ? ($this->enabled)() : ModuleManager::instance()->isModuleEnabled('redirections');

        return $enabled && $this->repo()->tableExists();
    }

    /**
     * The redirection of a post, as the editor shows it.
     *
     * @return
     *     array{available:bool,enabled:bool,target_url:string,redirect_type:int,source:string,rule_id:int,types:list<int>}
     */
    public function get(WP_Post $post): array
    {
        $state = [
            'available' => false,
            'enabled' => false,
            'target_url' => '',
            'redirect_type' => 301,
            'source' => $this->addressPath($post),
            'rule_id' => 0,
            'types' => self::TYPES,
        ];

        if (!$this->isAvailable()) {
            return $state;
        }

        $state['available'] = true;

        if (null === $this->rule((int) $post->ID)) {
            $this->convertLegacy($post);
        }

        $rule = $this->rule((int) $post->ID);

        if (null !== $rule) {
            $state['enabled'] = 'active' === ($rule['status'] ?? 'active');
            $state['target_url'] = (string) ($rule['target_url'] ?? '');
            $state['redirect_type'] = in_array((int) ($rule['redirect_type'] ?? 301), self::TYPES, true)
                ? (int) $rule['redirect_type']
                : 301;
            $state['rule_id'] = (int) $rule['id'];
            $state['source'] = (string) ($rule['source_url'] ?? $state['source']);
        }

        return $state;
    }

    /**
     * Creates, updates or switches off the redirection of a post.
     *
     * @return
     *     array{available:bool,enabled:bool,target_url:string,redirect_type:int,source:string,rule_id:int,types:list<int>}|WP_Error
     */
    public function save(WP_Post $post, bool $enabled, string $target, int $type)
    {
        if (!$this->isAvailable()) {
            return new WP_Error(
                'seopulse_redirects_unavailable',
                __('The Redirections module is not active.', 'seopulse'),
                ['status' => 409],
            );
        }

        $type = in_array($type, self::TYPES, true) ? $type : 301;
        $target = trim($target);
        $rule = $this->rule((int) $post->ID);

        if ('' === $target) {
            if ($enabled) {
                return new WP_Error(
                    'seopulse_redirect_target_required',
                    __('Enter the address to redirect to.', 'seopulse'),
                    ['status' => 400],
                );
            }

            // Switched off with nothing typed: leave the stored rule as it is, off.
            if (null !== $rule) {
                $this->repo()->update((int) $rule['id'], ['status' => 'inactive']);
            }

            return $this->get($post);
        }

        $target = $this->normalizeTarget($target);

        if ('' === $target) {
            return new WP_Error(
                'seopulse_redirect_target_invalid',
                __('The destination must be a full web address (https://…) or a path starting with /.', 'seopulse'),
                ['status' => 400],
            );
        }

        $source = $this->addressPath($post);

        if ('' === $source) {
            return new WP_Error(
                'seopulse_redirect_no_address',
                __(
                    'This content has no address yet. Save it once, or choose a permalink structure other than "Plain".',
                    'seopulse',
                ),
                ['status' => 409],
            );
        }

        if ($this->sameAddress($target, $source)) {
            return new WP_Error('seopulse_redirect_loop', __('A page cannot redirect to itself.', 'seopulse'), [
                'status' => 400,
            ]);
        }

        foreach ($this->repo()->findBySource($source) as $other) {
            if (null === $rule || (int) $other['id'] !== (int) $rule['id']) {
                return new WP_Error(
                    'seopulse_redirect_conflict',
                    __(
                        'Another redirection already uses this address. Edit it from the Redirections screen.',
                        'seopulse',
                    ),
                    ['status' => 409],
                );
            }
        }

        $data = [
            'source_url' => $source,
            'target_url' => $target,
            'redirect_type' => $type,
            'status' => $enabled ? 'active' : 'inactive',
        ];

        if (null !== $rule) {
            if (!$this->repo()->update((int) $rule['id'], $data) && $this->differs($rule, $data)) {
                return new WP_Error('seopulse_redirect_failed', __('The redirection could not be saved.', 'seopulse'), [
                    'status' => 500,
                ]);
            }
        } else {
            $id = $this->repo()->create(
                $data + [
                    'match_type' => 'exact',
                    'ignore_case' => 1,
                    'group_name' => 'SEOPulse',
                    'category' => self::CATEGORY,
                    'description' => sprintf(
                        /* translators: %s: post title */
                        __('Set from the editor of "%s".', 'seopulse'),
                        $post->post_title,
                    ),
                ],
            );

            if (false === $id) {
                return new WP_Error('seopulse_redirect_failed', __('The redirection could not be saved.', 'seopulse'), [
                    'status' => 500,
                ]);
            }

            update_post_meta($post->ID, self::META_RULE, (int) $id);
        }

        $this->forgetLegacy((int) $post->ID);

        return $this->get($post);
    }

    /**
     * Removes the redirection of a post (rule and pointer).
     */
    public function remove(int $postId): void
    {
        $rule = $this->rule($postId);

        if (null !== $rule && $this->isAvailable()) {
            $this->repo()->delete((int) $rule['id']);
        }

        delete_post_meta($postId, self::META_RULE);
        $this->forgetLegacy($postId);
    }

    /**
     * Moves the rule with the post when its address changes.
     */
    public function onPostUpdated(int $postId, WP_Post $after, WP_Post $before): void
    {
        $rule = $this->rule($postId);

        if (null === $rule || !$this->isAvailable()) {
            return;
        }

        $newPath = $this->addressPath($after);
        $oldPath = (string) $rule['source_url'];

        if ('' === $newPath || $newPath === $oldPath) {
            return;
        }

        // Do not take over an address another rule already owns.
        foreach ($this->repo()->findBySource($newPath) as $other) {
            if ((int) $other['id'] !== (int) $rule['id']) {
                return;
            }
        }

        $this->repo()->update((int) $rule['id'], ['source_url' => $newPath]);

        // The old address keeps sending to the same destination (a redirect, not a chain).
        if ([] === $this->repo()->findBySource($oldPath)) {
            $this->repo()->create([
                'source_url' => $oldPath,
                'target_url' => (string) $rule['target_url'],
                'redirect_type' => (int) $rule['redirect_type'],
                'match_type' => 'exact',
                'group_name' => 'SEOPulse',
                'category' => 'slug-change',
                'status' => (string) ($rule['status'] ?? 'active'),
                'description' => sprintf(
                    /* translators: %s: post title */
                    __('Created automatically: the address of "%s" changed.', 'seopulse'),
                    $after->post_title,
                ),
            ]);
        }
    }

    public function onPostDeleted(int $postId): void
    {
        if (null !== $this->rule($postId)) {
            $this->remove($postId);
        }
    }

    /**
     * Stops the slug watcher for a post that has its own redirection (this class handles the move).
     *
     * @param bool $enabled Whether the slug watcher creates a redirect.
     * @param WP_Post|null $after Post after the update.
     */
    public function filterSlugWatcher($enabled, $after = null)
    {
        if ($after instanceof WP_Post && null !== $this->rule((int) $after->ID)) {
            return false;
        }

        return $enabled;
    }

    /**
     * Saves the redirection sent by the classic editor box. Does nothing when the user may not set redirections
     * or the box was not part of the form; an error is shown on the next screen.
     *
     * @param array<string,mixed> $posted Raw `seopulse_post_redirect` request values.
     */
    public function saveFromClassicForm(WP_Post $post, array $posted): void
    {
        if (empty($posted['present']) || !$this->userMayEdit($post) || !$this->isAvailable()) {
            return;
        }

        $enabled = !empty($posted['enabled']);
        $target =
            isset($posted['target_url']) && is_scalar($posted['target_url']) ? (string) $posted['target_url'] : '';
        $type =
            isset($posted['redirect_type']) && is_scalar($posted['redirect_type'])
                ? (int) $posted['redirect_type']
                : 301;

        if (!$enabled && '' === trim($target)) {
            if (null !== $this->rule((int) $post->ID)) {
                $this->save($post, false, '', $type);
            }

            return;
        }

        $result = $this->save($post, $enabled, $target, $type);

        if ($result instanceof WP_Error) {
            set_transient('seopulse_post_redirect_error_' . get_current_user_id(), $result->get_error_message(), 120);
        }
    }

    /**
     * Whether the current user may set the redirection of this post (same rule as the REST route).
     */
    public function userMayEdit(WP_Post $post): bool
    {
        $type = get_post_type_object($post->post_type);
        $cap = $type && isset($type->cap->publish_posts) ? (string) $type->cap->publish_posts : 'publish_posts';

        /** This filter is documented in Api/MetaSeo/MetaSeoController.php */
        $cap = (string) apply_filters('seopulse_post_redirect_capability', $cap, $post);

        return current_user_can('edit_post', $post->ID) && current_user_can($cap);
    }

    public function renderFlashedError(): void
    {
        $key = 'seopulse_post_redirect_error_' . get_current_user_id();
        $message = get_transient($key);

        if (!is_string($message) || '' === $message) {
            return;
        }

        delete_transient($key);
        printf(
            '<div class="notice notice-error is-dismissible"><p>%s</p></div>',
            esc_html(
                sprintf(
                    /* translators: %s: reason */
                    __('SEOPulse: the redirection was not saved. %s', 'seopulse'),
                    $message,
                ),
            ),
        );
    }

    /**
     * Moves the redirections the importers stored in post meta before 2.0.0 into rules, a batch at a time.
     */
    public function convertLegacyBatch(): void
    {
        global $wpdb;

        if (!$this->isAvailable()) {
            return;
        }

        $ids = $wpdb->get_col(
            $wpdb->prepare(
                "SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value <> '' LIMIT 100",
                self::LEGACY_URL,
            ),
        );

        foreach ((array) $ids as $id) {
            $post = get_post((int) $id);

            if ($post instanceof WP_Post && null === $this->rule((int) $post->ID)) {
                $this->convertLegacy($post);
            }
        }

        // Posts that could not be converted yet (no address) keep their meta and convert when opened.
        if (count((array) $ids) < 100) {
            update_option(self::LEGACY_DONE_OPTION, 1, true);
        }
    }

    /**
     * Imports a redirection coming from another plugin (migrators). Falls back to the legacy meta when the
     * rule cannot be created yet, so nothing is lost: it is converted the first time the post is opened.
     *
     * @return int Number of imported fields (0 or 2), like the migrators count them.
     */
    public function import(WP_Post $post, string $url, string $type, bool $overwrite): int
    {
        if ('' === $url) {
            return 0;
        }

        if (!$overwrite && null !== $this->rule((int) $post->ID)) {
            return 0;
        }

        $code = in_array((int) $type, self::TYPES, true) ? (int) $type : 301;

        if ($this->isAvailable() && !is_wp_error($this->save($post, true, $url, $code))) {
            return 2;
        }

        if (!$overwrite && '' !== (string) get_post_meta($post->ID, self::LEGACY_URL, true)) {
            return 0;
        }

        update_post_meta($post->ID, self::LEGACY_URL, esc_url_raw($url));
        update_post_meta($post->ID, self::LEGACY_TYPE, (string) $code);

        return 2;
    }

    // ── internals ────────────────────────────────────────────────────────────

    /** @return array<string,mixed>|null The rule of the post, when it still exists and is ours. */
    private function rule(int $postId): ?array
    {
        $id = (int) get_post_meta($postId, self::META_RULE, true);

        if ($id <= 0 || !$this->repo()->tableExists()) {
            return null;
        }

        $rule = $this->repo()->getById($id);

        return null !== $rule && self::CATEGORY === ($rule['category'] ?? '') ? $rule : null;
    }

    private function convertLegacy(WP_Post $post): void
    {
        $url = (string) get_post_meta($post->ID, self::LEGACY_URL, true);

        if ('' === $url) {
            return;
        }

        $type = (int) get_post_meta($post->ID, self::LEGACY_TYPE, true);
        $result = $this->save($post, true, $url, $type ?: 301);

        if (is_wp_error($result)) {
            return; // Kept as it is; tried again next time.
        }
    }

    private function forgetLegacy(int $postId): void
    {
        delete_post_meta($postId, self::LEGACY_URL);
        delete_post_meta($postId, self::LEGACY_TYPE);
    }

    /**
     * Address of the post as the path the engine matches ("/my-page/"), '' when it has no pretty address yet.
     */
    public function addressPath(WP_Post $post): string
    {
        $url = get_permalink($post);

        if (!is_string($url) || '' === $url || str_contains($url, '?')) {
            $url = '';

            // A draft has no permalink: use the address WordPress would give it.
            if (
                !function_exists('get_sample_permalink') &&
                defined('ABSPATH') &&
                is_readable(ABSPATH . 'wp-admin/includes/post.php')
            ) {
                require_once ABSPATH . 'wp-admin/includes/post.php';
            }

            if (function_exists('get_sample_permalink')) {
                $sample = get_sample_permalink($post->ID);
                $url = str_replace(['%postname%', '%pagename%'], (string) $sample[1], (string) $sample[0]);
            }
        }

        if ('' === $url || str_contains($url, '?') || str_contains($url, '%')) {
            return '';
        }

        return (string) wp_parse_url($url, PHP_URL_PATH);
    }

    /**
     * A full http(s) address, or a path made absolute; '' when it is neither.
     */
    private function normalizeTarget(string $target): string
    {
        if (str_starts_with($target, '/') && !str_starts_with($target, '//')) {
            $target = home_url($target);
        }

        $target = esc_url_raw($target);
        $scheme = strtolower((string) wp_parse_url($target, PHP_URL_SCHEME));
        $host = (string) wp_parse_url($target, PHP_URL_HOST);

        return in_array($scheme, ['http', 'https'], true) && '' !== $host ? $target : '';
    }

    /** Whether the destination is the address of the post itself (same site, same path). */
    private function sameAddress(string $target, string $sourcePath): bool
    {
        $home = (string) wp_parse_url(home_url('/'), PHP_URL_HOST);
        $host = (string) wp_parse_url($target, PHP_URL_HOST);

        if (0 !== strcasecmp($home, $host)) {
            return false;
        }

        return '/' . trim((string) wp_parse_url($target, PHP_URL_PATH), '/') === '/' . trim($sourcePath, '/');
    }

    /**
     * @param array<string,mixed> $rule Stored rule.
     * @param array<string,mixed> $data New values.
     */
    private function differs(array $rule, array $data): bool
    {
        foreach ($data as $key => $value) {
            if ((string) ($rule[$key] ?? '') !== (string) $value) {
                return true;
            }
        }

        return false;
    }

    private function repo(): RedirectRepository
    {
        return $this->repository ??= new RedirectRepository();
    }
}
