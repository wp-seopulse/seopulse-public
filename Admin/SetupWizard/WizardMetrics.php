<?php

/**
 * Where people stop in the setup wizard: counters kept on this site, nothing sent anywhere.
 *
 * The wizard tells the server which step a run arrives on (`view`) and how long it stayed on a
 * step it leaves (`leave`). A run is an anonymous random id the browser keeps; the data holds no
 * user, no address and no content. Only the last {@see self::MAX_RUNS} runs are kept.
 *
 * The result is read in Tools > Site Health > Info, and a site can switch the collection off
 * with the `seopulse_setup_wizard_collect_metrics` filter.
 *
 * `record()` and `summarize()` are pure: the option and the REST route are in the callers.
 *
 * @package SEOPulse\Admin\SetupWizard
 * @since 2.1.0
 */

declare(strict_types=1);

namespace SEOPulse\Admin\SetupWizard;

if (!defined('ABSPATH')) {
    exit();
}

final class WizardMetrics
{
    public const MAX_RUNS = 50;

    /** Longest time counted on one step, in seconds: a tab left open must not skew the average. */
    public const MAX_SECONDS = 1800;

    public const EVENTS = ['view', 'leave'];

    /**
     * Records an event and returns the new data.
     *
     * @param array<string, mixed> $data  Stored data.
     * @param list<string>         $order Step ids, in the order the wizard shows them (the last one is the end).
     * @return array<string, mixed> The data, unchanged when the event is not valid.
     */
    public static function record(
        array $data,
        string $run,
        string $event,
        string $step,
        int $seconds,
        array $order,
        int $now,
    ): array {
        if (
            1 !== preg_match('/^[a-z0-9]{8,32}$/', $run) ||
            !in_array($event, self::EVENTS, true) ||
            !in_array($step, $order, true)
        ) {
            return $data;
        }

        $runs = isset($data['runs']) && is_array($data['runs']) ? $data['runs'] : [];
        $item =
            isset($runs[$run]) && is_array($runs[$run]) ? $runs[$run] : ['t' => $now, 'v' => [], 'd' => 0, 's' => []];

        if ('view' === $event) {
            if (!in_array($step, $item['v'], true)) {
                $item['v'][] = $step;
            }

            if ($step === end($order)) {
                $item['d'] = 1;
            }
        } else {
            $item['s'][$step] = (int) ($item['s'][$step] ?? 0) + max(0, min(self::MAX_SECONDS, $seconds));
        }

        $runs[$run] = $item;

        if (count($runs) > self::MAX_RUNS) {
            uasort($runs, static fn(array $a, array $b): int => ((int) ($b['t'] ?? 0)) <=> ((int) ($a['t'] ?? 0)));
            $runs = array_slice($runs, 0, self::MAX_RUNS, true);
        }

        return ['runs' => $runs];
    }

    /**
     * Counts per step.
     *
     * `reached`: runs that saw the step. `left_here`: runs that were not completed and whose
     * furthest step is this one. `avg_seconds`: average time on the step over the runs that left it.
     *
     * @param array<string, mixed> $data  Stored data.
     * @param list<string>         $order Step ids, in order.
     * @return array{runs: int, completed: int, steps: list<array{id: string, reached: int, left_here: int,
     *     avg_seconds: int}>}
     */
    public static function summarize(array $data, array $order): array
    {
        $runs =
            isset($data['runs']) && is_array($data['runs'])
                ? array_values(array_filter($data['runs'], 'is_array'))
                : [];
        $last = end($order);
        $completed = 0;
        $steps = [];

        foreach ($order as $id) {
            $steps[$id] = ['id' => $id, 'reached' => 0, 'left_here' => 0, 'seconds' => 0, 'left' => 0];
        }

        foreach ($runs as $run) {
            $viewed = array_values(array_intersect($order, (array) ($run['v'] ?? [])));
            $done = !empty($run['d']);

            if ($done) {
                ++$completed;
            }

            foreach ($viewed as $id) {
                ++$steps[$id]['reached'];
            }

            if (!$done && [] !== $viewed) {
                ++$steps[end($viewed)]['left_here'];
            }

            foreach ((array) ($run['s'] ?? []) as $id => $seconds) {
                if (isset($steps[$id])) {
                    $steps[$id]['seconds'] += (int) $seconds;
                    ++$steps[$id]['left'];
                }
            }
        }

        $out = [];

        foreach ($steps as $id => $step) {
            if ($id === $last) {
                continue; // The end is not a step to drop off from.
            }

            $out[] = [
                'id' => $id,
                'reached' => $step['reached'],
                'left_here' => $step['left_here'],
                'avg_seconds' => $step['left'] > 0 ? (int) round($step['seconds'] / $step['left']) : 0,
            ];
        }

        return ['runs' => count($runs), 'completed' => $completed, 'steps' => $out];
    }

