<?php

/**
 * Import preview for the setup wizard.
 *
 * Tells what an import from another SEO plugin would pick up, and how much of it would meet
 * data SEOPulse already has, without writing anything. `run()` reads the database through the
 * migrators' read-only methods; `shape()` turns their numbers into the answer and is pure.
 *
 * @package SEOPulse\Admin\SetupWizard
 * @since 2.1.0
 */

declare(strict_types=1);

namespace SEOPulse\Admin\SetupWizard;

if (!defined('ABSPATH')) {
    exit;
}

use SEOPulse\Core\Abstracts\AbstractMigrator;
use SEOPulse\Core\Constants\Options;
use SEOPulse\Services\Migration\AIOSeoMigrator;
use SEOPulse\Services\Migration\RankMathMigrator;
use SEOPulse\Services\Migration\SeoPressMigrator;
use SEOPulse\Services\Migration\YoastMigrator;

/**
 * Read-only preview of an import.
 */
final class ImportPreview
{
    /**
     * Importable plugins, by slug.
     *
     * @var array<string, class-string<AbstractMigrator>>
     */
    public const MIGRATORS = [
        'yoast'    => YoastMigrator::class,
        'rankmath' => RankMathMigrator::class,
        'seopress' => SeoPressMigrator::class,
        'aioseo'   => AIOSeoMigrator::class,
    ];

    /**
     * Preview of the import from one plugin.
     *
     * @return array<string, mixed>|null Null when the plugin is unknown or has no data to import.
     */
    public static function run(string $slug): ?array
    {
        $class = self::MIGRATORS[ $slug ] ?? null;

        if ($class === null || !class_exists($class)) {
            return null;
        }

        $migrator = new $class();

        if (!$migrator->detect()['has_data']) {
            return null;
        }

        $global = get_option(Options::META_SEO_GLOBAL, []);

        return self::shape(
            $migrator->scan(),
            $migrator->countPostsWithSeopulseData(),
            is_array($global) && $global !== [],
        );
    }

    /**
     * Turns the scan and the overlap into the answer sent to the wizard.
     *
     * @param array<string, mixed> $scan             Result of `AbstractMigrator::scan()`.
     * @param int                  $posts_with_data  Posts that hold source data and SEOPulse data.
     * @param bool                 $has_global       Whether SEOPulse already has Meta SEO global settings.
     * @return array{
     *   modules: array<int, array{key: string, count: int}>,
     *   postMeta: int,
     *   totalPosts: int,
     *   conflicts: array{posts: int, global: bool},
     *   empty: bool
     * }
     */
    public static function shape(array $scan, int $posts_with_data, bool $has_global): array
    {
        $modules = [];

        foreach ((array) ($scan['modules'] ?? []) as $key => $count) {
            if ((int) $count > 0) {
                $modules[] = ['key' => (string) $key, 'count' => (int) $count];
            }
        }

        // Most numerous first, then by name, so the list does not move between runs.
        usort(
            $modules,
            static fn (array $a, array $b): int => [$b['count'], $a['key']] <=> [$a['count'], $b['key']],
        );

        $post_meta   = max(0, (int) ($scan['post_meta'] ?? 0));
        $total_posts = max(0, (int) ($scan['total_posts'] ?? 0));
        $conflicts   = min(max(0, $posts_with_data), $total_posts);

        return [
            'modules'    => $modules,
            'postMeta'   => $post_meta,
            'totalPosts' => $total_posts,
            'conflicts'  => [
                'posts'  => $conflicts,
                'global' => $has_global && $modules !== [],
            ],
            'empty'      => $modules === [] && $post_meta === 0,
        ];
    }
}
