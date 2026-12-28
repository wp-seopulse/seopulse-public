<?php

/**
 * Daily removal of the expired consent proofs
 *
 * @package SEOPulse\Core
 * @since 2.2.1
 */

declare(strict_types=1);

namespace SEOPulse\Core;

if (!defined('ABSPATH')) {
    exit();
}

use SEOPulse\Core\Constants\Options;
use SEOPulse\Core\Contracts\DeactivationHook;
use SEOPulse\Core\Contracts\ExecuteHooks;
use SEOPulse\Modules\Analytics\ConsentLog;

/**
 * Lives in Core: the retention period applies to stored proofs even when the Analytics module,
 * or the log, has since been turned off.
 */
final class ConsentLogCleanup implements ExecuteHooks, DeactivationHook
{
    public const HOOK = 'seopulse_consent_log_cleanup';

    public function hooks(): void
    {
        add_action(self::HOOK, [self::class, 'run']);
        add_action('init', [self::class, 'schedule']);
    }

    public static function schedule(): void
    {
        if (wp_next_scheduled(self::HOOK) === false) {
            wp_schedule_event(time() + HOUR_IN_SECONDS, 'daily', self::HOOK);
        }
    }

    public static function run(): void
    {
        $settings = get_option(Options::ANALYTICS, []);

        ConsentLog::purgeExpired(ConsentLog::retentionDays(is_array($settings) ? $settings : []));
    }

    public function deactivate(): void
    {
        wp_clear_scheduled_hook(self::HOOK);
    }
}
