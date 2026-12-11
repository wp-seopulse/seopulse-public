<?php

/**
 * The list of steps the setup wizard offers, and the filter that lets an add-on change it.
 *
 * PHP decides which steps exist, in which order, how long each is expected to take and when it
 * applies. The front end owns what a step looks like: it keeps the ids it can draw, in the order
 * received, and ignores the others.
 *
 * @package SEOPulse\Admin\SetupWizard
 * @since 2.1.0
 */

declare(strict_types=1);

namespace SEOPulse\Admin\SetupWizard;

if (!defined('ABSPATH')) {
    exit;
}

final class WizardSteps
{
    /** The first and last screens cannot be removed or moved. */
    public const FIRST = 'welcome';

    public const LAST = 'complete';

    /** Profile answers a step may depend on. */
    public const CONDITIONS = ['wants_local_seo', 'wants_analytics'];

    public const MAX_SECONDS = 3600;

    /**
     * @return list<array{id: string, seconds: int, requires: ?string}>
     */
    public static function defaults(): array
    {
        return [
            ['id' => 'welcome', 'seconds' => 30, 'requires' => null],
            ['id' => 'import', 'seconds' => 60, 'requires' => null],
            ['id' => 'profile', 'seconds' => 60, 'requires' => null],
            ['id' => 'indexing', 'seconds' => 60, 'requires' => null],
            ['id' => 'identity', 'seconds' => 60, 'requires' => null],
            ['id' => 'meta-seo', 'seconds' => 120, 'requires' => null],
            ['id' => 'local-seo', 'seconds' => 120, 'requires' => 'wants_local_seo'],
            ['id' => 'advanced', 'seconds' => 60, 'requires' => null],
            ['id' => 'summary', 'seconds' => 60, 'requires' => null],
            ['id' => 'complete', 'seconds' => 0, 'requires' => null],
        ];
    }

    /**
     * Steps after the `seopulse_setup_wizard_steps` filter, cleaned.
     *
     * @return list<array{id: string, seconds: int, requires: ?string}>
     */
    public static function get(): array
    {
        $defaults = self::defaults();

        /**
         * Filters the wizard steps.
         *
         * Each step is an array with `id` (string), `seconds` (int, expected duration) and `requires`
         * (null, or a profile answer such as `wants_local_seo`: the step is shown only when it is true).
         * The wizard can draw the ids it ships with; any other id is ignored by the front end.
         * `welcome` stays first and `complete` last whatever the filter returns.
         *
         * @since 2.1.0
         *
         * @param list<array{id: string, seconds: int, requires: ?string}> $steps Steps, in order.
         */
        $filtered = apply_filters('seopulse_setup_wizard_steps', $defaults);

        return self::clean($filtered, $defaults);
    }

    /**
     * @param mixed                                                         $steps    Whatever the filter returned.
     * @param list<array{id: string, seconds: int, requires: ?string}> $fallback Used when nothing usable remains.
     * @return list<array{id: string, seconds: int, requires: ?string}>
     */
    public static function clean($steps, array $fallback): array
    {
        if (!is_array($steps)) {
            return $fallback;
        }

        $known = [];
        foreach ($fallback as $step) {
            $known[ $step['id'] ] = $step;
        }

        $clean = [];
        $seen  = [];

        foreach ($steps as $step) {
            if (!is_array($step) || !isset($step['id']) || !is_string($step['id'])) {
                continue;
            }

            $id = $step['id'];
            if (!preg_match('/^[a-z0-9][a-z0-9-]{0,39}$/', $id) || isset($seen[ $id ])) {
                continue;
            }

            $seconds  = $step['seconds'] ?? ($known[ $id ]['seconds'] ?? 60);
            $requires = $step['requires'] ?? ($known[ $id ]['requires'] ?? null);

            $seen[ $id ] = true;
            $clean[]     = [
                'id'       => $id,
                'seconds'  => is_numeric($seconds) ? max(0, min(self::MAX_SECONDS, (int) $seconds)) : 60,
                'requires' => is_string($requires) && in_array($requires, self::CONDITIONS, true) ? $requires : null,
            ];
        }

        // Welcome first and complete last, always.
        $middle = array_values(array_filter(
            $clean,
            static fn (array $s): bool => self::FIRST !== $s['id'] && self::LAST !== $s['id'],
        ));

        $first = $known[ self::FIRST ] ?? ['id' => self::FIRST, 'seconds' => 30, 'requires' => null];
        $last  = $known[ self::LAST ] ?? ['id' => self::LAST, 'seconds' => 0, 'requires' => null];

        foreach ($clean as $step) {
            if (self::FIRST === $step['id']) {
                $first = $step;
            }
            if (self::LAST === $step['id']) {
                $last = $step;
            }
        }
        $first['requires'] = null;
        $last['requires']  = null;

        return array_merge([$first], $middle, [$last]);
    }
}
