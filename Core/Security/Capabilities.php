<?php

/**
 * SEOPulse capabilities (ADM-01).
 *
 * Five areas, each with its own capability, so a site owner can let an editor handle redirects
 * without handing over the whole site:
 *
 *   seopulse_manage_redirects  Redirections, 404 monitor
 *   seopulse_manage_sitemap    Sitemaps, indexing
 *   seopulse_manage_metaseo    Meta SEO, archives, local SEO, image tools
 *   seopulse_manage_analytics  Analytics and cookie consent
 *   seopulse_manage_settings   Everything else: tools, setup wizard, logs, modules
 *
 * Anyone who can `manage_options` holds every one of them automatically (nothing to install or
 * migrate, super admins included). Other roles get them through the role manager, which only
 * `manage_options` users can open: these capabilities never let someone grant themselves more.
 *
 * @package SEOPulse
 * @since   1.9.5
 */

declare(strict_types=1);

namespace SEOPulse\Core\Security;

if (!defined('ABSPATH')) {
    exit();
}

final class Capabilities
{
    public const PREFIX = 'seopulse_manage_';

    /** Area keys, the safest ("settings") last as the fallback of unknown values. */
    public const AREAS = ['redirects', 'sitemap', 'metaseo', 'analytics', 'settings'];

    /** register_setting() groups, whose options.php save needs the capability of their area. */
    private const SETTING_GROUPS = [
        'seopulse_meta_seo_group' => 'metaseo',
        'seopulse_local_seo_group' => 'metaseo',
        'seopulse_sitemap_settings' => 'sitemap',
    ];

    public static function register(): void
    {
        add_filter('user_has_cap', [self::class, 'grantToAdministrators'], 10, 3);

        foreach (self::SETTING_GROUPS as $group => $area) {
            add_filter('option_page_capability_' . $group, static fn(): string => self::cap($area));
        }
    }

    /** Capability name of an area (unknown areas fall back to the strictest one). */
    public static function cap(string $area): string
    {
        return self::PREFIX . (in_array($area, self::AREAS, true) ? $area : 'settings');
    }

    /** Whether the current user may manage an area. */
    public static function can(string $area = 'settings'): bool
    {
        return current_user_can(self::cap($area));
    }

    /**
     * Whoever can manage the site's options holds every SEOPulse capability.
     *
     * @param array<string,bool> $allcaps Capabilities of the user.
     * @param array<int,string> $caps Capabilities being checked.
     * @return array<string,bool>
     */
    public static function grantToAdministrators(array $allcaps, array $caps): array
    {
        if (empty($allcaps['manage_options'])) {
            return $allcaps;
        }

        foreach (self::AREAS as $area) {
            $allcaps[self::cap($area)] = true;
        }

        return $allcaps;
    }

    /**
     * The role × area matrix, for the role manager.
     *
     * @return array{areas:list<string>,roles:list<array{slug:string,name:string,locked:bool,areas:array<string,bool>}>}
     */
    public static function matrix(): array
    {
        $roles = [];

        foreach (wp_roles()->roles as $slug => $role) {
            $caps = (array) ($role['capabilities'] ?? []);
            // Administrators (and any role that can manage options) hold everything: shown, not editable.
            $locked = !empty($caps['manage_options']);
            $areas = [];

            foreach (self::AREAS as $area) {
                $areas[$area] = $locked || !empty($caps[self::cap($area)]);
            }

            $roles[] = [
                'slug' => (string) $slug,
                'name' => (string) ($role['name'] ?? $slug),
                'locked' => $locked,
                'areas' => $areas,
            ];
        }

        return ['areas' => self::AREAS, 'roles' => $roles];
    }

    /**
     * Applies a role × area matrix.
     *
     * Unknown roles and areas are ignored, and roles that can manage options are never touched.
     *
     * @param array<string,array<string,mixed>> $grants Role slug => area => bool.
     */
    public static function update(array $grants): void
    {
        foreach ($grants as $slug => $areas) {
            $role = wp_roles()->get_role((string) $slug);

            if (null === $role || $role->has_cap('manage_options') || !is_array($areas)) {
                continue;
            }

            foreach (self::AREAS as $area) {
                if (!array_key_exists($area, $areas)) {
                    continue;
                }

                if (filter_var($areas[$area], FILTER_VALIDATE_BOOLEAN)) {
                    $role->add_cap(self::cap($area));
                } else {
                    $role->remove_cap(self::cap($area));
                }
            }
        }
    }

    /** Removes every SEOPulse capability from every role (uninstall). */
    public static function removeAll(): void
    {
        foreach (wp_roles()->role_objects as $role) {
            foreach (self::AREAS as $area) {
                $role->remove_cap(self::cap($area));
            }
        }
    }
}
