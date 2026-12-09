<?php

/**
 * Instant Indexing module (on/off switch shown in the dashboard modules grid).
 *
 * The work itself is done by Admin\IndexingHooks (submission when a post is
 * published, updated or deleted) and the services in Services\Indexing\.
 * That hook class is gated by this module through a namespace mapping in the
 * Kernel, so turning the module off stops every automatic submission and the
 * daily maintenance job, while the settings page stays reachable.
 *
 * @package SEOPulse\Modules\Indexing
 * @since 1.9.5
 */

declare(strict_types=1);

namespace SEOPulse\Modules\Indexing;

if (!defined('ABSPATH')) {
    exit;
}

use SEOPulse\Admin\IndexingHooks;
use SEOPulse\Core\Attributes\AsModule;
use SEOPulse\Core\Contracts\ModuleInterface;

/**
 * IndexingModule class
 */
#[AsModule(
    key: 'indexing',
    label: 'Instant Indexing',
    description: 'Notify participating search engines through IndexNow when content is published, updated or deleted.',
    icon: 'dashicons-update',
    pro: false,
    default: true,
    requires: [],
    namespace: 'SEOPulse\\Modules\\Indexing\\',
)]
class IndexingModule implements ModuleInterface
{
    /**
     * {@inheritDoc}
     */
    public function getKey(): string
    {
        return 'indexing';
    }

    /**
     * {@inheritDoc}
     *
     * Nothing to register here: IndexingHooks is loaded only while this module is enabled.
     */
    public function hooks(): void
    {
    }

    /**
     * {@inheritDoc}
     */
    public function onActivate(): void
    {
        // The daily maintenance job is scheduled by IndexingHooks on the next request.
    }

    /**
     * {@inheritDoc}
     */
    public function onDeactivate(): void
    {
        $timestamp = wp_next_scheduled(IndexingHooks::CRON_HOOK);

        if ($timestamp) {
            wp_unschedule_event($timestamp, IndexingHooks::CRON_HOOK);
        }
    }
}
