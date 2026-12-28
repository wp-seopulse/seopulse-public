<?php

/**
 * Image SEO settings — one option for everything about images.
 *
 * Before 2.1.1 the settings of images lived in two options: the upload
 * automation in `seopulse_image_alt_settings` and the display formats in
 * `seopulse_meta_seo_global`. They are now stored together in `seopulse_images`
 * (with a schema version).
 *
 * Nothing breaks for code that still reads the old keys: every save is also
 * written to them, and until the migration has run the old keys are read.
 * This double write stays for the whole 2.x series.
 *
 * Attachment page redirects keep their own preferences (Preferences class):
 * the Images page writes them through Preferences::update().
 *
 * @package SEOPulse\Services
 * @since 2.1.1
 */

declare(strict_types=1);

namespace SEOPulse\Services;

if (!defined('ABSPATH')) {
    exit();
}

/**
 * ImageSettings class
 */
final class ImageSettings
{
    public const OPTION = 'seopulse_images';

    public const SCHEMA_VERSION = 1;

    /** Option of the upload automation (before 2.1.1, still kept up to date). */
    public const LEGACY_UPLOAD_OPTION = 'seopulse_image_alt_settings';

    /** Option of the global Meta SEO settings (before 2.1.1, still kept up to date). */
    public const LEGACY_DISPLAY_OPTION = 'seopulse_meta_seo_global';

    private const STRATEGIES = ['filename', 'title', 'parent'];

    /** @var array<string, string> Display / diagnostic key => key in the Meta SEO option */
    private const LEGACY_DISPLAY_KEYS = [
        'enabled' => 'enable_image_seo',
        'alt_format' => 'image_alt_format',
        'title_format' => 'image_title_format',
        'auto_rename' => 'image_auto_rename',
        'alt_from_keyword' => 'image_alt_from_keyword',
    ];

    /** @var array<string, string> */
    private const LEGACY_DIAGNOSTIC_KEYS = [
        'enabled' => 'enable_image_diagnostic',
        'size_threshold' => 'image_diagnostic_size_threshold',
    ];

    /** @var array<int, string> Boolean settings of the upload automation */
    private const UPLOAD_FLAGS = [
        'enabled',
        'overwrite',
        'rename_enabled',
        'bulk_rename_enabled',
        'auto_title',
        'auto_caption',
        'auto_description',
        'clean_filename',
    ];

    /**
     * Settings with their defaults.
     *
     * @return array{schema_version: int, upload: array<string, mixed>, display: array<string, mixed>, diagnostic:
     *     array<string, mixed>}
     */
    public static function defaults(): array
    {
        return [
            'schema_version' => self::SCHEMA_VERSION,
            'upload' => [
                'enabled' => false,
                'strategy' => 'filename',
                'overwrite' => false,
                'rename_enabled' => false,
                'bulk_rename_enabled' => false,
                'auto_title' => false,
                'auto_caption' => false,
                'auto_description' => false,
                'clean_filename' => false,
            ],
            'display' => [
                'enabled' => false,
                'alt_format' => '',
                'title_format' => '',
                'auto_rename' => false,
                'alt_from_keyword' => false,
            ],
            'diagnostic' => [
                'enabled' => false,
                'size_threshold' => '',
                'batch_size' => '',
            ],
        ];
    }

    /**
     * Current settings.
     *
     * @return array{schema_version: int, upload: array<string, mixed>, display: array<string, mixed>, diagnostic:
     *     array<string, mixed>}
     */
    public static function get(): array
    {
        $stored = get_option(self::OPTION, null);

        if (is_array($stored) && (int) ($stored['schema_version'] ?? 0) >= 1) {
            return self::normalize($stored);
        }

        return self::from_legacy();
    }

    /** Weight above which the Diagnostic calls an image heavy, in KB. */
    public const DEFAULT_SIZE_THRESHOLD_KB = 500;

    /**
     * Weight threshold of the Diagnostic, in bytes. An empty or unusable setting gives the default.
     */
    public static function size_threshold_bytes(): int
    {
        $kb = (int) self::get()['diagnostic']['size_threshold'];

        if ($kb < 10 || $kb > 102400) {
            $kb = self::DEFAULT_SIZE_THRESHOLD_KB;
        }

        return $kb * 1024;
    }

