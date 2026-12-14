<?php

/**
 * Kernel SEOPulse — Central plugin bootstrap
 *
 * Manages class auto-discovery, container building,
 * module discovery, and hook dispatching by interface.
 *
 * Module boot is delegated to ModuleManager
 *
 * @package SEOPulse\Core
 * @since 1.0.0
 */

declare(strict_types=1);

namespace SEOPulse\Core;

if (!defined('ABSPATH')) {
    exit;
}

use SEOPulse\Core\Container\Container;
use SEOPulse\Core\Contracts\ActivationHook;
use SEOPulse\Core\Contracts\DeactivationHook;
use SEOPulse\Core\Contracts\ExecuteHooks;
use SEOPulse\Core\Contracts\ExecuteHooksAdmin;
use SEOPulse\Core\Contracts\ExecuteHooksFrontend;
use SEOPulse\Core\Module\ModuleDiscovery;
use SEOPulse\Core\Module\ModuleManager;

/**
 * Kernel class (abstract, static)
 */
abstract class Kernel
{
    /**
     * Container instance
     *
     * @var Container|null
     */
    private static ?Container $container = null;

    /**
     * Option holding the compiled classmap (list of [type, FQCN] pairs).
     */
    private const CLASSMAP_OPTION = 'seopulse_classmap';

    /**
     * Registrations recorded while scanning, persisted as the classmap.
     *
     * @var list<array{0: string, 1: string}>
     */
    private static array $scanned = [];

    /**
     * Set when a class could not be loaded during a scan: an incomplete classmap must not be persisted.
     */
    private static bool $scanFailed = false;

    /**
     * Plugin configuration data
     *
     * @var array{file: string, slug: string, main_file: string, root: string}
     */
    private static array $data = [
        'file'      => '',
        'slug'      => '',
        'main_file' => '',
        'root'      => '',
    ];

    /**
     * Retrieves the container (creates a default instance if needed)
     *
     * @return Container
     */
    public static function getContainer(): Container
    {
        if (self::$container === null) {
            self::$container = new Container();
        }

        return self::$container;
    }

    // ---------------------------------------------------------------
    // Container building
    // ---------------------------------------------------------------

    /**
     * Builds the container by scanning class directories.
     *
     * Registers ALL classes (services + actions) in the container.
     * Module entry points are later booted by ModuleManager instead
     * of the container dispatch loop.
     *
     * @return void
     */
    public static function buildContainer(): void
    {
        // Registered first so that failures met while scanning can be logged
        self::getContainer()->setService(Logger::class);

        $classmap = self::loadClassmap();

        if ($classmap !== null) {
            foreach ($classmap as [$type, $className]) {
                self::register($type, $className);
            }
        } else {
            self::$scanned    = [];
            self::$scanFailed = false;
            self::scanContainer();

            // A scan that met an error is incomplete: persisting it would hide classes until the next flush.
            if (!self::$scanFailed) {
                self::saveClassmap(self::$scanned);
            }
        }

        // Register WP-CLI commands when running in CLI context
        if (defined('WP_CLI') && \WP_CLI) {
            self::registerCliCommands();
        }
    }

    /**
     * Reads the compiled classmap; null forces a filesystem scan.
     *
     * Bypassed in debug mode so new classes are picked up without a version bump.
     *
     * @return list<array{0: string, 1: string}>|null
     */
    private static function loadClassmap(): ?array
    {
        if ((defined('WP_DEBUG') && WP_DEBUG) || (defined('SEOPULSE_DISABLE_CLASSMAP') && SEOPULSE_DISABLE_CLASSMAP)) {
            return null;
        }

        $stored = get_option(self::CLASSMAP_OPTION);

        if (!is_array($stored) || ($stored['version'] ?? null) !== SEOPULSE_VERSION || !is_array($stored['classes'] ?? null)) {
            return null;
        }

        $classes = [];

        foreach ($stored['classes'] as $entry) {
            if (
                !is_array($entry)
                || !isset($entry[0], $entry[1])
                || !in_array($entry[0], ['services', 'actions'], true)
                || !is_string($entry[1])
                || !str_starts_with($entry[1], '\\SEOPulse\\')
            ) {
                return null;
            }

            $classes[] = [$entry[0], $entry[1]];
        }

        return $classes === [] ? null : $classes;
    }

