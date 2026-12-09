<?php

/**
 * Main plugin class for SEOPulse
 *
 * Manages initialization, module loading and general coordination
 *
 * @package SEOPulse\Core
 * @since 1.0.0
 */

declare(strict_types=1);

namespace SEOPulse\Core;

use SEOPulse\Core\Module\ModuleManager;
use SEOPulse\Services\CacheManager;

/**
 * Main class - Singleton Pattern
 */
final class Plugin
{
    /**
     * Unique instance
     *
     * @var Plugin|null
     */
    private static ?Plugin $instance = null;

    /**
     * Hook manager
     *
     * @var Loader
     */
    private Loader $loader;

    /**
     * Assets manager
     *
     * @var Assets
     */
    private Assets $assets;

    /**
     * Cache manager
     *
     * @var CacheManager
     */
    private CacheManager $cache;

    /**
     * Loaded modules
     *
     * @var array<string, object>
     */
    private array $modules = array();

    /**
     * Legacy short names => ModuleManager keys.
     *
     * @var array<string,string>
     */
    private const MODULE_ALIASES = array(
        'content_analyzer' => 'content_analysis',
        'meta_seo'         => 'meta_seo',
        'local_seo'        => 'local_seo',
        'redirections'     => 'redirections',
        'sitemap'          => 'sitemap',
        'analytics'        => 'analytics',
    );

    /**
     * Initialization state
     *
     * @var bool
     */
    private bool $initialized = false;

    /**
     * Private constructor (Singleton)
     */
    private function __construct()
    {
        $this->loader = new Loader();
        $this->assets = new Assets();
        $this->cache  = new CacheManager();
    }

    /**
     * Returns the unique instance
     *
     * @return Plugin
     */
    public static function instance(): Plugin
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }

        return self::$instance;
    }

    /**
     * Initializes the plugin
     *
     * With the Kernel, hooks are dispatched automatically.
     * This method ensures backward compatibility and handles
     * tasks that are not covered by interfaces.
     *
     * @return void
     */
    public function init(): void
    {
        if ($this->initialized) {
            return;
        }

        // Module registration in the internal map (backward compatibility)
        $this->register_modules_map();

        $this->initialized = true;

        /**
         * Action triggered after complete initialization
         *
         * @since 1.0.0
         */
        do_action('seopulse_initialized');
    }

    /**
     * Registers the internal module map (backward compatibility)
     *
     * Allows get_module() to work as before
     * without recreating instances — reuses the Container.
     *
     * @return void
     */
    private function register_modules_map(): void
    {
        $container = Kernel::getContainer();

        // Content sub-analyzers are plain services (not modules): they come from the Container.
        $services = array(
            'meta_analyzer'        => \SEOPulse\Modules\Content\MetaAnalyzer::class,
            'readability_analyzer' => \SEOPulse\Modules\Content\ReadabilityAnalyzer::class,
        );

        if (ModuleManager::instance()->isModuleEnabled('content_analysis')) {
            foreach ($services as $name => $class) {
                $instance = $container->getAction($class);
                if ($instance !== null) {
                    $this->modules[ $name ] = $instance;
                }
            }
        }

        // ARC-07: modules have ONE registry, the ModuleManager. The instance it booted is the one
        // returned here, never a second copy built by the Container. Short names kept for BC.
        foreach (self::MODULE_ALIASES as $name => $key) {
            $instance = ModuleManager::instance()->get($key);
            if ($instance !== null) {
                $this->modules[ $name ] = $instance;
            }
        }

        /**
         * Filter allowing to add custom modules
         *
         * @since 1.0.0
         * @param array $modules List of loaded modules
         */
        $this->modules = apply_filters('seopulse_loaded_modules', $this->modules);
    }

    /**
     * Retrieves a specific module
     *
     * @param string $module_name Module name
     * @return object|null
     */
    public function get_module(string $module_name): ?object
    {
        $key = self::MODULE_ALIASES[ $module_name ] ?? $module_name;

        // Booted modules first (single registry), then the services map.
        return ModuleManager::instance()->get($key) ?? ($this->modules[ $module_name ] ?? null);
    }

    /**
     * Retrieves the cache manager
     *
     * @return CacheManager
     */
    public function cache(): CacheManager
    {
        return $this->cache;
    }

    /**
     * Retrieves the loader
     *
     * @return Loader
     */
    public function loader(): Loader
    {
        return $this->loader;
    }

    /**
     * Prevents cloning
     */
    private function __clone()
    {
    }

    /**
     * Prevents unserialization
     */
    public function __wakeup()
    {
        throw new \Exception('Cannot unserialize singleton');
    }
}
