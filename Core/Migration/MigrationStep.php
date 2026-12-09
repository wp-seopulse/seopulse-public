<?php

/**
 * Contract of one numbered upgrade step.
 *
 * @package SEOPulse\Core\Migration
 * @since 1.9.5
 */

declare(strict_types=1);

namespace SEOPulse\Core\Migration;

if (!defined('ABSPATH')) {
    exit;
}

interface MigrationStep
{
    /**
     * Position in the sequence. Unique, strictly increasing, never renumbered
     * once released: it is what the runner stores as "done up to here".
     */
    public function number(): int;

    /**
     * Short human description, written to the journal.
     */
    public function description(): string;

    /**
     * Runs the step. It must be idempotent: the runner may call it again after
     * a crash, a timeout or a lost lock.
     *
     * @return bool true when finished; false when it did only a slice of its
     *              work (resumable, e.g. a batched backfill) and must be called
     *              again on a later request.
     *
     * @throws \Throwable Any failure. The runner journals it and retries later.
     */
    public function run(): bool;
}
