<?php

/**
 * Detects other SEO plugins and decides which <head> tag families SEOPulse prints.
 *
 * Two SEO plugins printing the same tags produce duplicate title, description,
 * canonical, Open Graph and Twitter tags. By default SEOPulse defers to the
 * plugin already in charge ("defer" mode): it does not print the contested
 * families and tells the administrator why. "force" keeps SEOPulse output.
 *
 * - Option `seopulse_conflict_mode` ('defer' | 'force'), filter `seopulse_conflict_mode`.
 * - Filter `seopulse_conflicting_plugins` (slug => label) to add or remove detected plugins.
 *
 * @package SEOPulse\Core\Compat
 * @since 1.9.5
 */

declare(strict_types=1);

namespace SEOPulse\Core\Compat;

if (!defined('ABSPATH')) {
    exit();
}

final class ConflictGuard
{
    public const MODE_OPTION = 'seopulse_conflict_mode';
    public const MODE_DEFER = 'defer';
    public const MODE_FORCE = 'force';

    /** User meta holding the signature of the notice the user dismissed. */
    public const DISMISS_META = 'seopulse_conflict_notice_dismissed';
    public const DISMISS_ACTION = 'seopulse_dismiss_conflict';

    /** Tag families SEOPulse may print in the <head>. */
    public const FAMILIES = ['title', 'description', 'canonical', 'opengraph', 'twitter', 'robots'];

    /**
     * slug => [label, version constant, fallback function].
     *
     * @var array<string, array{0:string,1:string,2:string}>
     */
    private const KNOWN = [
        'yoast' => ['Yoast SEO', 'WPSEO_VERSION', 'yoast_json_ld'],
        'rank_math' => ['Rank Math SEO', 'RANK_MATH_VERSION', 'rank_math'],
        'seopress' => ['SEOPress', 'SEOPRESS_VERSION', 'seopress_get_service'],
        'aioseo' => ['All in One SEO', 'AIOSEO_VERSION', 'aioseo'],
        'tsf' => ['The SEO Framework', 'THE_SEO_FRAMEWORK_VERSION', 'the_seo_framework'],
    ];

    /** @var array<string,string>|null */
    private static ?array $detected = null;

    /**
     * Active competing SEO plugins.
     *
     * @return array<string,string> slug => label
     */
    public static function detected(): array
    {
        if (null !== self::$detected) {
            return self::$detected;
        }

        $found = [];
        foreach (self::KNOWN as $slug => [$label, $constant, $function]) {
            if (defined($constant) || function_exists($function)) {
                $found[$slug] = $label;
            }
        }

        /**
         * Filters the detected competing SEO plugins.
         *
         * @param array<string,string> $found slug => label.
         */
        $filtered = apply_filters('seopulse_conflicting_plugins', $found);

        self::$detected = is_array($filtered) ? array_map('strval', array_filter($filtered, 'is_scalar')) : $found;

        return self::$detected;
    }

    public static function hasConflict(): bool
    {
        return self::detected() !== [];
    }

    /**
     * 'defer' (default) or 'force'.
     */
    public static function mode(): string
    {
        $mode = apply_filters('seopulse_conflict_mode', get_option(self::MODE_OPTION, self::MODE_DEFER));

        return self::MODE_FORCE === $mode ? self::MODE_FORCE : self::MODE_DEFER;
    }

    /**
     * Whether SEOPulse must NOT print this tag family.
     *
     * @param string $family One of self::FAMILIES.
     */
    public static function defers(string $family): bool
    {
        return in_array($family, self::FAMILIES, true) && self::hasConflict() && self::MODE_DEFER === self::mode();
    }

    /**
     * Forgets the per-request detection (tests, or after the filter changed).
     */
    public static function reset(): void
    {
        self::$detected = null;
    }

    /**
     * Admin-facing summary, usable by a dashboard or REST view later.
     *
     * @return array{detected: array<string,string>, mode: string, deferred: list<string>}
     */
    public static function report(): array
    {
        $deferred = [];
        foreach (self::FAMILIES as $family) {
            if (self::defers($family)) {
                $deferred[] = $family;
            }
        }

        return ['detected' => self::detected(), 'mode' => self::mode(), 'deferred' => $deferred];
    }

    // ── Admin notice ───────────────────────────────────────────────────

    public static function registerAdminHooks(): void
    {
        add_action('admin_notices', [self::class, 'renderNotice']);
        add_action('admin_post_' . self::DISMISS_ACTION, [self::class, 'handleDismiss']);
    }

    /**
     * Changes when the plugin set or the mode changes, so the notice comes back.
     */
    public static function signature(): string
    {
        $slugs = array_keys(self::detected());
        sort($slugs);

        return md5(self::mode() . '|' . implode(',', $slugs));
    }

    public static function isNoticeDismissed(int $userId): bool
    {
        return $userId > 0 && get_user_meta($userId, self::DISMISS_META, true) === self::signature();
    }

    public static function dismiss(int $userId): void
    {
        if ($userId > 0) {
            update_user_meta($userId, self::DISMISS_META, self::signature());
        }
    }

    /**
     * The notice text (already escaped), or '' when there is nothing to say.
     */
    public static function noticeMessage(): string
    {
        $names = implode(', ', array_map('esc_html', self::detected()));

        if ('' === $names) {
            return '';
        }

        if (self::MODE_FORCE === self::mode()) {
            return sprintf(
                /* translators: %s: names of the other SEO plugins. */
                esc_html__(
                    '%s is also active and SEOPulse is set to keep printing its own title, description, canonical, Open Graph, Twitter and robots tags. These tags may appear twice on your pages.',
                    'seopulse',
                ),
                '<strong>' . $names . '</strong>',
            );
        }

        return sprintf(
            /* translators: %s: names of the other SEO plugins. */
            esc_html__(
                '%s is active, so SEOPulse does not print the title, description, canonical, Open Graph, Twitter and robots tags, to avoid duplicates. Your SEOPulse settings are kept and apply again if you deactivate it. The Migration tool can import its data.',
                'seopulse',
            ),
            '<strong>' . $names . '</strong>',
        );
    }

    public static function renderNotice(): void
    {
        if (!self::hasConflict() || !current_user_can('manage_options') || !self::isRelevantScreen()) {
            return;
        }

        $userId = (int) get_current_user_id();

        if (self::isNoticeDismissed($userId)) {
            return;
        }

        $url = wp_nonce_url(admin_url('admin-post.php?action=' . self::DISMISS_ACTION), self::DISMISS_ACTION);

        printf(
            '<div class="notice notice-warning"><p>%s</p><p><a href="%s">%s</a></p></div>',
            wp_kses(self::noticeMessage(), ['strong' => []]),
            esc_url($url),
            esc_html__('Do not show this again', 'seopulse'),
        );
    }

    public static function handleDismiss(): void
    {
        check_admin_referer(self::DISMISS_ACTION);

        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to do this.', 'seopulse'), 403);
        }

        self::dismiss((int) get_current_user_id());

        wp_safe_redirect(wp_get_referer() ?: admin_url());
        exit();
    }

    /**
     * Only where it matters: SEOPulse screens, Dashboard and Plugins.
     */
    private static function isRelevantScreen(): bool
    {
        global $pagenow;

        if (in_array($pagenow ?? '', ['index.php', 'plugins.php'], true)) {
            return true;
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only screen detection.
        $page = isset($_GET['page']) ? sanitize_key(wp_unslash((string) $_GET['page'])) : '';

        return str_starts_with($page, 'seopulse');
    }
}