    /** Images handled by one step of Batch Fill, and its limits. */
    public const DEFAULT_BATCH_SIZE = 100;
    public const MIN_BATCH_SIZE = 10;
    public const MAX_BATCH_SIZE = 500;

    /**
     * Images handled by one step of Batch Fill. An empty or unusable setting gives the default; the value is
     * kept between the minimum and the maximum.
     */
    public static function batch_size(): int
    {
        $size = (int) self::get()['diagnostic']['batch_size'];

        if ($size < 1) {
            $size = self::DEFAULT_BATCH_SIZE;
        }

        /**
         * Filters the number of images handled by one step of Batch Fill.
         *
         * @param int $size Images per step (10 to 500)
         */
        $size = (int) apply_filters('seopulse_image_batch_size', $size);

        return max(self::MIN_BATCH_SIZE, min(self::MAX_BATCH_SIZE, $size));
    }

    /**
     * Upload automation settings (what ImageAltFiller::get_settings() returns).
     *
     * @return array<string, mixed>
     */
    public static function upload(): array
    {
        return self::get()['upload'];
    }

    /**
     * Display settings under their historical keys (enable_image_seo, image_alt_format...),
     * as ImageSeoRenderer reads them.
     *
     * @return array<string, mixed>
     */
    public static function display_flat(): array
    {
        $settings = self::get();
        $flat = [];

        foreach (self::LEGACY_DISPLAY_KEYS as $key => $legacy) {
            $flat[$legacy] = $settings['display'][$key];
        }

        foreach (self::LEGACY_DIAGNOSTIC_KEYS as $key => $legacy) {
            $flat[$legacy] = $settings['diagnostic'][$key];
        }

        return $flat;
    }

    /**
     * Saves changes (any group may be partial) and returns the settings after saving.
     *
     * The old options are updated too, so nothing that still reads them breaks.
     *
     * @param array<string, mixed> $changes Groups "upload", "display", "diagnostic"
     *
     * @return array{schema_version: int, upload: array<string, mixed>, display: array<string, mixed>, diagnostic:
     *     array<string, mixed>}
     */
    public static function save(array $changes): array
    {
        $current = self::get();

        foreach (['upload', 'display', 'diagnostic'] as $group) {
            if (isset($changes[$group]) && is_array($changes[$group])) {
                $current[$group] = array_merge(
                    $current[$group],
                    array_intersect_key($changes[$group], $current[$group]),
                );
            }
        }

        $current = self::normalize($current);

        // Autoloaded: the display settings are read on every front request.
        update_option(self::OPTION, $current, true);
        self::mirror($current);

        return $current;
    }

    /**
     * Saves display settings given under their historical keys (a write that goes through the Meta SEO
     * route, for instance).
     *
     * @param array<string, mixed> $flat enable_image_seo, image_alt_format...
     *
     * @return array{schema_version: int, upload: array<string, mixed>, display: array<string, mixed>, diagnostic:
     *     array<string, mixed>}
     */
    public static function save_flat(array $flat): array
    {
        $changes = ['display' => [], 'diagnostic' => []];

        foreach (self::LEGACY_DISPLAY_KEYS as $key => $legacy) {
            if (array_key_exists($legacy, $flat)) {
                $changes['display'][$key] = $flat[$legacy];
            }
        }

        foreach (self::LEGACY_DIAGNOSTIC_KEYS as $key => $legacy) {
            if (array_key_exists($legacy, $flat)) {
                $changes['diagnostic'][$key] = $flat[$legacy];
            }
        }

        return self::save($changes);
    }

    /**
     * Names of the keys of the Meta SEO option that now belong to Image SEO.
     *
     * @return array<int, string>
     */
    public static function legacy_display_keys(): array
    {
        return array_merge(array_values(self::LEGACY_DISPLAY_KEYS), array_values(self::LEGACY_DIAGNOSTIC_KEYS));
    }

