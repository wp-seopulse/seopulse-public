<?php

/**
 * Universal SEO bubble on the front of the site.
 *
 * SEOPulse has native panels for Elementor, Bricks, Kubio and Live Composer. The other builders (Beaver
 * Builder, Avada, Oxygen, Divi...) edit the page on the front itself, so there the person gets a floating
 * button that opens a small SEO panel (assets/js/seopulse-front-bubble.js).
 *
 * By default it only shows while one of those builders is open for editing. To show it on every page for the
 * people who can edit it, or to add a builder: the filters `seopulse_front_bubble` and
 * `seopulse_front_bubble_builders`.
 *
 * @package SEOPulse\Modules\PageBuilders
 * @since   2.0.0
 */

declare(strict_types=1);

namespace SEOPulse\Modules\PageBuilders;

if (!defined('ABSPATH')) {
    exit();
}

use SEOPulse\Core\AssetPath;
use SEOPulse\Core\Security\EditorAccess;

final class FrontBubble
{
    public const HANDLE = 'seopulse-front-bubble';
    public const SCRIPT = 'assets/js/seopulse-front-bubble.js';

    /**
     * Builders without an adapter: key => query argument present while the builder edits a page, and
     * optionally the argument of a frame that must be left alone.
     *
     * @var array<string, array{0: string, 1?: string}>
     */
    private const BUILDERS = [
        'beaver' => ['fl_builder'],
        'avada' => ['fb-edit'],
        'oxygen' => ['ct_builder', 'ct_inner'],
        'divi' => ['et_fb'],
        'breakdance' => ['breakdance'],
        'brizy' => ['brizy-edit'],
        'visual-composer' => ['vcv-action'],
        'themify' => ['tb-edit'],
    ];

    /**
     * Builders whose editor is an administration screen (wp-admin/post.php?action=...) that prints its own
     * page: action => builder key. The bubble is added to that page's HTML as it is sent.
     *
     * @var array<string, string>
     */
    private const ADMIN_ACTIONS = [
        'in-front-editor' => 'brizy',
    ];

    /** Query arguments of the builders that have their own SEOPulse panel: the bubble stays out. */
    private const ADAPTED = ['elementor-preview', 'bricks', 'lc_action_launch_editing', 'kubio-preview'];

    public function hooks(): void
    {
        add_action('wp_enqueue_scripts', [$this, 'enqueue']);
        add_action('admin_init', [$this, 'maybe_buffer_admin_editor']);
    }

    /**
     * The builder that is editing the page, from the query arguments.
     *
     * @param array<string, mixed> $query The request arguments ($_GET).
     * @param array<string, array<int, string>>|null $builders Builders to look for, the built-in ones by default.
     * @return string|null Builder key, or null.
     */
    public static function detect(array $query, ?array $builders = null): ?string
    {
        foreach ($builders ?? self::BUILDERS as $key => $args) {
            if (isset($query[$args[0]]) && !(isset($args[1]) && isset($query[$args[1]]))) {
                return (string) $key;
            }
        }

        return null;
    }

