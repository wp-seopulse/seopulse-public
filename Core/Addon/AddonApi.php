<?php

/**
 * The surface an add-on may rely on (contract v1).
 *
 * Everything else in SEOPulse (container, module manager, discovery classes, repositories,
 * services, admin classes) is internal and may change without notice: an add-on reaches the
 * monitor, the redirects, the analysis and the admin chrome through the methods below.
 *
 * Stable besides this class: the hook contracts in SEOPulse\Core\Contracts (ExecuteHooks,
 * ExecuteHooksAdmin, ExecuteHooksFrontend, ModuleInterface), the #[AsModule] attribute, the base
 * classes SEOPulse\Core\Abstracts\RestController and SEOPulse\Core\Abstracts\AbstractDataEncryption,
 * the SEOPulse\Core\Constants\PostMeta keys, the filters and actions listed in
 * docs/EXTENSION-POINTS.md and the REST namespace seopulse/v1.
 *
 * @package SEOPulse
 * @since   1.9.5
 */

declare(strict_types=1);

namespace SEOPulse\Core\Addon;

use SEOPulse\Core\Container\Container;
use SEOPulse\Core\Module\ModuleDefinition;
use SEOPulse\Core\Module\ModuleDiscovery;
use SEOPulse\Core\Module\ModuleManager;

if (!defined('ABSPATH')) {
    exit;
}

final class AddonApi
{
    public function __construct(
        private readonly AddonDescriptor $descriptor,
        private readonly Container $container,
        private readonly ModuleManager $modules,
    ) {
    }

    public function descriptor(): AddonDescriptor
    {
        return $this->descriptor;
    }

    /** Installed SEOPulse version. */
    public function coreVersion(): string
    {
        return defined('SEOPULSE_VERSION') ? (string) SEOPULSE_VERSION : '';
    }

    /**
     * Scans a directory for classes marked #[AsModule].
     *
     * @param string $directory Absolute path.
     * @param string $namespace Namespace of that directory, without trailing backslash.
     * @return list<array<string, mixed>> Module rows, ready for registerModules() (and safe to cache).
     */
    public function discoverModules(string $directory, string $namespace): array
    {
        $rows = [];

        foreach ((new ModuleDiscovery())->discover([$directory => $namespace]) as $definition) {
            $rows[] = self::toRow($definition);
        }

        return $rows;
    }

    /**
     * Registers modules. Rows come from discoverModules() or from a cache of it.
     *
     * @param list<array<string, mixed>> $rows Module rows (key, label, description, icon, className, pro, default, requires, namespace).
     */
    public function registerModules(array $rows): void
    {
        foreach ($rows as $row) {
            $this->modules->registerDefinition(new ModuleDefinition(
                key: (string) $row['key'],
                label: (string) $row['label'],
                description: (string) ($row['description'] ?? ''),
                icon: (string) ($row['icon'] ?? ''),
                className: (string) $row['className'],
                pro: (bool) ($row['pro'] ?? false),
                default: (bool) ($row['default'] ?? true),
                requires: (array) ($row['requires'] ?? []),
                namespace: isset($row['namespace']) ? (string) $row['namespace'] : null,
            ));
        }
    }

    /**
     * Decides which module an add-on class belongs to (null = always loaded).
     *
     * The prefix is relative to the add-on root namespace ("Api\\FooController", "Admin\\").
     * First match wins, a class that matches nothing is never loaded.
     *
     * @param array<string, string|null> $mappings Prefix => module key.
     */
    public function mapNamespaces(array $mappings): void
    {
        $this->modules->registerNamespaceMappings($mappings);
    }

    /**
     * Registers classes that implement a hook contract so SEOPulse calls their hooks().
     *
     * @param list<class-string|string> $classes Fully qualified class names.
     */
    public function registerHookClasses(array $classes): void
    {
        foreach ($classes as $class) {
            $this->container->setAction($class);
        }
    }

    /**
     * Tells SEOPulse whether the add-on's premium modules may run (license check).
     *
     * @param callable():bool $checker Evaluated each time a module flagged "pro" is booted.
     */
    public function setLicenseChecker(callable $checker): void
    {
        $this->modules->setLicenseChecker($checker);
    }

    /** Whether a module (SEOPulse's or an add-on's) is enabled. */
    public function isModuleEnabled(string $key): bool
    {
        return $this->modules->isModuleEnabled($key);
    }

    /**
     * Enables a module and fires "seopulse_module_enabled".
     *
     * Refused (false) when the module is unknown, one of its dependencies is not enabled, or it is
     * a Pro module and the licence checker says no. Enabling a module that already is, is a success.
     *
     * Add-ons must use this, not the "seopulse_modules_enabled" option: writing the option directly
     * skips the licence and dependency checks and the action.
     *
     * @since 1.9.5 Added to contract v1: an add-on that calls it declares minCore 1.9.5 or later.
     */
    public function enableModule(string $key): bool
    {
        return $this->modules->enable($key);
    }