    /**
     * Persists the classmap (autoloaded: a few KB, avoids a dedicated query).
     *
     * @param list<array{0: string, 1: string}> $classes
     * @return void
     */
    private static function saveClassmap(array $classes): void
    {
        if ($classes === [] || (defined('WP_DEBUG') && WP_DEBUG)) {
            return;
        }

        update_option(self::CLASSMAP_OPTION, ['version' => SEOPULSE_VERSION, 'classes' => $classes], true);
    }

    /**
     * Drops the compiled classmap so the next boot rescans the filesystem.
     *
     * @return void
     */
    public static function flushClassmap(): void
    {
        delete_option(self::CLASSMAP_OPTION);
    }

    /**
     * Registers a class in the container.
     *
     * @param string $type 'services' or 'actions'
     * @param string $className Fully qualified class name
     * @return void
     */
    private static function register(string $type, string $className): void
    {
        match ($type) {
            'services' => self::getContainer()->setService($className),
            'actions'  => self::getContainer()->setAction($className),
            default    => null,
        };
    }

    /**
     * Scans class directories (reflection-based; slow path).
     *
     * @return void
     */
    private static function scanContainer(): void
    {
        $root = rtrim(self::$data['root'], '/\\');

        // Register services (business logic / data access)
        self::buildClasses($root . '/Services', 'services', 'Services\\');
        self::buildClasses($root . '/Services/Options', 'services', 'Services\\Options\\');
        self::buildClasses($root . '/Services/Indexing', 'services', 'Services\\Indexing\\');

        // Register core actions (Assets, Installer)
        self::buildClasses($root . '/Core', 'actions', 'Core\\');

        // Register Meta Engine services (variable engine)
        self::buildClasses($root . '/Modules/MetaSeo/Engine', 'services', 'Modules\\MetaSeo\\Engine\\');
        self::buildClasses($root . '/Modules/MetaSeo/Engine/Providers', 'services', 'Modules\\MetaSeo\\Engine\\Providers\\');

        // Register actions (hook controllers) — includes module sub-classes
        self::buildClasses($root . '/Modules/MetaSeo', 'actions', 'Modules\\MetaSeo\\');
        self::buildClasses($root . '/Modules/MetaSeo/Archives', 'actions', 'Modules\\MetaSeo\\Archives\\');
        self::buildClasses($root . '/Modules/MetaSeo/Headless', 'actions', 'Modules\\MetaSeo\\Headless\\');
        self::buildClasses($root . '/Modules/Redirections', 'actions', 'Modules\\Redirections\\');
        self::buildClasses($root . '/Modules/Sitemap', 'actions', 'Modules\\Sitemap\\');
        self::buildClasses($root . '/Modules/Content', 'actions', 'Modules\\Content\\');
        self::buildClasses($root . '/Modules/Analytics', 'actions', 'Modules\\Analytics\\');
        self::buildClasses($root . '/Modules/Indexing', 'actions', 'Modules\\Indexing\\');
        self::buildClasses($root . '/Modules/LocalSeo', 'actions', 'Modules\\LocalSeo\\');
        self::buildClasses($root . '/Modules/I18n', 'actions', 'Modules\\I18n\\');
        self::buildClasses($root . '/Modules/Monitor404', 'actions', 'Modules\\Monitor404\\');
        self::buildClasses($root . '/Modules/PageBuilders', 'actions', 'Modules\\PageBuilders\\');
        self::buildClasses($root . '/Modules/PageBuilders/Elementor', 'actions', 'Modules\\PageBuilders\\Elementor\\');
        //self::buildClasses($root . '/Modules/PageBuilders/Divi', 'actions', 'Modules\\PageBuilders\\Divi\\');
        self::buildClasses($root . '/Modules/PageBuilders/LiveComposer', 'actions', 'Modules\\PageBuilders\\LiveComposer\\');
        self::buildClasses($root . '/Modules/PageBuilders/Kubio', 'actions', 'Modules\\PageBuilders\\Kubio\\');
        self::buildClasses($root . '/Modules/PageBuilders/Bricks', 'actions', 'Modules\\PageBuilders\\Bricks\\');
        self::buildClasses($root . '/Admin', 'actions', 'Admin\\');
        self::buildClasses($root . '/Admin/Settings', 'actions', 'Admin\\Settings\\');
        self::buildClasses($root . '/Admin/Notifications', 'actions', 'Admin\\Notifications\\');
        self::buildClasses($root . '/Admin/Columns', 'actions', 'Admin\\Columns\\');
        self::buildClasses($root . '/Admin/MetaBox', 'actions', 'Admin\\MetaBox\\');
        self::buildClasses($root . '/Admin/Images', 'actions', 'Admin\\Images\\');
        self::buildClasses($root . '/Admin/DashboardWidgets', 'actions', 'Admin\\DashboardWidgets\\');
        self::buildClasses($root . '/Api', 'actions', 'Api\\');
        self::buildClasses($root . '/Api/MetaSeo', 'actions', 'Api\\MetaSeo\\');
        self::buildClasses($root . '/Api/Content', 'actions', 'Api\\Content\\');
        self::buildClasses($root . '/Api/Images', 'actions', 'Api\\Images\\');
        self::buildClasses($root . '/Api/PageBuilders', 'actions', 'Api\\PageBuilders\\');
    }

