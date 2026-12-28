<?php

/**
 * Add-on registry: the single, versioned entry point for plugins that extend SEOPulse.
 *
 * An add-on no longer touches the container or the module manager directly. It declares an
 * {@see AddonDescriptor} and receives an {@see AddonApi}, the only surface covered by the contract:
 *
 *     $register = static function (\SEOPulse\Core\Addon\AddonRegistry $registry): void {
 *         $registry->register(
 *             new \SEOPulse\Core\Addon\AddonDescriptor('my-addon', 'My add-on', '1.0.0', contract: 1, minCore:
 * '1.9.5'),
 *             static function (\SEOPulse\Core\Addon\AddonApi $api): void { ... },
 *         );
 *     };
 *     add_action('seopulse_register_addons', $register);
 *     if (did_action('seopulse_register_addons')) {
 *         $register(\SEOPulse\Core\Addon\AddonRegistry::instance());
 *     }
 *
 * Contract rules: a version number is only raised for a breaking change; within a contract version
 * the API only grows. An add-on written for a newer contract than the one SEOPulse supports, or
 * asking for a newer SEOPulse / PHP than installed, is refused with an admin notice instead of
 * failing halfway.
 *
 * @package SEOPulse
 * @since   1.9.5
 */

declare(strict_types=1);

namespace SEOPulse\Core\Addon;

use SEOPulse\Core\Kernel;
use SEOPulse\Core\Module\ModuleManager;

if (!defined('ABSPATH')) {
    exit();
}

final class AddonRegistry
{
    /** Add-on contract version implemented by this SEOPulse. */
    public const CONTRACT = 1;

    private static ?self $instance = null;

    /** @var array<string, AddonDescriptor> */
    private array $addons = [];

    /** @var array<string, string> Refused add-ons: slug => reason. */
    private array $rejected = [];

    private bool $noticeHooked = false;

    public static function instance(): self
    {
        return self::$instance ??= new self();
    }

    /** Drops the shared instance (tests only). */
    public static function reset(): void
    {
        self::$instance = null;
    }

    /**
     * Registers an add-on and boots it.
     *
     * @param AddonDescriptor $descriptor Identity and requirements.
     * @param callable(AddonApi):void $boot Called once, with the add-on's own API, when it is accepted.
     * @return bool True when the add-on was accepted and booted.
     */
    public function register(AddonDescriptor $descriptor, callable $boot): bool
    {
        $reason = $this->incompatibility($descriptor);

        if ('' !== $reason) {
            $this->reject($descriptor, $reason);

            return false;
        }

        $this->addons[$descriptor->slug] = $descriptor;

        try {
            $boot(new AddonApi($descriptor, Kernel::getContainer(), ModuleManager::instance()));
        } catch (\Throwable $e) {
            unset($this->addons[$descriptor->slug]);
            $this->reject($descriptor, sprintf('boot failed: %s', $e->getMessage()));
            Kernel::reportThrowable('Add-on boot failed', $e, ['addon' => $descriptor->slug]);

            return false;
        }

        /**
         * Fires once an add-on has been accepted and booted.
         *
         * @since 1.9.5
         * @param AddonDescriptor $descriptor The add-on.
         */
        do_action('seopulse_addon_registered', $descriptor);

        return true;
    }

    public function has(string $slug): bool
    {
        return isset($this->addons[$slug]);
    }

    public function get(string $slug): ?AddonDescriptor
    {
        return $this->addons[$slug] ?? null;
    }

    /** @return array<string, AddonDescriptor> */
    public function all(): array
    {
        return $this->addons;
    }

    /** @return array<string, string> Refused add-ons and why. */
    public function rejected(): array
    {
        return $this->rejected;
    }

    /**
     * Why an add-on cannot run here, or '' when it can.
     */
    private function incompatibility(AddonDescriptor $d): string
    {
        if (1 !== preg_match('/^[a-z0-9][a-z0-9_-]*$/', $d->slug)) {
            return 'invalid slug';
        }

        if (isset($this->addons[$d->slug])) {
            return 'already registered';
        }

        if ($d->contract < 1 || $d->contract > self::CONTRACT) {
            return sprintf('needs add-on contract %d, this SEOPulse provides %d', $d->contract, self::CONTRACT);
        }

        if (
            '' !== $d->minCore &&
            defined('SEOPULSE_VERSION') &&
            version_compare((string) SEOPULSE_VERSION, $d->minCore, '<')
        ) {
            return sprintf('needs SEOPulse %s or later', $d->minCore);
        }

        if ('' !== $d->minPhp && version_compare(PHP_VERSION, $d->minPhp, '<')) {
            return sprintf('needs PHP %s or later', $d->minPhp);
        }

        return '';
    }

    private function reject(AddonDescriptor $d, string $reason): void
    {
        $this->rejected[$d->slug] = $reason;

        /**
         * Fires when an add-on is refused.
         *
         * @since 1.9.5
         * @param AddonDescriptor $descriptor The add-on.
         * @param string $reason Why it was refused.
         */
        do_action('seopulse_addon_rejected', $d, $reason);

        if (!$this->noticeHooked) {
            $this->noticeHooked = true;
            add_action('admin_notices', [$this, 'renderNotice']);
        }
    }

    /** Tells administrators which add-ons were refused. */
    public function renderNotice(): void
    {
        if ([] === $this->rejected || !current_user_can('manage_options')) {
            return;
        }

        foreach ($this->rejected as $slug => $reason) {
            printf(
                '<div class="notice notice-error"><p><strong>SEOPulse</strong> — %s</p></div>',
                esc_html(
                    sprintf(
                        /* translators: 1: add-on slug, 2: reason */
                        __('The add-on "%1$s" was not loaded: %2$s.', 'seopulse'),
                        $slug,
                        $reason,
                    ),
                ),
            );
        }
    }
}