    /**
     * Whether the request is one of a builder that has its own panel.
     *
     * @param array<string, mixed> $query The request arguments.
     */
    public static function is_adapted_builder(array $query): bool
    {
        foreach (self::ADAPTED as $arg) {
            if (isset($query[$arg])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Puts `$snippet` before the closing body tag (or the closing html tag) of an HTML page. A page with
     * neither is returned unchanged: it is not a page to add a bubble to.
     */
    public static function inject(string $html, string $snippet): string
    {
        foreach (['</body>', '</html>'] as $tag) {
            $at = strripos($html, $tag);

            if (false !== $at) {
                return substr($html, 0, $at) . $snippet . substr($html, $at);
            }
        }

        return $html;
    }

    /**
     * Builders such as Brizy edit the page on `wp-admin/post.php?action=in-front-editor`: an administration
     * URL, with a page of their own that may never call wp_head() or wp_footer(). The page is collected as it
     * is printed and the bubble is added to its HTML.
     */
    public function maybe_buffer_admin_editor(): void
    {
        global $pagenow;

        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only, nothing is changed.
        if ('post.php' !== $pagenow || !isset($_GET['action'], $_GET['post']) || !is_user_logged_in()) {
            return;
        }

        $action = sanitize_key((string) $_GET['action']);
        $post_id = absint($_GET['post']);
        // phpcs:enable

        $actions = apply_filters('seopulse_front_bubble_admin_actions', self::ADMIN_ACTIONS);
        $post = $post_id > 0 ? get_post($post_id) : null;
        $debug = $this->requested('debug');
        $builder = is_array($actions) && isset($actions[$action]) ? (string) $actions[$action] : null;

        $reason = null;

        if (null === $builder) {
            $reason = 'this admin action is not a known builder editor: ' . $action;
        } elseif (!($post instanceof \WP_Post)) {
            $reason = 'no such post';
        } elseif (!current_user_can('edit_post', $post->ID)) {
            $reason = 'the user cannot edit this post';
        } elseif (!EditorAccess::can(EditorAccess::METABOX)) {
            $reason = 'role blocked from the SEO box';
        } elseif (!apply_filters('seopulse_front_bubble', true, $builder, $post)) {
            $reason = 'turned off by the seopulse_front_bubble filter';
        } elseif (!is_readable(SEOPULSE_PLUGIN_DIR . self::script())) {
            $reason = 'script file missing';
        }

        $note = $debug
            ? "\n<!-- SEOPulse bubble: " .
                esc_html(null === $reason ? 'shown (' . $builder . ', admin editor)' : 'not shown (' . $reason . ')') .
                " -->\n"
            : '';

        if (null !== $reason || !($post instanceof \WP_Post)) {
            if ($debug) {
                ob_start(static fn(string $html): string => self::inject($html, $note));
            }

            return;
        }

        $snippet = $note . $this->inline_snippet($post, $builder);

        ob_start(static fn(string $html): string => self::inject($html, $snippet));
    }

    /**
     * Path of the script to serve: the minified build when there is one, the readable source otherwise.
     */
    private static function script(): string
    {
        return AssetPath::resolve(self::SCRIPT);
    }

    /**
     * The settings and the script as inline tags, for a page that does not print the WordPress scripts.
     */
    private function inline_snippet(\WP_Post $post, ?string $builder): string
    {
        $config = wp_json_encode($this->config($post, $builder), JSON_HEX_TAG | JSON_HEX_AMP);
        $script = (string) file_get_contents(SEOPULSE_PLUGIN_DIR . self::script());

        return "\n<script>window.seopulseFrontBubble = " . $config . ";</script>\n<script>" . $script . "</script>\n";
    }

    /**
     * Prints the settings and the script when the bubble applies to this page.
     */
    public function enqueue(): void
    {
        [$post, $builder, $reason] = $this->decide();

        // ?seopulse_bubble=debug tells a logged-in editor, in an HTML comment, why the bubble is not there.
        // Printed from the head and from the footer (once): some builders' editing screens call only one of them.
        if ($this->requested('debug') && is_user_logged_in()) {
            $printed = false;
            $note = static function () use ($reason, $builder, &$printed): void {
                if ($printed) {
                    return;
                }
                $printed = true;
                echo "\n<!-- SEOPulse bubble: " .
                    esc_html(
                        null === $reason ? 'shown (' . ($builder ?? 'filter') . ')' : 'not shown (' . $reason . ')',
                    ) .
                    " -->\n";
            };
            add_action('wp_head', $note, 99);
            add_action('wp_footer', $note, 99);
        }

        if (null !== $reason || !($post instanceof \WP_Post)) {
            return;
        }

        $script = self::script();
        $file = SEOPULSE_PLUGIN_DIR . $script;

        // In the head: the editing screen of some builders (Brizy) never calls wp_footer(). The script waits for the
        // body itself.
        wp_register_script(self::HANDLE, SEOPULSE_PLUGIN_URL . $script, [], (string) filemtime($file), false);
        wp_add_inline_script(
            self::HANDLE,
            'window.seopulseFrontBubble = ' . wp_json_encode($this->config($post, $builder)) . ';',
            'before',
        );
        wp_enqueue_script(self::HANDLE);
    }

    /**
     * Whether the request carries `?seopulse_bubble=<value>`.
     */
    private function requested(string $value): bool
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only switch, visible to editors only.
        return isset($_GET['seopulse_bubble']) && $value === sanitize_text_field(wp_unslash((string) $_GET['seopulse_bubble']));
    }

    /**
     * Decides whether the bubble applies, and if not, why.
     *
     * @return array{0: ?\WP_Post, 1: ?string, 2: ?string} The post, the builder, and the reason it is not shown
     *     (null = shown).
     */
    private function decide(): array
    {
        if (!is_user_logged_in()) {
            return [null, null, 'not logged in'];
        }

        if (!is_singular() || is_customize_preview()) {
            return [null, null, 'not a single post or page'];
        }

        $post = get_queried_object();

        if (!($post instanceof \WP_Post)) {
            return [null, null, 'no post'];
        }

        if (!current_user_can('edit_post', $post->ID)) {
            return [$post, null, 'the user cannot edit this post'];
        }

        if (!EditorAccess::can(EditorAccess::METABOX)) {
            return [$post, null, 'role blocked from the SEO box'];
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only the presence of arguments is read.
        $query = is_array($_GET) ? $_GET : [];

        if (self::is_adapted_builder($query)) {
            return [$post, null, 'builder with its own SEOPulse panel'];
        }

        $builders = apply_filters('seopulse_front_bubble_builders', self::BUILDERS);
        $builder = self::detect($query, is_array($builders) ? $builders : self::BUILDERS);

        // ?seopulse_bubble=1 shows it on any page the person can edit, to check it works on a given site.
        $forced = $this->requested('1');

        if (!$forced && !apply_filters('seopulse_front_bubble', null !== $builder, $builder, $post)) {
            return [
                $post,
                $builder,
                null === $builder ? 'no builder editing this page' : 'turned off by the seopulse_front_bubble filter',
            ];
        }

        if (!is_readable(SEOPULSE_PLUGIN_DIR . self::script())) {
            return [$post, $builder, 'script file missing'];
        }

        return [$post, $forced ? 'forced' : $builder, null];
    }

    /**
     * Settings read by the script.
     *
     * @return array<string, mixed>
     */
    private function config(\WP_Post $post, ?string $builder): array
    {
        return [
            'postId' => $post->ID,
            'builder' => $builder,
            'restUrl' => esc_url_raw(rest_url('seopulse/v1/')),
            'nonce' => wp_create_nonce('wp_rest'),
            'editUrl' => (string) get_edit_post_link($post->ID, 'raw'),
            'permalink' => (string) get_permalink($post),
            'postTitle' => (string) get_the_title($post),
            'analysis' => EditorAccess::can(EditorAccess::ANALYSIS),
            'position' => 'right' === apply_filters('seopulse_front_bubble_position', 'left') ? 'right' : 'left',
            'i18n' => [
                'open' => __('Open the SEOPulse panel', 'seopulse'),
                'close' => __('Close', 'seopulse'),
                'title' => __('SEOPulse', 'seopulse'),
                'tabSummary' => __('Summary', 'seopulse'),
                'tabSnippet' => __('Search appearance', 'seopulse'),
                'noAnalysis' => __('No analysis yet for this content.', 'seopulse'),
                'noIssues' => __('No issues found.', 'seopulse'),
                /* translators: %d: number of issues not shown. */
                'more' => __('%d more in the WordPress editor.', 'seopulse'),
                'analyze' => __('Analyze', 'seopulse'),
                'analyzing' => __('Analyzing…', 'seopulse'),
                'analyzed' => __('Analysis updated.', 'seopulse'),
                'openEditor' => __('Open the WordPress editor', 'seopulse'),
                'savedNote' => __(
                    'The analysis covers the last saved version of the content: save your page in the builder first.',
                    'seopulse',
                ),
                'fieldTitle' => __('SEO title', 'seopulse'),
                'description' => __('Meta description', 'seopulse'),
                'keywords' => __('Focus keywords', 'seopulse'),
                'keywordsHelp' => __('Separate them with commas.', 'seopulse'),
                'save' => __('Save', 'seopulse'),
                'saving' => __('Saving…', 'seopulse'),
                'saved' => __('Saved.', 'seopulse'),
                'error' => __('The request failed. Reload the page and try again.', 'seopulse'),
                'tabSocial' => __('Social', 'seopulse'),
                'tabAdvanced' => __('Advanced', 'seopulse'),
                'tabSettings' => __('Settings', 'seopulse'),
                /* translators: 1: passed checks, 2: total checks. */
                'checks' => __('%1$d of %2$d checks passed', 'seopulse'),
                'byCategory' => __('By category', 'seopulse'),
                'quickWins' => __('Quick wins', 'seopulse'),
                'issuesTitle' => __('Issues', 'seopulse'),
                /* translators: %d: points the score could gain. */
                'points' => __('+%d points', 'seopulse'),
                'catContent' => __('Content structure', 'seopulse'),
                'catMeta' => __('Meta tags', 'seopulse'),
                'catReadability' => __('Readability', 'seopulse'),
                'catTechnical' => __('Technical SEO', 'seopulse'),
                'catPerformance' => __('Performance', 'seopulse'),
                'preview' => __('Search preview', 'seopulse'),
                'ogTitle' => __('Social title', 'seopulse'),
                'ogDescription' => __('Social description', 'seopulse'),
                'ogImage' => __('Social image URL', 'seopulse'),
                'twitterCard' => __('X / Twitter card', 'seopulse'),
                'cardDefault' => __('Default', 'seopulse'),
                'cardSummary' => __('Summary', 'seopulse'),
                'cardLarge' => __('Summary with a large image', 'seopulse'),
                'socialHelp' => __('Leave empty to use the SEO title and description.', 'seopulse'),
                'robotsDefault' => __('Use the default for this content type', 'seopulse'),
                'noindex' => __('Hide from search results (noindex)', 'seopulse'),
                'nofollow' => __('Do not follow the links (nofollow)', 'seopulse'),
                'noimageindex' => __('Do not index the images (noimageindex)', 'seopulse'),
                'nosnippet' => __('Show no snippet (nosnippet)', 'seopulse'),
                'canonical' => __('Canonical URL', 'seopulse'),
                'canonicalHelp' => __('Leave empty to use the address of the page.', 'seopulse'),
                'moreInEditor' => __(
                    'The redirection, the sitemap and the other options are in the WordPress editor.',
                    'seopulse',
                ),
                'settingsNote' => __('These settings only apply to you, in this browser.', 'seopulse'),
                'showScore' => __('Show the score on the button', 'seopulse'),
                'widePanel' => __('Wider panel', 'seopulse'),
                'resetPosition' => __('Reset the position', 'seopulse'),
                'positionReset' => __('Position reset.', 'seopulse'),
            ],
        ];
    }
}