    /**
     * Creates the unified option from the old ones. Safe to run again: an existing option is kept.
     */
    public static function migrate(): bool
    {
        $stored = get_option(self::OPTION, null);

        if (is_array($stored) && (int) ($stored['schema_version'] ?? 0) >= 1) {
            return true;
        }

        update_option(self::OPTION, self::from_legacy(), true);

        return true;
    }

    /**
     * Settings built from the old options.
     *
     * @return array{schema_version: int, upload: array<string, mixed>, display: array<string, mixed>, diagnostic:
     *     array<string, mixed>}
     */
    private static function from_legacy(): array
    {
        $settings = self::defaults();

        $upload = get_option(self::LEGACY_UPLOAD_OPTION, []);
        if (is_array($upload)) {
            $settings['upload'] = array_merge($settings['upload'], array_intersect_key($upload, $settings['upload']));
        }

        $global = get_option(self::LEGACY_DISPLAY_OPTION, []);
        if (is_array($global)) {
            foreach (self::LEGACY_DISPLAY_KEYS as $key => $legacy) {
                if (array_key_exists($legacy, $global)) {
                    $settings['display'][$key] = $global[$legacy];
                }
            }

            foreach (self::LEGACY_DIAGNOSTIC_KEYS as $key => $legacy) {
                if (array_key_exists($legacy, $global)) {
                    $settings['diagnostic'][$key] = $global[$legacy];
                }
            }
        }

        return self::normalize($settings);
    }

    /**
     * Gives every value its type and drops what is not a setting.
     *
     * @param array<string, mixed> $settings Settings, possibly incomplete or with loose types
     *
     * @return array{schema_version: int, upload: array<string, mixed>, display: array<string, mixed>, diagnostic:
     *     array<string, mixed>}
     */
    private static function normalize(array $settings): array
    {
        $defaults = self::defaults();
        $upload = array_merge($defaults['upload'], is_array($settings['upload'] ?? null) ? $settings['upload'] : []);
        $display = array_merge(
            $defaults['display'],
            is_array($settings['display'] ?? null) ? $settings['display'] : [],
        );
        $diag = array_merge(
            $defaults['diagnostic'],
            is_array($settings['diagnostic'] ?? null) ? $settings['diagnostic'] : [],
        );

        $clean_upload = [];

        foreach (self::UPLOAD_FLAGS as $flag) {
            $clean_upload[$flag] = !empty($upload[$flag]) && $upload[$flag] !== 'false';
        }

        $clean_upload['strategy'] = in_array($upload['strategy'] ?? '', self::STRATEGIES, true)
            ? (string) $upload['strategy']
            : 'filename';

        return [
            'schema_version' => self::SCHEMA_VERSION,
            'upload' => array_merge($defaults['upload'], $clean_upload),
            'display' => [
                'enabled' => self::flag($display['enabled']),
                'alt_format' => sanitize_text_field((string) $display['alt_format']),
                'title_format' => sanitize_text_field((string) $display['title_format']),
                'auto_rename' => self::flag($display['auto_rename']),
                'alt_from_keyword' => self::flag($display['alt_from_keyword']),
            ],
            'diagnostic' => [
                'enabled' => self::flag($diag['enabled']),
                'size_threshold' => sanitize_text_field((string) $diag['size_threshold']),
                'batch_size' => sanitize_text_field((string) $diag['batch_size']),
            ],
        ];
    }

    private static function flag($value): bool
    {
        return !empty($value) && $value !== 'false' && $value !== '0';
    }

    /**
     * Keeps the old options up to date.
     *
     * @param array<string, mixed> $settings Normalized settings
     */
    private static function mirror(array $settings): void
    {
        update_option(self::LEGACY_UPLOAD_OPTION, $settings['upload']);

        $global = get_option(self::LEGACY_DISPLAY_OPTION, []);
        $global = is_array($global) ? $global : [];

        foreach (self::LEGACY_DISPLAY_KEYS as $key => $legacy) {
            $global[$legacy] = $settings['display'][$key];
        }

        foreach (self::LEGACY_DIAGNOSTIC_KEYS as $key => $legacy) {
            $global[$legacy] = $settings['diagnostic'][$key];
        }

        update_option(self::LEGACY_DISPLAY_OPTION, $global, false);
    }
}
