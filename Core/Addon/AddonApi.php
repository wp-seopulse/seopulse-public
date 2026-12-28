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
    exit();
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
     * @param list<array<string, mixed>> $rows Module rows (key, label, description, icon, className, pro, default,
     *     requires, namespace).
     */
    public function registerModules(array $rows): void
    {
        foreach ($rows as $row) {
            $this->modules->registerDefinition(
                new ModuleDefinition(
                    key: (string) $row['key'],
                    label: (string) $row['label'],
                    description: (string) ($row['description'] ?? ''),
                    icon: (string) ($row['icon'] ?? ''),
                    className: (string) $row['className'],
                    pro: (bool) ($row['pro'] ?? false),
                    default: (bool) ($row['default'] ?? true),
                    requires: (array) ($row['requires'] ?? []),
                    namespace: isset($row['namespace']) ? (string) $row['namespace'] : null,
                ),
            );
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
    public function createRedirectIfMissing(
        string $source,
        string $target,
        int $type = 301,
        string $description = '',
    ): bool {
        if (!class_exists(\SEOPulse\Modules\Redirections\RedirectRepository::class)) {
            return false;
        }

        $repo = new \SEOPulse\Modules\Redirections\RedirectRepository();

        if (!$repo->tableExists() || !empty($repo->findBySource($source))) {
            return false;
        }

        return $repo->create([
            'source_url' => $source,
            'target_url' => $target,
            'redirect_type' => $type,
            'description' => $description,
        ]) !== false;
    }

    /**
     * 404 log figures over an optional window, for reports and dashboards.
     *
     * Filters (all optional): `since` / `until` (MySQL datetimes, site-local like the log), `status`
     * ('active', 'redirected', 'ignored'), `limit` (rows of `top`, 0 to 50, default 10).
     *
     * @param array{since?: string, until?: string, status?: string, limit?: int} $filters
     * @return array{hits: int, unique_urls: int, fixed: int, top: array<int, array{url: string, hits: int,
     *     referrer: string, last_hit: string}>}
     *                                                                                                                                            Zeroes
     * and
     * an
     * empty
     * list
     * when
     * the
     * 404
     * monitor
     * is
     * not
     * available.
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

        $where = ['1=1'];
        $params = [];
        if (!empty($filters['since'])) {
            $where[] = 'last_hit >= %s';
            $params[] = (string) $filters['since'];
        }
        if (!empty($filters['until'])) {
            $where[] = 'last_hit <= %s';
            $params[] = (string) $filters['until'];
        }
        if (!empty($filters['status'])) {
            $where[] = 'status = %s';
            $params[] = (string) $filters['status'];
        }
        $whereSql = implode(' AND ', $where);
        $limit = max(0, min(50, (int) ($filters['limit'] ?? 10)));

        // phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $table is prefixed, $whereSql is built from fixed fragments with placeholders.
        $sql = "SELECT COALESCE(SUM(hits), 0) AS hits, COUNT(*) AS unique_urls,
                       COALESCE(SUM(CASE WHEN status = 'redirected' OR redirect_id IS NOT NULL THEN 1 ELSE 0 END), 0) AS fixed
                FROM {$table} WHERE {$whereSql}";
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table names and fixed SQL fragments only; values go through prepare().
        $row = $wpdb->get_row($params ? $wpdb->prepare($sql, ...$params) : $sql, ARRAY_A);

        $top = [];
        if ($limit > 0) {
            $sqlTop = "SELECT url, hits, referrer, last_hit FROM {$table} WHERE {$whereSql} ORDER BY hits DESC LIMIT %d";
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table names and fixed SQL fragments only; values go through prepare().
            $top = $wpdb->get_results($wpdb->prepare($sqlTop, ...array_merge($params, [$limit])), ARRAY_A) ?: [];
        }
        // phpcs:enable

        return [
            'hits' => (int) ($row['hits'] ?? 0),
            'unique_urls' => (int) ($row['unique_urls'] ?? 0),
            'fixed' => (int) ($row['fixed'] ?? 0),
            'top' => array_map(
                static fn(array $r): array => [
                    'url' => (string) $r['url'],
                    'hits' => (int) $r['hits'],
                    'referrer' => (string) ($r['referrer'] ?? ''),
                    'last_hit' => (string) ($r['last_hit'] ?? ''),
                ],
                $top,
            ),
        ];
    }

    /**
     * Active redirects: count, total hits and the most used ones.
     *
     * @param int $limit Rows of `top` (0 to 50, default 10).
     * @return array{active: int, hits: int, top: array<int, array{source_url: string, target_url: string,
     *     redirect_type: int, hits: int}>}
     *                                                                                                                                      Zeroes
     * and
     * an
     * empty
     * list
     * when
     * the
     * redirect
     * manager
     * is
     * not
     * available.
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
            $wpdb->prepare(
                "SELECT COUNT(*) AS active, COALESCE(SUM(hits), 0) AS hits FROM {$table} WHERE status = %s",
                'active',
            ),
            ARRAY_A,
        );
        $top =
            $limit > 0
                ? ($wpdb->get_results(
                    $wpdb->prepare(
                        "SELECT source_url, target_url, redirect_type, hits FROM {$table} WHERE status = %s ORDER BY hits DESC LIMIT %d",
                        'active',
                        $limit,
                    ),
                    ARRAY_A,
                ) ?:
                [])
                : [];
        // phpcs:enable

        return [
            'active' => (int) ($row['active'] ?? 0),
            'hits' => (int) ($row['hits'] ?? 0),
            'top' => array_map(
                static fn(array $r): array => [
                    'source_url' => (string) $r['source_url'],
                    'target_url' => (string) $r['target_url'],
                    'redirect_type' => (int) $r['redirect_type'],
                    'hits' => (int) $r['hits'],
                ],
                $top,
            ),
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
     * Shows a snackbar to the current admin user on the next SEOPulse admin screen.
     *
     * Options (all optional, anything else is ignored): `duration` (ms), `priority`
     * (low|normal|high|critical), `dedupeKey` (a notification with the same key is shown once) and
     * `actions` (list of ['label' => string, 'url' => string]). The message is plain text.
     *
     * @param string                                                                                     $type
     *     success, error, warning or info (anything else is shown as info).
     * @param array{duration?: int, priority?: string, dedupeKey?: string, actions?: list<array{label: string, url:
     *     string}>} $options
     * @since 2.2.0 Added to contract v1: an add-on that calls it checks method_exists() first or declares minCore
     *     2.2.0 or later.
     */
    public function notify(string $type, string $message, array $options = []): void
    {
        $allowed = array_intersect_key($options, array_flip(['duration', 'priority', 'dedupeKey', 'actions']));

        \SEOPulse\Admin\Notifications\AdminNotification::add($type, $message, $allowed);
    }

    /**
     * Whether the visitor of the current request accepted a category of the consent banner.
     *
     * An add-on that measures from the server calls it instead of reading the consent cookie. It answers
     * false without a recorded choice, so call it only when the banner is enabled.
     *
     * @param string $category `essential`, `statistics`, `marketing` or `preferences`.
     * @since 2.2.0 Added to contract v1: an add-on that calls it checks method_exists() first.
     */
    public function hasConsent(string $category): bool
    {
        return (new \SEOPulse\Modules\Analytics\ConsentManager())->hasConsent($category);
    }

    /**
     * Whether the current user may use SEOPulse in the editor, as set in Tools > Preferences (role by role).
     *
     * An add-on that adds its own editor sidebar or box calls it to honour the same setting.
     *
     * @param string $feature `metabox` (the SEO box and sidebar) or `analysis` (the content analysis). Anything
     *     else answers false.
     * @since 2.2.0 Added to contract v1: an add-on that calls it checks method_exists() first or declares minCore
     *     2.2.0 or later.
     */
    public function canUseEditor(string $feature = 'metabox'): bool
    {
        return \SEOPulse\Core\Security\EditorAccess::can($feature);
    }

    /**
     * What the Core already prints as structured data for the current request, so an add-on
     * does not print the same node twice.
     *
     * Keys: `other_seo_plugin` (bool, Yoast, Rank Math, AIOSEO, SEOPress or TSF prints the
     * page schema), `seo_plugin` (array{slug, name}|null, which one while it makes SEOPulse step aside; null when
     * SEOPulse takes over from it; a brand name, not translated), `breadcrumbs` (bool, the Core prints a
     * BreadcrumbList), `page_type`
     * (string|null, the first type configured in the editor panel of the current post), `page_types`
     * (list of every type configured there) and `organization` (array{'@id': string}|null, reference to
     * the Organization node of the page).
     *
     * @return array{other_seo_plugin: bool, seo_plugin: array{slug: string, name: string}|null, breadcrumbs: bool,
     *     page_type: string|null, page_types: list<string>, organization: array{'@id': string}|null}
     * @since 2.2.0 Added to contract v1: an add-on that calls it checks method_exists() first or declares minCore
     *     2.2.0 or later.
     */
    public function schemaState(): array
    {
        $global = get_option('seopulse_meta_seo_global', []);

        return [
            'other_seo_plugin' => (bool) \SEOPulse\Modules\MetaSeo\Engine\Providers\SchemaInjector::has_existing_schema(),
            // Which one (slug and brand name), so that an add-on can tell the person why nothing is printed.
            'seo_plugin' => \SEOPulse\Modules\MetaSeo\Engine\Providers\SchemaInjector::has_existing_schema()
                ? \SEOPulse\Modules\MetaSeo\Engine\Providers\SchemaInjector::detected_plugin()
                : null,
            'breadcrumbs' => is_array($global) && !empty($global['breadcrumbs_enabled']),
            'page_type' => \SEOPulse\Modules\MetaSeo\Engine\Providers\SchemaCatalog::current_type(),
            'page_types' => \SEOPulse\Modules\MetaSeo\Engine\Providers\SchemaCatalog::current_types(),
            'organization' => \SEOPulse\Modules\MetaSeo\Engine\Providers\OrgSchemaProvider::reference(),
            // Every node of the page goes into one @graph: add-ons hand theirs over with the filter
            // seopulse_schema_graph_nodes instead of printing a script of their own.
            'graph' => true,
        ];
    }

    /**
     * Schema types the Core can store for a post (the types of its editor panel).
     *
     * @return list<string>
     * @since 2.2.0 Added to contract v1: an add-on that calls it checks method_exists() first or declares minCore
     *     2.2.0 or later.
     */
    public function schemaTypes(): array
    {
        return array_keys(\SEOPulse\Modules\MetaSeo\Engine\Providers\SchemaCatalog::definitions());
    }

    /**
     * Stores a schema of a post in the Core's editor panel, as if it was added there.
     *
     * The data is sanitised by the Core against the field definitions of the type (keys are the Core's own
     * field keys, see `SchemaCatalog::definitions()`). A post holds a list of schemas: the schema is added to
     * it, and when the post already has one of the same type it is kept unless `$overwrite` is true. Nothing
     * is stored when the type is unknown, the post does not exist, the post already holds the most schemas it
     * can, or the current user may not edit it.
     *
     * @param array<string, mixed> $data
     * @return bool True when the schema was stored.
     * @since 2.2.0 Added to contract v1: an add-on that calls it checks method_exists() first or declares minCore
     *     2.2.0 or later.
     */
    public function saveSchema(int $post_id, string $type, array $data, bool $overwrite = false): bool
    {
        if ($post_id <= 0 || !get_post($post_id) || !current_user_can('edit_post', $post_id)) {
            return false;
        }

        return \SEOPulse\Modules\MetaSeo\Engine\Providers\SchemaCatalog::add($post_id, $type, $data, $overwrite);
    }

    /**
     * The JSON-LD node the Core would print for a schema of a post, without storing anything.
     *
     * The data is cleaned against the field definitions of the type first, exactly like saveSchema() does, then
     * built by the same code that prints the page (variables resolved, types added by add-ons included). It is the
     * way for an add-on to judge a schema before it is stored, whoever builds the type.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed> The node, with its `@context`. Empty when the type is unknown, the post does not
     *                              exist, the current user may not edit it, or mandatory data is missing.
     * @since 2.2.0 Added to contract v1: an add-on that calls it checks method_exists() first or declares minCore
     *     2.2.0 or later.
     */
    public function schemaNode(int $post_id, string $type, array $data): array
    {
        $post = $post_id > 0 ? get_post($post_id) : null;

        if (!($post instanceof \WP_Post) || !current_user_can('edit_post', $post_id)) {
            return [];
        }

        if (!\SEOPulse\Modules\MetaSeo\Engine\Providers\SchemaCatalog::has_type($type)) {
            return [];
        }

        $clean = \SEOPulse\Modules\MetaSeo\Engine\Providers\SchemaCatalog::sanitize($type, $data);

        return (new \SEOPulse\Modules\MetaSeo\Engine\Providers\AdvancedSchemaProvider())->build_for(
            $post,
            $type,
            $clean,
        );
    }

    /**
     * The schemas of a post's editor panel, in print order.
     *
     * @return list<array{type: string, data: array<string, mixed>}> Empty when the post has none or does not exist.
     * @since 2.2.0 Added to contract v1: an add-on that calls it checks method_exists() first or declares minCore
     *     2.2.0 or later.
     */
    public function postSchemas(int $post_id): array
    {
        if ($post_id <= 0 || !get_post($post_id)) {
            return [];
        }

        return \SEOPulse\Modules\MetaSeo\Engine\Providers\SchemaCatalog::all($post_id);
    }

    /**
     * Replaces all the schemas of a post's editor panel.
     *
     * Every entry is sanitised against the field definitions of its type; unknown types are dropped and the list
     * is capped (SchemaCatalog::MAX_SCHEMAS). An empty list clears the panel. Needs the capability to edit the post.
     *
     * @param list<array{type: string, data: array<string, mixed>}> $schemas
     * @return bool True when the list was stored.
     * @since 2.2.0 Added to contract v1: an add-on that calls it checks method_exists() first or declares minCore
     *     2.2.0 or later.
     */
    public function setPostSchemas(int $post_id, array $schemas): bool
    {
        if ($post_id <= 0 || !get_post($post_id) || !current_user_can('edit_post', $post_id)) {
            return false;
        }

        \SEOPulse\Modules\MetaSeo\Engine\Providers\SchemaCatalog::save_all($post_id, $schemas);

        return true;
    }

    /**
     * Stores the site's Local SEO details (the LocalBusiness node of the Local SEO screen).
     *
     * `$data` takes the keys of the Local SEO screen (`type`, `name`, `telephone`, `priceRange`, `url`, `email`,
     * `logo`, `description`, `address`, `geo`, `sameAs`, `openingHours`, `hasMap`, …); the Core sanitises it with the
     * same rules as the screen. Existing settings are kept unless `$overwrite` is true. Nothing is stored when the
     * current user may not manage options or when nothing usable remains after sanitising.
     *
     * @param array<string, mixed> $data
     * @return bool True when the settings were stored.
     * @since 2.2.0 Added to contract v1: an add-on that calls it checks method_exists() first or declares minCore
     *     2.2.0 or later.
     */
    public function saveLocalBusiness(array $data, bool $overwrite = false): bool
    {
        if (!current_user_can('manage_options')) {
            return false;
        }

        $current = get_option(\SEOPulse\Core\Constants\Options::LOCAL_SEO, []);

        if (!$overwrite && is_array($current) && $current !== []) {
            return false;
        }

        $clean = \SEOPulse\Modules\LocalSeo\LocalSeoValidator::sanitize_settings($data);

        // `@context` and `@type` are always present: something else is needed for the settings to mean anything.
        if (count($clean) <= 2) {
            return false;
        }

        update_option(\SEOPulse\Core\Constants\Options::LOCAL_SEO, $clean);

        /** This action is documented in Api/LocalSeoController.php */
        do_action('seopulse_local_seo_updated', $clean);

        return true;
    }

    /**
     * Resolves the variables of a template (`%%post.title%%`, `%%acf.field%%`, `%%custom_field.key%%`, …) for a post,
     * with the same engine as the titles and descriptions.
     *
     * The result is plain text: tags are stripped, whitespace is collapsed and an unknown or empty variable gives an
     * empty string. A post that visitors cannot see (draft, private, password-protected) resolves as no post unless the
     * current user may read it. The author e-mail and protected meta (keys starting with an underscore) are never
     * resolved, since the text ends up on the public page. Nothing is cached, so a changed custom field shows at once.
     *
     * @param string $template Text with `%%namespace.name%%` variables.
     * @param int    $post_id  Post the variables read from (0 for site-wide variables only).
     */
    public function resolveVariables(string $template, int $post_id = 0): string
    {
        if ($template === '' || !str_contains($template, '%%')) {
            return $template;
        }

        // An explicit post only: a post id of 0 would make WordPress hand back the post of the current request.
        $context = \SEOPulse\Modules\MetaSeo\Engine\ContextBag::fromArray(
            $post_id > 0 ? ['type' => 'singular', 'post_id' => $post_id] : ['type' => 'home'],
        );

        // The text is printed on the public page by an add-on: private data (author e-mail, protected meta) stays out.
        $context = $context->withExtra('public_output', true);

        return \SEOPulse\Modules\MetaSeo\Engine\MetaEngine::shared()->resolve($template, $context, 'raw', false);
    }

    /**
     * The variables `resolveVariables()` understands, for an add-on's picker.
     *
     * @return list<array{syntax: string, description: string, example: string, group: string, dynamic: bool}>
     */
    public function variables(): array
    {
        $rows = [];

        foreach (\SEOPulse\Modules\MetaSeo\Engine\MetaEngine::shared()->getAvailableVariables() as $definition) {
            $row = $definition->toArray();
            $rows[] = [
                'syntax' => (string) $row['syntax'],
                'description' => (string) $row['description'],
                'example' => (string) $row['example'],
                'group' => (string) $row['group'],
                'dynamic' => (bool) $row['dynamic'],
            ];
        }

        return $rows;
    }

    /**
     * @return array<string, mixed>
     */
    private static function toRow(ModuleDefinition $d): array
    {
        return [
            'key' => $d->key,
            'label' => $d->label,
            'description' => $d->description,
            'icon' => $d->icon,
            'className' => $d->className,
            'pro' => $d->pro,
            'default' => $d->default,
            'requires' => $d->requires,
            'namespace' => $d->namespace,
        ];
    }
}
