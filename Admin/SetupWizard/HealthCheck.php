<?php

/**
 * Site health check shown on the last screen of the setup wizard.
 *
 * Looks for the settings that silently keep a site out of search results (search
 * engines discouraged, "plain" permalinks, a robots.txt that blocks everything,
 * no sitemap, another SEO plugin printing the same tags) and tells the owner
 * where to fix each one. Read-only: it never changes a setting.
 *
 * `facts()` reads WordPress, `evaluate()` turns the facts into checks. The second
 * one has no side effect, so it can be tested without WordPress.
 *
 * @package SEOPulse\Admin\SetupWizard
 * @since 2.1.0
 */

declare(strict_types=1);

namespace SEOPulse\Admin\SetupWizard;

if (!defined('ABSPATH')) {
    exit();
}

final class HealthCheck
{
    public const OK = 'ok';
    public const WARNING = 'warning';
    public const ERROR = 'error';

    /** Display order: what blocks indexing first. */
    private const ORDER = [self::ERROR => 0, self::WARNING => 1, self::OK => 2];

    /**
     * Runs the checks.
     *
     * @return array{checks: list<array<string, mixed>>, counts: array<string, int>}
     */
    public static function run(): array
    {
        $facts = self::facts();
        $checks = self::evaluate($facts);

        /**
         * Filters the checks of the setup wizard health check.
         *
         * Each check is `['id' => string, 'status' => 'ok'|'warning'|'error', 'title' => string,
         * 'message' => string, 'fix' => ['url' => string, 'label' => string]|null]`.
         * Entries that do not have this shape are dropped.
         *
         * @since 2.1.0
         * @param array<int, array<string, mixed>> $checks Checks.
         * @param array<string, mixed>             $facts  What was read from the site.
         */
        $filtered = apply_filters('seopulse_setup_wizard_health_checks', $checks, $facts);
        $checks = self::clean(is_array($filtered) ? $filtered : $checks);

        return ['checks' => $checks, 'counts' => self::counts($checks)];
    }

    /**
     * Reads the site.
     *
     * @return array<string, mixed>
     */
    public static function facts(): array
    {
        $robots_file = ABSPATH . 'robots.txt';
        $robots = is_readable($robots_file) ? (string) file_get_contents($robots_file) : '';

        return [
            'public' => (bool) get_option('blog_public', 1),
            'permalinks' => (string) get_option('permalink_structure', ''),
            'https' => str_starts_with(home_url(), 'https://'),
            'sitemap' => \SEOPulse\Core\Module\ModuleManager::instance()->isModuleEnabled('sitemap'),
            'robots_blocks' => self::robots_blocks_everything($robots),
            'conflicts' => array_values(\SEOPulse\Core\Compat\ConflictGuard::detected()),
            'tagline' => trim((string) get_option('blogdescription', '')),
            'urls' => [
                'reading' => admin_url('options-reading.php'),
                'permalinks' => admin_url('options-permalink.php'),
                'general' => admin_url('options-general.php'),
                'sitemap' => admin_url('admin.php?page=seopulse-sitemap'),
                'plugins' => admin_url('plugins.php'),
            ],
        ];
    }

    /**
     * Turns the facts into checks, worst first.
     *
     * @param array<string, mixed> $facts See facts().
     * @return list<array<string, mixed>>
     */
    public static function evaluate(array $facts): array
    {
        $urls = (array) ($facts['urls'] ?? []);
        $url = static fn(string $key): string => (string) ($urls[$key] ?? '');

        $checks = [];

        $checks[] = !empty($facts['public'])
            ? self::check(
                'visibility',
                self::OK,
                __('Search engines are allowed to index the site', 'seopulse'),
                __('The "Discourage search engines" setting is off.', 'seopulse'),
            )
            : self::check(
                'visibility',
                self::ERROR,
                __('Search engines are told to stay away', 'seopulse'),
                __(
                    '"Discourage search engines from indexing this site" is ticked, so no page can appear in search results.',
                    'seopulse',
                ),
                $url('reading'),
                __('Open Reading settings', 'seopulse'),
            );

        $checks[] = !empty($facts['robots_blocks'])
            ? self::check(
                'robots',
                self::ERROR,
                __('A robots.txt file blocks the whole site', 'seopulse'),
                __(
                    'The robots.txt file at the root of the site disallows every page for all robots. Edit or delete the file.',
                    'seopulse',
                ),
            )
            : self::check(
                'robots',
                self::OK,
                __('robots.txt does not block the site', 'seopulse'),
                __('No file blocks all robots.', 'seopulse'),
            );

        $checks[] =
            ($facts['permalinks'] ?? '') !== ''
                ? self::check(
                    'permalinks',
                    self::OK,
                    __('Permalinks are readable', 'seopulse'),
                    __('Addresses contain the page name.', 'seopulse'),
                )
                : self::check(
                    'permalinks',
                    self::WARNING,
                    __('Permalinks are in "Plain" mode', 'seopulse'),
                    __('Addresses look like ?p=123. Choose "Post name" so that URLs describe the page.', 'seopulse'),
                    $url('permalinks'),
                    __('Open Permalink settings', 'seopulse'),
                );

        $checks[] = !empty($facts['https'])
            ? self::check(
                'https',
                self::OK,
                __('The site uses HTTPS', 'seopulse'),
                __('The site address starts with https://.', 'seopulse'),
            )
            : self::check(
                'https',
                self::WARNING,
                __('The site address is not secure', 'seopulse'),
                __(
                    'The address starts with http://. Search engines favour HTTPS and browsers warn visitors.',
                    'seopulse',
                ),
                $url('general'),
                __('Open General settings', 'seopulse'),
            );

        $checks[] = !empty($facts['sitemap'])
            ? self::check(
                'sitemap',
                self::OK,
                __('The XML sitemap is on', 'seopulse'),
                __('Search engines can discover your pages from the sitemap.', 'seopulse'),
            )
            : self::check(
                'sitemap',
                self::WARNING,
                __('The XML sitemap is off', 'seopulse'),
                __('Without a sitemap, search engines find new pages more slowly.', 'seopulse'),
                $url('sitemap'),
                __('Open Sitemap settings', 'seopulse'),
            );

        $conflicts = array_values(array_filter((array) ($facts['conflicts'] ?? []), 'is_string'));
        $checks[] =
            $conflicts === []
                ? self::check(
                    'conflicts',
                    self::OK,
                    __('No other SEO plugin is active', 'seopulse'),
                    __('SEOPulse is the only one printing titles and meta tags.', 'seopulse'),
                )
                : self::check(
                    'conflicts',
                    self::WARNING,
                    __('Another SEO plugin is still active', 'seopulse'),
                    sprintf(
                        /* translators: %s: names of the active SEO plugins, separated by commas. */
                        __(
                            '%s prints the same tags as SEOPulse. Deactivate it once your data is imported.',
                            'seopulse',
                        ),
                        implode(', ', $conflicts),
                    ),
                    $url('plugins'),
                    __('Open Plugins', 'seopulse'),
                );

        $checks[] =
            ($facts['tagline'] ?? '') !== ''
                ? self::check(
                    'tagline',
                    self::OK,
                    __('The site has a tagline', 'seopulse'),
                    __('It can be used in titles and descriptions.', 'seopulse'),
                )
                : self::check(
                    'tagline',
                    self::WARNING,
                    __('The site tagline is empty', 'seopulse'),
                    __('A short tagline gives the home page title and the templates something to say.', 'seopulse'),
                    $url('general'),
                    __('Open General settings', 'seopulse'),
                );

        return self::sort($checks);
    }