    /**
     * Registers WP-CLI commands under the `wp seopulse` namespace
     *
     * @return void
     */
    private static function registerCliCommands(): void
    {
        $commands = [
            'seopulse analyze'   => CLI\AnalyzeCommand::class,
            'seopulse dashboard' => CLI\DashboardCommand::class,
            'seopulse migrate'   => CLI\MigrateCommand::class,
            'seopulse export'    => CLI\ExportCommand::class,
            'seopulse import'    => CLI\ImportCommand::class,
            'seopulse images'    => CLI\ImagesCommand::class,
        ];

        foreach ($commands as $name => $class) {
            if (class_exists($class)) {
                \WP_CLI::add_command($name, $class);
            }
        }
    }

    /**
     * Recursively scans a directory and registers found classes
     *
     * @param string $path Absolute directory path
     * @param string $type Registration type: 'services' or 'actions'
     * @param string $namespace Relative namespace (e.g.: 'Services\\')
     * @return void
     */
    public static function buildClasses(string $path, string $type, string $namespace = ''): void
    {
        if (!is_dir($path)) {
            return;
        }

        $files = scandir($path);

        if ($files === false) {
            self::$scanFailed = true;
            self::reportThrowable('Class scan failed', new \RuntimeException('Directory is not readable'), ['namespace' => $namespace]);

            return;
        }

        foreach (array_diff($files, ['..', '.']) as $filename) {
            $fullPath = $path . '/' . $filename;

            // Ignore subdirectories to avoid duplicates
            // (subdirectories are registered explicitly in buildContainer)
            if (is_dir($fullPath)) {
                continue;
            }

            $pathInfo = pathinfo($filename);
            if (!isset($pathInfo['extension']) || $pathInfo['extension'] !== 'php') {
                continue;
            }

            $className = '\\SEOPulse\\' . $namespace . str_replace('.php', '', $filename);

            // One broken class must not hide the other classes of the directory
            try {
                // Check that the class exists and is instantiable
                if (!class_exists($className)) {
                    continue;
                }

                $reflection = new \ReflectionClass($className);
                if ($reflection->isAbstract() || $reflection->isInterface()) {
                    continue;
                }

                self::register($type, $className);
                self::$scanned[] = [$type, $className];
            } catch (\Throwable $e) {
                self::$scanFailed = true;
                self::reportThrowable('Class scan failed', $e, ['class' => $className]);
            }
        }
    }

    // ---------------------------------------------------------------
    // Error reporting
    // ---------------------------------------------------------------