    /**
     * Disables a module, the modules that depend on it, and fires "seopulse_module_disabled".
     *
     * An add-on listens to that action to unschedule the events of its modules (nothing else
     * does). False when the module is unknown.
     *
     * @since 1.9.5 Added to contract v1: an add-on that calls it declares minCore 1.9.5 or later.
     */
    public function disableModule(string $key): bool
    {
        return $this->modules->disable($key);
    }

    /**
     * Counters of the 404 monitor (total, active, ... as the monitor reports them).
     *
     * @return array<string, mixed> Empty when the monitor is not available.
     * @since 1.9.5 Added to contract v1: an add-on that calls it declares minCore 1.9.5 or later.
     */
    public function monitor404Summary(): array
    {
        if (!class_exists(\SEOPulse\Modules\Monitor404\Monitor404Repository::class)) {
            return [];
        }

        return (new \SEOPulse\Modules\Monitor404\Monitor404Repository())->getSummary();
    }

    /**
     * Redirect counters: total, active, disabled, scheduled, total_hits.
     *
     * @return array<string, int> Empty when the redirect manager is not available.
     * @since 1.9.5 Added to contract v1: an add-on that calls it declares minCore 1.9.5 or later.
     */
    public function redirectStats(): array
    {
        if (!class_exists(\SEOPulse\Modules\Redirections\RedirectRepository::class)) {
            return [];
        }

        return (new \SEOPulse\Modules\Redirections\RedirectRepository())->getStats();
    }

    /**
     * Redirect chains and loops currently stored.
     *
     * @return array{chains: array[], loops: array[]}
     * @since 1.9.5 Added to contract v1: an add-on that calls it declares minCore 1.9.5 or later.
     */
    public function redirectProblems(): array
    {
        if (!class_exists(\SEOPulse\Modules\Redirections\RedirectRepository::class)) {
            return ['chains' => [], 'loops' => []];
        }

        return (new \SEOPulse\Modules\Redirections\RedirectRepository())->detectChainsAndLoops();
    }

    /**
     * Creates a redirect unless one already exists for this source.
     *
     * @param string $description Free text kept with the redirect (e.g. the add-on feature).
     * @return bool True when a redirect was created, false when it already existed or could not be created.
     * @since 1.9.5 Added to contract v1: an add-on that calls it declares minCore 1.9.5 or later.
     */
    public function createRedirectIfMissing(string $source, string $target, int $type = 301, string $description = ''): bool
    {
        if (!class_exists(\SEOPulse\Modules\Redirections\RedirectRepository::class)) {
            return false;
        }

        $repo = new \SEOPulse\Modules\Redirections\RedirectRepository();

        if (!$repo->tableExists() || !empty($repo->findBySource($source))) {
            return false;
        }

        return $repo->create([
            'source_url'    => $source,
            'target_url'    => $target,
            'redirect_type' => $type,
            'description'   => $description,
        ]) !== false;
    }