    /**
     * Ids of the steps the wizard shows, in order.
     *
     * @return list<string>
     */
    public static function step_ids(): array
    {
        return array_map(static fn(array $step): string => $step['id'], WizardSteps::get());
    }

    /**
     * Whether the counters are collected on this site.
     */
    public static function enabled(): bool
    {
        /**
         * Filters whether the setup wizard keeps local counters of where each run stops.
         *
         * @since 2.1.0
         *
         * @param bool $collect True to collect (default).
         */
        return (bool) apply_filters('seopulse_setup_wizard_collect_metrics', true);
    }

    /**
     * Human name of a step.
     */
    public static function label(string $id): string
    {
        $labels = [
            'welcome' => __('Welcome', 'seopulse'),
            'import' => __('Import', 'seopulse'),
            'profile' => __('Site Profile', 'seopulse'),
            'indexing' => __('Indexing', 'seopulse'),
            'identity' => __('Identity', 'seopulse'),
            'meta-seo' => __('Meta SEO', 'seopulse'),
            'local-seo' => __('Local SEO', 'seopulse'),
            'advanced' => __('Advanced', 'seopulse'),
            'summary' => __('Summary', 'seopulse'),
        ];

        return $labels[$id] ?? ucfirst(str_replace('-', ' ', $id));
    }

    /**
     * The section of Tools > Site Health > Info (`debug_information` filter).
     *
     * @param array<string, mixed> $info Sections already there.
     * @return array<string, mixed>
     */
    public function add_debug_section(array $info): array
    {
        $data = get_option(\SEOPulse\Core\Constants\Options::WIZARD_METRICS, []);
        $summary = self::summarize(is_array($data) ? $data : [], self::step_ids());
        $fields = [];

        if (0 === $summary['runs']) {
            $fields['runs'] = [
                'label' => __('Setup wizard runs', 'seopulse'),
                'value' => self::enabled() ? __('No data yet', 'seopulse') : __('Not collected', 'seopulse'),
            ];
        } else {
            $fields['runs'] = [
                'label' => __('Setup wizard runs', 'seopulse'),
                /* translators: 1: number of runs, 2: number of completed runs */
                'value' => sprintf(
                    __('%1$d started, %2$d completed', 'seopulse'),
                    $summary['runs'],
                    $summary['completed'],
                ),
            ];

            foreach ($summary['steps'] as $step) {
                $fields['step_' . $step['id']] = [
                    'label' => self::label($step['id']),
                    /*
                     * translators: 1: runs that reached the step, 2: runs that stopped there, 3: average seconds on the
                     * step
                     */
                    'value' => sprintf(
                        __('reached %1$d · stopped here %2$d · average %3$d s', 'seopulse'),
                        $step['reached'],
                        $step['left_here'],
                        $step['avg_seconds'],
                    ),
                ];
            }
        }

        $info['seopulse-setup-wizard'] = [
            'label' => __('SEOPulse setup wizard', 'seopulse'),
            'fields' => $fields,
        ];

        return $info;
    }
}