    /**
     * True when a robots.txt tells every robot to stay away from the whole site.
     *
     * Only a `Disallow: /` in a group that applies to `User-agent: *` counts, and an
     * `Allow: /` in the same group cancels it. Comments are ignored.
     */
    public static function robots_blocks_everything(string $content): bool
    {
        $agents = [];
        $has_rules = false; // a group is a run of User-agent lines, then its rules.
        $blocks = false;

        foreach (preg_split('/\R/', $content) ?: [] as $line) {
            $line = trim((string) preg_replace('/#.*$/', '', $line));

            if ($line === '' || !str_contains($line, ':')) {
                continue;
            }

            [$field, $value] = array_map('trim', explode(':', $line, 2));
            $field = strtolower($field);

            if ($field === 'user-agent') {
                if ($has_rules) {
                    $agents = [];
                    $has_rules = false;
                }
                $agents[] = $value;
                continue;
            }

            $has_rules = true;

            if (!in_array('*', $agents, true)) {
                continue;
            }

            if ($field === 'disallow' && $value === '/') {
                $blocks = true;
            } elseif ($field === 'allow' && $value === '/') {
                $blocks = false;
            }
        }

        return $blocks;
    }

    /**
     * @param list<array<string, mixed>> $checks
     * @return array<string, int>
     */
    public static function counts(array $checks): array
    {
        $counts = [self::ERROR => 0, self::WARNING => 0, self::OK => 0];

        foreach ($checks as $check) {
            $counts[(string) $check['status']]++;
        }

        return $counts;
    }

    /**
     * Keeps well-formed checks only, worst first. A bad entry from a filter is dropped.
     *
     * @param array<int|string, mixed> $checks
     * @return list<array<string, mixed>>
     */
    private static function clean(array $checks): array
    {
        $clean = [];

        foreach ($checks as $check) {
            if (!is_array($check)) {
                continue;
            }

            $id = $check['id'] ?? null;
            $status = $check['status'] ?? null;

            if (!is_string($id) || $id === '' || !isset(self::ORDER[$status]) || !is_string($check['title'] ?? null)) {
                continue;
            }

            $fix = $check['fix'] ?? null;
            $fix =
                is_array($fix) &&
                is_string($fix['url'] ?? null) &&
                $fix['url'] !== '' &&
                is_string($fix['label'] ?? null)
                    ? ['url' => esc_url_raw($fix['url']), 'label' => wp_strip_all_tags($fix['label'])]
                    : null;

            $clean[$id] = [
                'id' => sanitize_key($id),
                'status' => $status,
                'title' => wp_strip_all_tags($check['title']),
                'message' => wp_strip_all_tags((string) ($check['message'] ?? '')),
                'fix' => $fix,
            ];
        }

        return self::sort(array_values($clean));
    }

    /**
     * @param list<array<string, mixed>> $checks
     * @return list<array<string, mixed>>
     */
    private static function sort(array $checks): array
    {
        // usort is stable since PHP 8.0, so checks of the same status keep their order.
        $keyed = array_values($checks);
        usort($keyed, static fn(array $a, array $b): int => self::ORDER[$a['status']] <=> self::ORDER[$b['status']]);

        return $keyed;
    }

    /**
     * @return array<string, mixed>
     */
    private static function check(
        string $id,
        string $status,
        string $title,
        string $message,
        string $fix_url = '',
        string $fix_label = '',
    ): array {
        return [
            'id' => $id,
            'status' => $status,
            'title' => $title,
            'message' => $message,
            'fix' => $fix_url !== '' ? ['url' => $fix_url, 'label' => $fix_label] : null,
        ];
    }
}
