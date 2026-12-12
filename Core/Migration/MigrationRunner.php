<?php

/**
 * Upgrade runner: plays the numbered steps that a site has not seen yet.
 *
 * - Triggered on any request type (front, REST, cron, CLI), not only wp-admin,
 *   as soon as the stored plugin version differs from SEOPULSE_VERSION or a
 *   step is pending. The idle path costs two autoloaded option reads.
 * - One runner at a time (option-based lock, auto-expiring).
 * - A step either completes (level advances), is partial (resumed next
 *   request) or fails (journaled, retried with a growing delay). The plugin
 *   version is stamped only once every step is done.
 * - Every step outcome is appended to a capped journal.
 *
 * @package SEOPulse\Core\Migration
 * @since 1.9.5
 */

declare(strict_types=1);

namespace SEOPulse\Core\Migration;

use SEOPulse\Core\Constants\Options;

if (!defined('ABSPATH')) {
    exit;
}

final class MigrationRunner
{
    /** Autoloaded array: level (last completed step) and the last failure. */
    public const STATE_OPTION = 'seopulse_migration_state';

    /** Not autoloaded: capped list of step outcomes. */
    public const LOG_OPTION = 'seopulse_migration_log';

    /** Not autoloaded: timestamp of the runner currently working. */
    public const LOCK_OPTION = 'seopulse_migration_lock';

    public const LOCK_TTL        = 300;
    public const TIME_BUDGET     = 5;
    public const LOG_LIMIT       = 50;
    public const BACKOFF_STEP    = 300;
    public const BACKOFF_MAX     = 3600;
    public const MESSAGE_MAX_LEN = 300;

    /** @var list<MigrationStep> */
    private array $steps;

    /** @var callable():int */
    private $clock;

    /**
     * @param iterable<MigrationStep> $steps
     * @param callable():int|null      $clock Unix time source (tests).
     */
    public function __construct(iterable $steps, ?callable $clock = null)
    {
        $list = [];
        foreach ($steps as $step) {
            $list[ $step->number() ] = $step;
        }
        ksort($list);

        $this->steps = array_values($list);
        $this->clock = $clock ?? static fn (): int => time();
    }

    /**
     * The steps shipped with this release.
     */
    public static function default(): self
    {
        return new self([
            new Steps\CreateCoreTables(),
            new Steps\UrlHashSchemaStep(),
            new Steps\UrlHashBackfillStep(),
            new Steps\Monitor404SchemaStep(),
            new Steps\ConflictModeDefaultStep(),
            new Steps\ConsentLogTableStep(),
            new Steps\ImagesSettingsStep(),
        ]);
    }

    /**
     * Hook callback. Cheap when nothing is pending.
     */
    public static function maybeRun(): void
    {
        self::default()->run();
    }

    /**
     * Number of the last step this site completed.
     */
    public function level(): int
    {
        $state = get_option(self::STATE_OPTION, []);

        return is_array($state) ? (int) ($state['level'] ?? 0) : 0;
    }

    public function latest(): int
    {
        return $this->steps === [] ? 0 : $this->steps[ count($this->steps) - 1 ]->number();
    }

    public function isPending(): bool
    {
        return $this->level() < $this->latest()
            || get_option(Options::VERSION, '0.0.0') !== SEOPULSE_VERSION;
    }

    /**
     * Plays what is pending, within the time budget.
     *
     * @return bool true when the site is fully up to date after this call.
     */
    public function run(): bool
    {
        if (!$this->isPending()) {
            return true;
        }

        // WordPress is being installed or upgraded: tables and options are not stable yet.
        if (function_exists('wp_installing') && wp_installing()) {
            return false;
        }

        if ($this->isCoolingDown()) {
            return false;
        }

        if (!$this->acquireLock()) {
            return false;
        }

        $done = false;

        try {
            $done = $this->playSteps();
        } finally {
            delete_option(self::LOCK_OPTION);
        }

        return $done;
    }

