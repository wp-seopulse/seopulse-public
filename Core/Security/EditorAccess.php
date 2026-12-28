<?php

/**
 * Who may use SEOPulse inside the editor, role by role.
 *
 * Two things can be switched off for a role:
 *
 *   metabox   the SEO box of a content: sidebar, classic box, the REST routes behind them, and saving
 *   analysis  the content analysis (score, checks, keyword tools) and the route that runs it
 *
 * It is the other way round from the capabilities of `Capabilities`: everyone who can edit a content has
 * access by default, and the administrator blocks the roles that should not. Whoever can `manage_options`
 * is never blocked. A user with several roles is blocked only when every one of their roles is.
 *
 * @package SEOPulse
 * @since   2.0.0
 */

declare(strict_types=1);

namespace SEOPulse\Core\Security;

if (!defined('ABSPATH')) {
    exit();
}

final class EditorAccess
{
    public const OPTION = 'seopulse_editor_access';

    public const METABOX = 'metabox';
    public const ANALYSIS = 'analysis';

    public const FEATURES = [self::METABOX, self::ANALYSIS];

    /**
     * Pure rule: whether a user with these roles may use a feature.
     *
     * @param list<string> $roles Roles of the user.
     * @param bool $manageOptions Whether the user can manage the site options.
     * @param list<string> $blocked Roles blocked from the feature.
     */
    public static function allows(array $roles, bool $manageOptions, array $blocked): bool
    {
        if ($manageOptions || [] === $roles) {
            return true;
        }

        return [] !== array_diff($roles, $blocked);
    }

    /**
     * Whether the current user may use a feature.
     */
    public static function can(string $feature): bool
    {
        if (!in_array($feature, self::FEATURES, true)) {
            return false;
        }

        $user = wp_get_current_user();
        $roles = is_object($user) ? array_values(array_map('strval', (array) ($user->roles ?? []))) : [];
        $allowed = self::allows($roles, current_user_can('manage_options'), self::blocked($feature));

        // The analysis lives inside the box: without the box there is no analysis.
        if ($allowed && self::ANALYSIS === $feature) {
            $allowed = self::can(self::METABOX);
        }

        /**
         * Filters whether the current user may use SEOPulse in the editor.
         *
         * @since 2.0.0
         * @param bool   $allowed Result of the role rules.
         * @param string $feature `metabox` or `analysis`.
         */
        return (bool) apply_filters('seopulse_editor_access', $allowed, $feature);
    }

    /**
     * Roles blocked from a feature.
     *
     * @return list<string>
     */
    public static function blocked(string $feature): array
    {
        $stored = get_option(self::OPTION, []);
        $list = is_array($stored) && isset($stored[$feature]) && is_array($stored[$feature]) ? $stored[$feature] : [];

        return array_values(array_unique(array_filter(array_map('strval', $list))));
    }

    /**
     * The role × feature matrix for the role manager: true where the role may use the feature.
     *
     * Only roles that can edit contents are listed, the others never reach an editor.
     *
     * @return array{features:list<string>,roles:list<array{slug:string,name:string,locked:bool,features:array<string,bool>}>}
     */
    public static function matrix(): array
    {
        $roles = [];

        foreach (wp_roles()->roles as $slug => $role) {
            $caps = (array) ($role['capabilities'] ?? []);

            if (empty($caps['edit_posts']) && empty($caps['manage_options'])) {
                continue;
            }

            $locked = !empty($caps['manage_options']);
            $features = [];

            foreach (self::FEATURES as $feature) {
                $features[$feature] = $locked || !in_array((string) $slug, self::blocked($feature), true);
            }

            $roles[] = [
                'slug' => (string) $slug,
                'name' => (string) ($role['name'] ?? $slug),
                'locked' => $locked,
                'features' => $features,
            ];
        }

        return ['features' => self::FEATURES, 'roles' => $roles];
    }

    /**
     * Applies a role × feature matrix (true = allowed). Roles that can manage options and unknown roles or
     * features are ignored. A role not in the list keeps what it had.
     *
     * @param array<string,mixed> $grants Role slug => feature => bool.
     */
    public static function update(array $grants): void
    {
        $known = [];
        foreach (wp_roles()->roles as $slug => $role) {
            if (empty(((array) ($role['capabilities'] ?? []))['manage_options'])) {
                $known[] = (string) $slug;
            }
        }

        $next = [];

        foreach (self::FEATURES as $feature) {
            $blocked = self::blocked($feature);

            foreach ($grants as $slug => $features) {
                if (
                    !in_array((string) $slug, $known, true) ||
                    !is_array($features) ||
                    !array_key_exists($feature, $features)
                ) {
                    continue;
                }

                $blocked = array_values(array_diff($blocked, [(string) $slug]));

                if (!filter_var($features[$feature], FILTER_VALIDATE_BOOLEAN)) {
                    $blocked[] = (string) $slug;
                }
            }

            // A role removed from the site must not stay in the list for ever.
            $next[$feature] = array_values(array_intersect(array_unique($blocked), $known));
        }

        update_option(self::OPTION, $next);
    }
}