    /**
     * 404 log figures over an optional window, for reports and dashboards.
     *
     * Filters (all optional): `since` / `until` (MySQL datetimes, site-local like the log), `status`
     * ('active', 'redirected', 'ignored'), `limit` (rows of `top`, 0 to 50, default 10).
     *
     * @param array{since?: string, until?: string, status?: string, limit?: int} $filters
     * @return array{hits: int, unique_urls: int, fixed: int, top: array<int, array{url: string, hits: int, referrer: string, last_hit: string}>}
     *                                                                                                                                            Zeroes and an empty list when the 404 monitor is not available.
     * @since 1.9.5 Added to contract v1: an add-on that calls it declares minCore 1.9.5 or later.
     */
    public function monitor404Report(array $filters = []): array
    {
        global $wpdb;

        $empty = ['hits' => 0, 'unique_urls' => 0, 'fixed' => 0, 'top' => []];
        $table = $wpdb->prefix . 'seopulse_404_logs';

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table)) !== $table) {
            return $empty;
        }

        $where  = ['1=1'];
        $params = [];
        if (!empty($filters['since'])) {
            $where[]  = 'last_hit >= %s';
            $params[] = (string) $filters['since'];
        }
        if (!empty($filters['until'])) {
            $where[]  = 'last_hit <= %s';
            $params[] = (string) $filters['until'];
        }
        if (!empty($filters['status'])) {
            $where[]  = 'status = %s';
            $params[] = (string) $filters['status'];
        }
        $whereSql = implode(' AND ', $where);
        $limit    = max(0, min(50, (int) ($filters['limit'] ?? 10)));

        // phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $table is prefixed, $whereSql is built from fixed fragments with placeholders.
        $sql = "SELECT COALESCE(SUM(hits), 0) AS hits, COUNT(*) AS unique_urls,
                       COALESCE(SUM(CASE WHEN status = 'redirected' OR redirect_id IS NOT NULL THEN 1 ELSE 0 END), 0) AS fixed
                FROM {$table} WHERE {$whereSql}";
        $row = $wpdb->get_row($params ? $wpdb->prepare($sql, ...$params) : $sql, ARRAY_A);

        $top = [];
        if ($limit > 0) {
            $sqlTop = "SELECT url, hits, referrer, last_hit FROM {$table} WHERE {$whereSql} ORDER BY hits DESC LIMIT %d";
            $top    = $wpdb->get_results($wpdb->prepare($sqlTop, ...array_merge($params, [$limit])), ARRAY_A) ?: [];
        }
        // phpcs:enable

        return [
            'hits'        => (int) ($row['hits'] ?? 0),
            'unique_urls' => (int) ($row['unique_urls'] ?? 0),
            'fixed'       => (int) ($row['fixed'] ?? 0),
            'top'         => array_map(static fn (array $r): array => [
                'url'      => (string) $r['url'],
                'hits'     => (int) $r['hits'],
                'referrer' => (string) ($r['referrer'] ?? ''),
                'last_hit' => (string) ($r['last_hit'] ?? ''),
            ], $top),
        ];
    }

    /**
     * Active redirects: count, total hits and the most used ones.
     *
     * @param int $limit Rows of `top` (0 to 50, default 10).
     * @return array{active: int, hits: int, top: array<int, array{source_url: string, target_url: string, redirect_type: int, hits: int}>}
     *                                                                                                                                      Zeroes and an empty list when the redirect manager is not available.
     * @since 1.9.5 Added to contract v1: an add-on that calls it declares minCore 1.9.5 or later.
     */
    public function redirectReport(int $limit = 10): array
    {
        global $wpdb;

        $table = $wpdb->prefix . 'seopulse_redirects';

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table)) !== $table) {
            return ['active' => 0, 'hits' => 0, 'top' => []];
        }

        $limit = max(0, min(50, $limit));

        // phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $table is prefixed.
        $row = $wpdb->get_row(
            $wpdb->prepare("SELECT COUNT(*) AS active, COALESCE(SUM(hits), 0) AS hits FROM {$table} WHERE status = %s", 'active'),
            ARRAY_A,
        );
        $top = $limit > 0 ? ($wpdb->get_results(
            $wpdb->prepare(
                "SELECT source_url, target_url, redirect_type, hits FROM {$table} WHERE status = %s ORDER BY hits DESC LIMIT %d",
                'active',
                $limit,
            ),
            ARRAY_A,
        ) ?: []) : [];
        // phpcs:enable

        return [
            'active' => (int) ($row['active'] ?? 0),
            'hits'   => (int) ($row['hits'] ?? 0),
            'top'    => array_map(static fn (array $r): array => [
                'source_url'    => (string) $r['source_url'],
                'target_url'    => (string) $r['target_url'],
                'redirect_type' => (int) $r['redirect_type'],
                'hits'          => (int) $r['hits'],
            ], $top),
        ];
    }

    /**
     * SEO analysis of a post by the Core analyzers (score, checks, recommendations).
     *
     * @return array<string, mixed> Empty when the analyzers are not available.
     * @since 1.9.5 Added to contract v1: an add-on that calls it declares minCore 1.9.5 or later.
     */
    public function analyzePost(\WP_Post $post): array
    {
        if (!class_exists(\SEOPulse\Services\ScoreCalculator::class)) {
            return [];
        }

        return (new \SEOPulse\Services\ScoreCalculator())->calculate($post);
    }

    /**
     * Renders an admin page of a module inside the Core wrapper: header, "module disabled" notice
     * and overlay are handled by the Core, the add-on only prints its content.
     *
     * @param callable():void $content Prints the page body.
     * @since 1.9.5 Added to contract v1: an add-on that calls it declares minCore 1.9.5 or later.
     */
    public function renderModulePage(string $moduleKey, string $pageTitle, callable $content): void
    {
        \SEOPulse\Admin\AdminPageContent::begin($moduleKey, $pageTitle);
        $content();
        \SEOPulse\Admin\AdminPageContent::end();
    }

    /**
     * Prints the Core admin header (breadcrumb bar) for a page that does not use renderModulePage().
     *
     * @since 1.9.5 Added to contract v1: an add-on that calls it declares minCore 1.9.5 or later.
     */
    public function renderAdminHeader(string $pageTitle): void
    {
        \SEOPulse\Admin\AdminHeaderRoot::render($pageTitle);
    }

    /**
     * @return array<string, mixed>
     */
    private static function toRow(ModuleDefinition $d): array
    {
        return [
            'key'         => $d->key,
            'label'       => $d->label,
            'description' => $d->description,
            'icon'        => $d->icon,
            'className'   => $d->className,
            'pro'         => $d->pro,
            'default'     => $d->default,
            'requires'    => $d->requires,
            'namespace'   => $d->namespace,
        ];
    }
}