    private function playSteps(): bool
    {
        $from     = (string) get_option(Options::VERSION, '0.0.0');
        $deadline = ($this->clock)() + self::TIME_BUDGET;

        foreach ($this->steps as $step) {
            if ($step->number() <= $this->level()) {
                continue;
            }

            if (($this->clock)() >= $deadline) {
                return false; // Resume on the next request.
            }

            $started = microtime(true);

            try {
                $finished = $step->run();
            } catch (\Throwable $e) {
                $this->recordFailure($step, $e, $started);

                return false;
            }

            $this->journal($step, $finished ? 'ok' : 'partial', '', $started);

            if (!$finished) {
                return false;
            }

            $this->setState(['level' => $step->number()]);
        }

        update_option(Options::VERSION, SEOPULSE_VERSION);

        /**
         * Fires once every upgrade step has been completed for this version.
         *
         * @param string $from Version stored before the upgrade ('0.0.0' on a fresh install).
         * @param string $to   Current plugin version.
         */
        do_action('seopulse_upgraded', $from, SEOPULSE_VERSION);

        return true;
    }

    /**
     * Last N journal entries, oldest first.
     *
     * @return list<array<string,mixed>>
     */
    public static function journal_entries(): array
    {
        $log = get_option(self::LOG_OPTION, []);

        return is_array($log) ? array_values($log) : [];
    }

    // ── Failure back-off ───────────────────────────────────────────────

    private function isCoolingDown(): bool
    {
        $state = get_option(self::STATE_OPTION, []);

        if (!is_array($state) || empty($state['fail_at'])) {
            return false;
        }

        $attempts = max(1, (int) ($state['attempts'] ?? 1));
        $delay    = min(self::BACKOFF_MAX, self::BACKOFF_STEP * $attempts);

        return ($this->clock)() < (int) $state['fail_at'] + $delay;
    }

    private function recordFailure(MigrationStep $step, \Throwable $e, float $started): void
    {
        $state    = get_option(self::STATE_OPTION, []);
        $previous = is_array($state) && (int) ($state['fail_step'] ?? 0) === $step->number()
            ? (int) ($state['attempts'] ?? 0)
            : 0;

        $this->setState([
            'fail_step' => $step->number(),
            'fail_at'   => ($this->clock)(),
            'attempts'  => $previous + 1,
        ]);

        $this->journal($step, 'error', $e->getMessage(), $started);

        /**
         * Fires when an upgrade step throws.
         *
         * @param int        $number Step number.
         * @param \Throwable $error  The failure.
         */
        do_action('seopulse_migration_failed', $step->number(), $e);
    }

    /**
     * Merges into the state; a completed step clears the failure markers.
     *
     * @param array<string,int> $changes
     */
    private function setState(array $changes): void
    {
        $state = get_option(self::STATE_OPTION, []);
        $state = is_array($state) ? $state : [];

        if (isset($changes['level'])) {
            unset($state['fail_step'], $state['fail_at'], $state['attempts']);
        }

        update_option(self::STATE_OPTION, array_merge($state, $changes), true);
    }

    // ── Lock ───────────────────────────────────────────────────────────

    /**
     * add_option() is atomic (unique option_name), unlike a transient on a
     * persistent object cache. A lock older than LOCK_TTL belongs to a dead
     * request and is taken over; steps being idempotent, the rare double run
     * this allows is harmless.
     */
    private function acquireLock(): bool
    {
        $now = ($this->clock)();

        if (add_option(self::LOCK_OPTION, (string) $now, '', 'no')) {
            return true;
        }

        $since = (int) get_option(self::LOCK_OPTION, 0);

        if ($since > 0 && $now - $since < self::LOCK_TTL) {
            return false;
        }

        delete_option(self::LOCK_OPTION);

        return (bool) add_option(self::LOCK_OPTION, (string) $now, '', 'no');
    }

    // ── Journal ────────────────────────────────────────────────────────

    private function journal(MigrationStep $step, string $status, string $message, float $started): void
    {
        $log   = self::journal_entries();
        $log[] = [
            't'      => ($this->clock)(),
            'step'   => $step->number(),
            'status' => $status,
            'ms'     => (int) round((microtime(true) - $started) * 1000),
            'what'   => $step->description(),
            'msg'    => function_exists('mb_substr')
                ? mb_substr($message, 0, self::MESSAGE_MAX_LEN)
                : substr($message, 0, self::MESSAGE_MAX_LEN),
        ];

        if (count($log) > self::LOG_LIMIT) {
            $log = array_slice($log, -self::LOG_LIMIT);
        }

        update_option(self::LOG_OPTION, $log, false);
    }
}
