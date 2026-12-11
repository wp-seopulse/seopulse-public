<?php

/**
 * Admin colour theme (light / dark / auto)
 *
 * Each user picks how the SEOPulse admin screens look: always light, always
 * dark, or "auto" (follows the operating system). The choice is stored in the
 * user meta `seopulse_admin_theme`, edited through the core REST route
 * `/wp/v2/users/me` and exposed to the stylesheets as a body class:
 *
 *   seopulse-theme-light | seopulse-theme-dark | seopulse-theme-auto
 *
 * The classes are only added on SEOPulse screens and on the post editor (where the
 * editor sidebar and the WooCommerce product meta box live), so the rest of the
 * admin is never touched. Light is the default: nothing changes for a site until
 * a user chooses another mode (or an integrator changes the default with the
 * `seopulse_admin_theme_default` filter).
 *
 * @package SEOPulse\Admin
 * @since 2.0.0
 */

declare(strict_types=1);

namespace SEOPulse\Admin;

if (!defined('ABSPATH')) {
    exit;
}

use SEOPulse\Core\Contracts\ExecuteHooks;

/**
 * AdminTheme class
 *
 * Implements ExecuteHooks (not ExecuteHooksAdmin): the user meta must be known
 * to the REST API, and REST requests are not `is_admin()` requests.
 */
class AdminTheme implements ExecuteHooks
{
    /** User meta key holding the chosen mode. */
    public const META_KEY = 'seopulse_admin_theme';

    public const MODE_AUTO  = 'auto';
    public const MODE_LIGHT = 'light';
    public const MODE_DARK  = 'dark';

    /** Allowed modes, in the order the header button cycles through them. */
    public const MODES = [self::MODE_LIGHT, self::MODE_DARK, self::MODE_AUTO];

    /** Prefix of the body classes. */
    public const BODY_CLASS_PREFIX = 'seopulse-theme-';

    /**
     * Extra body class on full admin pages (as opposed to the post editor): the page
     * itself (background, notices, links) follows the theme, not only SEOPulse boxes.
     */
    public const PAGE_CLASS = 'seopulse-theme-page';

    /**
     * Registers hooks
     *
     * @return void
     */
    public function hooks(): void
    {
        add_action('init', [$this, 'register_meta']);
        add_filter('admin_body_class', [$this, 'filter_body_class']);
    }

    /**
     * Declares the user meta so that core's users REST route accepts it.
     *
     * @return void
     */
    public function register_meta(): void
    {
        register_meta('user', self::META_KEY, [
            'type'              => 'string',
            'single'            => true,
            'show_in_rest'      => [
                'schema' => [
                    'type' => 'string',
                    // An empty value means "back to the default mode".
                    'enum' => array_merge([''], self::MODES),
                ],
            ],
            'sanitize_callback' => [self::class, 'sanitize_mode'],
            'auth_callback'     => [self::class, 'can_edit'],
        ]);
    }

    /**
     * Meta authorisation: a user may only change their own setting
     * (or any user's, when they can edit that user).
     *
     * @param bool   $allowed  Whether the user can edit the meta (ignored).
     * @param string $meta_key Meta key (ignored).
     * @param int    $user_id  ID of the user the meta belongs to.
     * @return bool
     */
    public static function can_edit($allowed, $meta_key, $user_id): bool
    {
        unset($allowed, $meta_key);

        return current_user_can('edit_user', (int) $user_id);
    }

    /**
     * Keeps a known mode, returns an empty string otherwise (meaning "use the default").
     *
     * @param mixed $value Raw value.
     * @return string
     */
    public static function sanitize_mode($value): string
    {
        $value = is_string($value) ? strtolower(trim($value)) : '';

        return in_array($value, self::MODES, true) ? $value : '';
    }

    /**
     * Mode chosen by a user, or the default one.
     *
     * @param int $user_id User ID (0 = current user).
     * @return string One of self::MODES.
     */
    public static function get_mode(int $user_id = 0): string
    {
        $user_id = $user_id > 0 ? $user_id : get_current_user_id();
        $stored  = $user_id > 0 ? self::sanitize_mode(get_user_meta($user_id, self::META_KEY, true)) : '';

        return $stored !== '' ? $stored : self::get_default_mode();
    }

    /**
     * Mode used for users who have not chosen one.
     *
     * @return string One of self::MODES.
     */
    public static function get_default_mode(): string
    {
        /**
         * Filters the admin theme used by users who have not picked one.
         *
         * Light by default so that updating the plugin never changes how a site
         * looks. Return `auto` to follow each user's system preference, or `dark`.
         *
         * @since 2.0.0
         * @param string $mode One of `light`, `dark`, `auto`.
         */
        $mode = self::sanitize_mode(apply_filters('seopulse_admin_theme_default', self::MODE_LIGHT));

        return $mode !== '' ? $mode : self::MODE_LIGHT;
    }

    /**
     * Whether the current screen gets a theme class.
     *
     * Covered: the SEOPulse pages and the post editor (edit and add screens,
     * attachments excluded). Not covered by default: the PRO add-on screens, the
     * setup wizard and every other admin screen.
     *
     * @param \WP_Screen|null $screen Screen to test.
     * @return bool
     */
    public static function is_themed_screen($screen): bool
    {
        if (!$screen instanceof \WP_Screen) {
            return false;
        }

        $id = (string) $screen->id;

        $themed = $id === 'toplevel_page_seopulse'
            || (str_starts_with($id, 'seopulse_page_') && !str_starts_with($id, 'seopulse_page_seopulse-pro-'))
            || $id === 'admin_page_seopulse-setup-wizard'
            || ($screen->base === 'post' && $screen->post_type !== 'attachment');

        /**
         * Filters whether a screen follows the SEOPulse admin theme.
         *
         * Add-ons return true for their own screens once their stylesheets use the
         * `--sp-*` design tokens, so that the dark mode reaches them as well.
         *
         * @since 2.0.0
         * @param bool       $themed Whether the screen follows the theme.
         * @param \WP_Screen $screen Current screen.
         */
        return (bool) apply_filters('seopulse_admin_theme_enabled', $themed, $screen);
    }

    /**
     * Adds the theme class to the admin body.
     *
     * @param string $classes Space-separated body classes.
     * @return string
     */
    public function filter_body_class($classes): string
    {
        $classes = is_string($classes) ? $classes : '';

        $screen = function_exists('get_current_screen') ? get_current_screen() : null;

        if (!self::is_themed_screen($screen)) {
            return $classes;
        }

        $added = self::BODY_CLASS_PREFIX . self::get_mode();

        // The post editor keeps WordPress' own look: only SEOPulse's sidebar and boxes follow the theme.
        if ($screen->base !== 'post') {
            $added .= ' ' . self::PAGE_CLASS;
        }

        return trim($classes . ' ' . $added);
    }
}