    /**
     * Records a failure that the bootstrap deliberately survives (the plugin keeps running).
     *
     * Written to the SEOPulse log at the error level; when the logger is not available the
     * failure goes to the PHP error log in debug mode only. Logging never throws, and an
     * identical failure is written once per request.
     *
     * @internal Used by the Kernel and the ModuleManager.
     *
     * @param string $message Short description of what failed.
     * @param \Throwable $e The caught error.
     * @param array<string, mixed> $context Extra data (class, module, ...).
     * @return void
     */
    public static function reportThrowable(string $message, \Throwable $e, array $context = []): void
    {
        static $seen = [];

        $key = $message . '|' . wp_json_encode($context) . '|' . $e->getMessage();
        if (isset($seen[ $key ])) {
            return;
        }
        $seen[ $key ] = true;

        $context['error'] = $e->getMessage();
        $context['where'] = basename($e->getFile()) . ':' . $e->getLine();

        try {
            $logger = self::getContainer()->getServiceByName(Logger::NAME_SERVICE);

            if ($logger instanceof Logger) {
                $logger->error($message, $context);

                return;
            }
        } catch (\Throwable $loggerFailure) {
            // The logger itself is failing: fall back to the PHP error log below
            unset($loggerFailure);
        }

        if (defined('WP_DEBUG') && WP_DEBUG) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
            error_log('[SEOPulse] ' . $message . ': ' . wp_json_encode($context));
        }
    }

    // ---------------------------------------------------------------
    // Module discovery
    // ---------------------------------------------------------------

    /**
     * Auto-discovers modules via #[AsModule] attributes.
     *
     * @return void
     */
    private static function discoverModules(): void
    {
        $root      = rtrim(self::$data['root'], '/\\');
        $discovery = new ModuleDiscovery();

        $definitions = $discovery->discover(
            [
                $root . '/Modules' => 'SEOPulse\\Modules',
            ],
        );

        ModuleManager::instance()->registerDefinitions($definitions);
    }

    /**
     * Registers namespace-to-module mappings for non-module classes.
     *
     * Admin pages, API controllers, and always-loaded classes that live
     * outside their module's namespace need explicit gating rules.
     *
     * @return void
     */
    private static function registerNamespaceMappings(): void
    {
        ModuleManager::instance()->registerNamespaceMappings(
            [
                // Always-loaded features (specific overrides before namespace wildcards)
                'Modules\\Content\\FreezeModifiedDate'     => null,
                // The keyword index must follow every keyword change, even when the analysis module is off
                'Modules\\Content\\KeywordIndex'            => null,
                // The internal link candidates cache must follow every content change
                'Modules\\Content\\LinkCandidateCache'      => null,
                // Admin settings pages — always loaded so menus stay visible
                'Admin\\Settings\\MetaSeoSettings'         => null,
                'Admin\\Settings\\RedirectionsSettings'    => null,
                'Admin\\Settings\\SitemapSettings'         => null,
                'Admin\\Settings\\AnalyticsSettings'       => null,
                'Admin\\Settings\\LocalSeoSettings'         => null,
                // Images page: always loaded so the menu stays visible (the page shows the module notice)
                'Admin\\Images\\ImagesPage'                => null,
                'Admin\\Images\\MediaLibraryAlt'          => 'images',
                'Admin\\Images\\MediaOptions'              => 'images',
                'Admin\\Monitor404Page'                    => null,
                // Admin components scoped to their module
                'Admin\\MetaBox\\MetaBoxAnalysis'          => 'content_analysis',
                'Admin\\IndexingHooks'                    => 'indexing',
                // Associated API controllers
                'Api\\MetaSeo\\MetaSeoController'          => 'meta_seo',
                'Api\\MetaSeo\\MetaEngineController'       => 'meta_seo',
                'Api\\MetaSeo\\ArchiveSettingsController'  => 'meta_seo',
                'Api\\MetaSeo\\TaxonomySettingsController' => 'meta_seo',
                'Api\\MetaSeo\\FAQController'              => 'meta_seo',
                'Api\\MetaSeo\\HeadController'             => 'meta_seo',
                'Api\\MetaSeo\\SchemaController'           => 'meta_seo',
                'Api\\PageBuilders\\PageBuildersController' => 'page_builders',
                'Api\\RedirectionsController'              => 'redirections',
                'Api\\SitemapController'                   => 'sitemap',
                'Api\\Content\\AnalysisController'         => 'content_analysis',
                'Api\\Content\\RecommendationsController'  => 'content_analysis',
                'Api\\Content\\KeywordUsageController'      => 'content_analysis',
                'Api\\AnalyticsController'                 => 'analytics',
                'Api\\Images\\ImageAltController'          => 'images',
                'Api\\Images\\ImageDiagnosticController'   => 'images',
                'Api\\Images\\ImageSettingsController'     => 'images',
                'Api\\Monitor404Controller'                => 'monitor_404',
                // Core API controllers — always loaded
                'Api\\DashboardWidgetController'           => null,
                'Api\\DashboardController'                 => null,
                'Api\\IndexingController'                  => null,
                'Api\\LogController'                       => null,
                'Api\\MigrationController'                 => null,
                'Api\\ModulesController'                   => null,
                'Api\\NotificationsController'             => null,
                'Api\\SetupWizardController'               => null,
                'Api\\ToolsController'                     => null,
                // Module-specific API controller (was unmapped)
                'Api\\LocalSeoController'                  => 'local_seo',
            ],
        );
    }

    // ---------------------------------------------------------------
    // Lifecycle hooks
    // ---------------------------------------------------------------

    /**
     * Main entry point — initializes and starts the plugin
     *
     * @param array{file: string, slug: string, main_file: string, root: string} $data
     * @return void
     */
    public static function execute(array $data): void
    {
        self::$data = array_merge(self::$data, $data);

        // Phase 1: Build the container (class auto-discovery)
        self::buildContainer();

        // Phase 2: Discover modules via #[AsModule] attributes
        self::discoverModules();

        // Phase 3: Register namespace mappings for Admin/Api routing
        self::registerNamespaceMappings();

        // ADM-01: SEOPulse capabilities (administrators hold them all, other roles via the role manager).
        Security\Capabilities::register();

        // REST requests of the editor replayed through admin-ajax when /wp-json/ is blocked.
        Rest\AjaxFallback::register();

        /**
         * Fires after the core container and module registry are built.
         *
         * Allows add-on plugins to register their own modules and services.
         *
         * @since 1.0.0
         * @param Container $container The DI container instance.
         * @param ModuleManager $moduleManager The module manager instance.
         */
        do_action('seopulse_container_built', self::getContainer(), ModuleManager::instance());

        /**
         * Add-on contract v1: add-ons declare themselves here (see Core/Addon/AddonRegistry).
         *
         * Add-ons loaded after this point register straight away with AddonRegistry::instance().
         *
         * @since 1.9.5
         * @param Addon\AddonRegistry $registry The add-on registry.
         */
        do_action('seopulse_register_addons', Addon\AddonRegistry::instance());

        // Phase 4: Hook into WordPress lifecycle
        add_action('plugins_loaded', [self::class, 'onPluginsLoaded'], 20);

        // Register activation/deactivation hooks
        register_activation_hook($data['file'], [self::class, 'onActivation']);
        register_deactivation_hook($data['file'], [self::class, 'onDeactivation']);
    }

    /**
     * plugins_loaded: Boot all enabled modules and dispatch non-module actions.
     *
     * @return void
     */
    public static function onPluginsLoaded(): void
    {
        // Boot modules via ModuleManager
        ModuleManager::instance()->boot();

        // Dispatch non-module container actions (admin pages, API controllers, etc.)
        self::dispatchNonModuleActions();
    }

    /**
     * Tells whether a class implements at least one of the given interfaces, without instantiating it.
     *
     * @param string $className Class FQCN
     * @param list<string> $interfaces Interface names
     * @return bool
     */
    public static function implementsAny(string $className, array $interfaces): bool
    {
        foreach ($interfaces as $interface) {
            if (is_a($className, $interface, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Dispatches hooks for non-module action classes.
     *
     * Skips module entry points (already booted by ModuleManager)
     * and gates remaining classes via ModuleManager::shouldLoadClass().
     *
     * @return void
     */
    private static function dispatchNonModuleActions(): void
    {
        // Collect module entry point FQCNs to skip
        $moduleClasses = [];
        foreach (ModuleManager::instance()->getDefinitions() as $def) {
            $moduleClasses[] = ltrim($def->className, '\\');
        }

        foreach (self::getContainer()->getActions() as $key => $className) {
            try {
                if (is_object($className)) {
                    $instance = $className;
                    $fqcn     = get_class($instance);
                } elseif (is_string($className) && class_exists($className)) {
                    $fqcn = $className;
                } else {
                    continue;
                }

                $normalizedFqcn = ltrim($fqcn, '\\');

                // Skip module entry points (already dispatched by ModuleManager)
                if (in_array($normalizedFqcn, $moduleClasses, true)) {
                    continue;
                }

                // Filter by module namespace mapping
                if (!ModuleManager::instance()->shouldLoadClass($fqcn)) {
                    continue;
                }

                if (!is_object($className)) {
                    // Only classes that declare hooks are built: value objects, helpers and
                    // singletons found by the directory scan must never be instantiated here.
                    if (!self::implementsAny($className, [ExecuteHooks::class, ExecuteHooksAdmin::class, ExecuteHooksFrontend::class])) {
                        continue;
                    }

                    $instance = new $className();
                }

                // Dispatch by interface type
                if ($instance instanceof ExecuteHooksAdmin) {
                    if (is_admin()) {
                        $instance->hooks();
                    }
                } elseif ($instance instanceof ExecuteHooksFrontend) {
                    if (!is_admin()) {
                        $instance->hooks();
                    }
                } elseif ($instance instanceof ExecuteHooks) {
                    $instance->hooks();
                }
            } catch (\Throwable $e) {
                // One failing class must not stop the others: record it and carry on
                self::reportThrowable(
                    'Action dispatch failed',
                    $e,
                    ['class' => is_object($className) ? get_class($className) : (is_string($className) ? $className : '')],
                );
            }
        }
    }

    /**
     * Plugin activation hook.
     *
     * @return void
     */
    public static function onActivation(): void
    {
        self::flushClassmap();

        foreach (self::getContainer()->getActions() as $className) {
            try {
                if (!is_string($className) || !class_exists($className) || !self::implementsAny($className, [ActivationHook::class])) {
                    continue;
                }
                $instance = new $className();
                if ($instance instanceof ActivationHook) {
                    $instance->activate();
                }
            } catch (\Throwable $e) {
                self::reportThrowable('Activation hook failed', $e, ['class' => is_string($className) ? $className : '']);
            }
        }
    }

    /**
     * Plugin deactivation hook.
     *
     * @return void
     */
    public static function onDeactivation(): void
    {
        foreach (self::getContainer()->getActions() as $className) {
            try {
                if (!is_string($className) || !class_exists($className) || !self::implementsAny($className, [DeactivationHook::class])) {
                    continue;
                }
                $instance = new $className();
                if ($instance instanceof DeactivationHook) {
                    $instance->deactivate();
                }
            } catch (\Throwable $e) {
                self::reportThrowable('Deactivation hook failed', $e, ['class' => is_string($className) ? $className : '']);
            }
        }
    }

    // ---------------------------------------------------------------
    // Backward compatibility — delegates to ModuleManager
    // ---------------------------------------------------------------

    /**
     * Checks if a module is enabled.
     *
     * @deprecated 1.5.0 Use ModuleManager::instance()->isModuleEnabled() instead.
     * @param string $moduleKey Module key
     * @return bool
     */
    public static function isModuleEnabled(string $moduleKey): bool
    {
        return ModuleManager::instance()->isModuleEnabled($moduleKey);
    }

    /**
     * Checks if a class should be loaded based on module state.
     *
     * @deprecated 1.5.0 Use ModuleManager::instance()->shouldLoadClass() instead.
     * @param string $className Class FQCN
     * @return bool
     */
    public static function shouldLoadClass(string $className): bool
    {
        return ModuleManager::instance()->shouldLoadClass($className);
    }

    /**
     * Returns the definition of all togglable modules.
     *
     * @deprecated 1.5.0 Use ModuleManager::instance()->getDefinitionsForUI() instead.
     * @return array<string, array{label: string, description: string, icon: string, pro: bool}>
     */
    public static function getModulesDefinition(): array
    {
        /**
         * Filters the module definitions.
         *
         * @since 1.0.0
         * @param array<string, array{label: string, description: string, icon: string, pro: bool}> $modules
         */
        return apply_filters('seopulse_modules_definition', ModuleManager::instance()->getDefinitionsForUI());
    }

    /**
     * Registers additional class-to-module mappings.
     *
     * @deprecated 1.5.0 Use ModuleManager::instance()->registerNamespaceMappings() instead.
     * @param array<string, string|null> $mappings
     * @return void
     */
    public static function registerModuleMappings(array $mappings): void
    {
        ModuleManager::instance()->registerNamespaceMappings($mappings);
    }
}
