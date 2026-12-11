<?php

/**
 * Freeze Modified Date feature
 *
 * Prevents the post modified date from being updated when the freeze option is enabled.
 *
 * Uses a multi-layer strategy inspired by SEOPress:
 *
 * 1. Preventive: modifies post data in wp_insert_post_data (priority 9999) to preserve
 *    the original date before WordPress writes to the database.
 * 2. Backup capture: pre_post_update captures original dates as a safety net.
 * 3. Corrective: wp_after_insert_post (priority 9999) restores dates via $wpdb->update()
 *    after all save handlers have completed, catching any edge cases.
 * 4. Cross-request: uses a short-lived transient to bridge Gutenberg's two-phase save
 *    (REST API save + separate metabox POST). The REST save captures pre-save dates
 *    into a transient; the metabox POST recovers them when freeze is enabled.
 *
 * @package SEOPulse\Modules\Content
 * @since 1.0.0
 */

declare(strict_types=1);

namespace SEOPulse\Modules\Content;

if (! defined('ABSPATH')) {
    exit;
}

use SEOPulse\Core\Contracts\ExecuteHooks;

/**
 * FreezeModifiedDate class
 */
class FreezeModifiedDate implements ExecuteHooks
{
    /**
     * Meta key used to store the freeze state.
     *
     * @var string
     */
    public const META_KEY = '_freeze_modified_date';

    /**
     * Nonce action for the metabox field.
     *
     * @var string
     */
    private const NONCE_ACTION = 'seopulse_freeze_modified_date';

    /**
     * Nonce field name.
     *
     * @var string
     */
    private const NONCE_NAME = 'seopulse_freeze_modified_date_nonce';

    /**
     * Transient prefix for storing pre-save dates across HTTP requests.
     *
     * Gutenberg fires two separate HTTP requests when classic metaboxes are present:
     *   1. REST API save (post content + REST-registered meta)
     *   2. Metabox POST (classic metabox form data)
     *
     * The transient bridges these two requests so that the original dates captured
     * during Request 1 are available during Request 2.
     *
     * @var string
     */
    private const TRANSIENT_PREFIX = '_seopulse_freeze_dates_';

    /**
     * Stores original dates captured before a post update.
     *
     * Indexed by post ID to support multiple post saves in the same request
     * (e.g., WooCommerce saving related products).
     *
     * @var array<int, array{post_modified: string, post_modified_gmt: string}>
     */
    private array $original_dates = array();

    /**
     * Freeze values sent by the block editor in the save request, indexed by post ID.
     *
     * @var array<int, bool>
     */
    private array $rest_freeze_values = array();

    /**
     * Registers all WordPress hooks.
     *
     * Uses ExecuteHooks (not ExecuteHooksAdmin) because the
     * wp_insert_post_data filter must fire in all contexts
     * (REST API, WP-CLI, imports, cron, etc.).
     *
     * @return void
     */
    public function hooks(): void
    {
        add_action('init', array( $this, 'register_meta' ));
        add_action('save_post', array( $this, 'save_freeze_meta' ), 10, 2);

        if (is_admin()) {
            // Classic editor: the toggle lives in the core "Publish" box.
            add_action('post_submitbox_misc_actions', array( $this, 'render_submitbox_field' ));

            // Block editor: the toggle lives in the post status panel (see enqueue_block_editor_toggle()).
            add_action('enqueue_block_editor_assets', array( $this, 'enqueue_block_editor_toggle' ));

            // Only for the block editor on a post type the toggle cannot reach (no custom-fields support).
            add_action('add_meta_boxes', array( $this, 'register_metabox_field' ));

            add_action('admin_enqueue_scripts', array( $this, 'enqueue_toggle_styles' ));
        }

        // Preventive layer: capture original dates AND preserve them in post data.
        // Priority 9999 ensures this runs last, making our date preservation the
        // final modification before WordPress writes to the database.
        add_filter('wp_insert_post_data', array( $this, 'maybe_preserve_modified_date' ), 9999, 4);

        // Backup capture just before the DB write. pre_post_update fires after
        // wp_insert_post_data but before $wpdb->update(), giving us one last
        // chance to capture original dates from the database.
        add_action('pre_post_update', array( $this, 'capture_pre_update_date' ), 10, 2);

        // Corrective layer: restore dates after the post AND meta are both saved.
        // Handles edge cases where something modifies dates after our filter.
        // If WooCommerce already handled the restore, original_dates will be unset.
        add_action('wp_after_insert_post', array( $this, 'maybe_restore_date' ), 9999, 4);

        // WooCommerce CRUD bypasses wp_insert_post_data when doing_action('save_post')
        // is true, using $wpdb->update() directly. We need WC-specific hooks.
        add_action('woocommerce_before_product_object_save', array( $this, 'capture_wc_original_date' ), 10);
        add_action('woocommerce_update_product', array( $this, 'maybe_restore_wc_date' ), 10);
    }

    /**
     * Returns all public post types that support the freeze feature.
     *
     * @return string[]
     */
    private function get_public_post_types(): array
    {
        $post_types = get_post_types(array( 'public' => true ), 'names');

        // Remove attachment — it does not support standard editing.
        unset($post_types['attachment']);

        /**
         * Filters the post types that support the freeze modified date feature.
         *
         * @since 1.0.0
         *
         * @param string[] $post_types Array of post type slugs.
         */
        return (array) apply_filters('seopulse_freeze_modified_date_post_types', array_values($post_types));
    }

    /**
     * Registers the post meta for all supported post types.
     *
     * Uses register_post_meta() so the field is available in
     * the REST API and the Block Editor natively.
     *
     * @return void
     */
    public function register_meta(): void
    {
        $post_types = $this->get_public_post_types();

        foreach ($post_types as $post_type) {
            // The block editor sends the toggle with the post itself: read it before the write,
            // because the meta is stored after wp_insert_post_data has run.
            add_filter("rest_pre_insert_{$post_type}", array( $this, 'capture_rest_freeze_value' ), 10, 2);

            register_post_meta(
                $post_type,
                self::META_KEY,
                array(
                    'single'            => true,
                    'type'              => 'boolean',
                    'default'           => false,
                    'show_in_rest'      => true,
                    'auth_callback'     => static function (bool $allowed, string $meta_key, int $post_id): bool {
                        return current_user_can('edit_post', $post_id);
                    },
                    'sanitize_callback' => static function ($value): bool {
                        return (bool) $value;
                    },
                ),
            );
        }
    }

    /**
     * Whether the post type is one the freeze feature covers.
     *
     * @param string $post_type Post type slug.
     * @return bool
     */
    private function supports_freeze(string $post_type): bool
    {
        return '' !== $post_type && in_array($post_type, $this->get_public_post_types(), true);
    }

    /**
     * Whether the block editor toggle can store the value for this post type.
     *
     * The REST API only exposes post meta for post types that support custom fields,
     * so on any other type the block editor toggle could not save anything.
     *
     * @param string $post_type Post type slug.
     * @return bool
     */
    private function block_editor_toggle_available(string $post_type): bool
    {
        return $this->supports_freeze($post_type) && post_type_supports($post_type, 'custom-fields');
    }

    /**
     * Renders the toggle in the core "Publish" box (classic editor).
     *
     * Hooked on post_submitbox_misc_actions, which the block editor never fires.
     *
     * @param \WP_Post|null $post Current post object.
     * @return void
     */
    public function render_submitbox_field($post = null): void
    {
        if (! $post instanceof \WP_Post || ! $this->supports_freeze($post->post_type)) {
            return;
        }

        if (! current_user_can('edit_post', $post->ID)) {
            return;
        }

        ?>
<div class="misc-pub-section seopulse-freeze-modified-date">
        <?php $this->render_toggle($post); ?>
</div>
        <?php
    }

    /**
     * Registers the fallback metabox for the block editor on post types without custom-fields support.
     *
     * Everywhere else the toggle is in the Publish box (classic editor) or in the post status
     * panel (block editor), so no separate box is registered.
     *
     * @return void
     */
    public function register_metabox_field(): void
    {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;

        if (! $screen || empty($screen->post_type) || ! $screen->is_block_editor()) {
            return;
        }

        if (! $this->supports_freeze($screen->post_type) || $this->block_editor_toggle_available($screen->post_type)) {
            return;
        }

        add_meta_box(
            'seopulse-freeze-modified-date',
            __('SEOPulse — Modified Date', 'seopulse'),
            array( $this, 'render_freeze_field' ),
            $screen->post_type,
            'side',
            'default',
        );
    }

    /**
     * Renders the toggle inside the fallback metabox.
     *
     * @param \WP_Post $post Current post object.
     * @return void
     */
    public function render_freeze_field(\WP_Post $post): void
    {
        $this->render_toggle($post);
    }

    /**
     * Prints the nonce and the toggle (a checkbox with the switch role, styled as a toggle).
     *
     * The field keeps the name and the nonce of the old checkbox, so the save and the date
     * preservation work as before.
     *
     * @param \WP_Post $post Current post object.
     * @return void
     */
    private function render_toggle(\WP_Post $post): void
    {
        $frozen = (bool) get_post_meta($post->ID, self::META_KEY, true);

        wp_nonce_field(self::NONCE_ACTION, self::NONCE_NAME);
        ?>
<label class="seopulse-switch" for="seopulse-freeze-modified-date">
    <input type="checkbox" role="switch" id="seopulse-freeze-modified-date"
        class="seopulse-switch__input"
        name="<?php echo esc_attr(self::META_KEY); ?>"
        value="1" <?php checked($frozen); ?>
        aria-describedby="seopulse-freeze-modified-date-help"
    />
    <span class="seopulse-switch__track" aria-hidden="true"><span class="seopulse-switch__thumb"></span></span>
    <span class="seopulse-switch__label"><?php esc_html_e('Freeze modified date', 'seopulse'); ?></span>
</label>
<p class="description seopulse-switch__help" id="seopulse-freeze-modified-date-help">
        <?php esc_html_e('Prevents WordPress from automatically updating the modified date when saving.', 'seopulse'); ?>
</p>
        <?php
    }

    /**
     * Prints the toggle styles on the post edit screens (classic Publish box and fallback metabox).
     *
     * @param string $hook_suffix Current admin page.
     * @return void
     */
    public function enqueue_toggle_styles(string $hook_suffix): void
    {
        if (! in_array($hook_suffix, array( 'post.php', 'post-new.php' ), true)) {
            return;
        }

        $css = '
.seopulse-freeze-modified-date .seopulse-switch__help{margin:4px 0 0;}
.seopulse-switch{display:inline-flex;align-items:center;gap:8px;cursor:pointer;}
.seopulse-switch__input{position:absolute;width:1px;height:1px;margin:-1px;padding:0;overflow:hidden;clip:rect(0,0,0,0);white-space:nowrap;border:0;}
.seopulse-switch__track{position:relative;flex:none;box-sizing:border-box;width:36px;height:18px;border:1px solid #1e1e1e;border-radius:9px;background:#fff;transition:background-color .15s ease,border-color .15s ease;}
.seopulse-switch__thumb{position:absolute;top:2px;inset-inline-start:2px;width:12px;height:12px;border-radius:50%;background:#1e1e1e;transition:inset-inline-start .15s ease,background-color .15s ease;}
.seopulse-switch__input:checked + .seopulse-switch__track{background:var(--wp-admin-theme-color,#2271b1);border-color:var(--wp-admin-theme-color,#2271b1);}
.seopulse-switch__input:checked + .seopulse-switch__track .seopulse-switch__thumb{inset-inline-start:20px;background:#fff;}
.seopulse-switch__input:focus-visible + .seopulse-switch__track{outline:2px solid var(--wp-admin-theme-color,#2271b1);outline-offset:2px;}
.seopulse-switch__input:disabled + .seopulse-switch__track{opacity:.5;}
@media (prefers-reduced-motion:reduce){.seopulse-switch__track,.seopulse-switch__thumb{transition:none;}}
';

        wp_register_style('seopulse-freeze-modified-date', false, array(), SEOPULSE_VERSION);
        wp_enqueue_style('seopulse-freeze-modified-date');
        wp_add_inline_style('seopulse-freeze-modified-date', $css);
    }

    /**
     * Loads the block editor toggle (post status panel).
     *
     * The script is built from assets/src/freeze-modified-date. The labels come from PHP, so they are
     * translated with the strings the classic editor already uses.
     *
     * @return void
     */
    public function enqueue_block_editor_toggle(): void
    {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;

        if (! $screen || 'post' !== $screen->base || empty($screen->post_type)) {
            return;
        }

        if (! $this->block_editor_toggle_available($screen->post_type)) {
            return;
        }

        $asset_path = SEOPULSE_PLUGIN_DIR . 'assets/build/freeze-modified-date.asset.php';

        if (! file_exists($asset_path)) {
            return;
        }

        $asset = require $asset_path;

        wp_enqueue_script(
            'seopulse-freeze-modified-date',
            SEOPULSE_PLUGIN_URL . 'assets/build/freeze-modified-date.js',
            $asset['dependencies'],
            $asset['version'],
            true,
        );

        wp_add_inline_script(
            'seopulse-freeze-modified-date',
            'window.seopulseFreezeModifiedDate = ' . wp_json_encode(
                array(
                    'metaKey' => self::META_KEY,
                    'label'   => __('Freeze modified date', 'seopulse'),
                    'help'    => __('Prevents WordPress from automatically updating the modified date when saving.', 'seopulse'),
                ),
            ) . ';',
            'before',
        );
    }

    /**
     * Remembers the freeze value sent by the block editor with the post.
     *
     * The REST controller writes the post before its meta, so when the editor saves the post
     * and the toggle together, the stored meta is still the old one while the date is being
     * written. Reading the request makes the toggle apply on the very save that changes it.
     *
     * @param \stdClass|\WP_Error $prepared_post Post data about to be written.
     * @param \WP_REST_Request    $request       The REST request.
     * @return \stdClass|\WP_Error Unchanged.
     */
    public function capture_rest_freeze_value($prepared_post, $request)
    {
        if (! is_object($prepared_post) || is_wp_error($prepared_post) || empty($prepared_post->ID)) {
            return $prepared_post;
        }

        $meta = $request instanceof \WP_REST_Request ? $request->get_param('meta') : null;

        if (is_array($meta) && array_key_exists(self::META_KEY, $meta)) {
            $this->rest_freeze_values[ (int) $prepared_post->ID ] = rest_sanitize_boolean($meta[ self::META_KEY ]);
        }

        return $prepared_post;
    }

    /**
     * Saves the freeze meta value on post save (classic editor only).
     *
     * REST API saves are handled natively by register_post_meta's show_in_rest.
     *
     * @param int      $post_id Post ID.
     * @param \WP_Post $post Post object.
     * @return void
     */
    public function save_freeze_meta(int $post_id, \WP_Post $post): void
    {
        // Skip autosaves.
        if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) {
            return;
        }

        // Skip revisions.
        if (wp_is_post_revision($post_id)) {
            return;
        }

        // Nonce not present means this save did not originate from our form.
        if (! isset($_POST[ self::NONCE_NAME ])) {
            return;
        }

        // Verify nonce.
        $nonce = sanitize_text_field(wp_unslash($_POST[ self::NONCE_NAME ]));
        if (! wp_verify_nonce($nonce, self::NONCE_ACTION)) {
            return;
        }

        // Verify permissions.
        if (! current_user_can('edit_post', $post_id)) {
            return;
        }

        // Sanitize and save. When unchecked, checkbox is absent from $_POST.
        $value = ! empty($_POST[ self::META_KEY ]);
        update_post_meta($post_id, self::META_KEY, $value);
    }

    /**
     * Capture original dates and preserve them in the post data being written.
     *
     * This filter both captures the original modified date from the database AND
     * modifies the data array to keep the original date, preventing WordPress from
     * setting post_modified to the current time.
     *
     * For classic editor: checks $_POST for the freeze checkbox value, since the
     * metabox save handler runs later on save_post and the DB meta value is stale.
     *
     * For block editor / REST API: checks post meta (saved via REST before post save).
     *
     * Gutenberg two-phase save handling:
     *   - Request 1 (REST): freeze may NOT be enabled (checkbox in classic metabox).
     *     We save original dates to a transient so Request 2 can recover them.
     *   - Request 2 (Metabox POST): freeze IS enabled (our nonce is present in $_POST).
     *     We recover the true pre-save dates from the transient (because get_post()
     *     would return dates already updated by Request 1).
     *
     * @param array $data Slashed post data being saved.
     * @param array $postarr Raw post data.
     * @param array $unsanitized_postarr Unsanitized post data.
     * @param bool  $update Whether this is an update.
     * @return array Post data, with post_modified preserved if freeze is enabled.
     */
    public function maybe_preserve_modified_date(array $data, array $postarr, array $unsanitized_postarr, bool $update): array
    {
        if (! $update) {
            return $data;
        }

        $post_id = isset($postarr['ID']) ? absint($postarr['ID']) : 0;

        if (! $post_id) {
            return $data;
        }

        // Capture original dates if not already captured.
        // Skips re-capture on nested wp_update_post() calls, preserving the true
        // original dates from before the first write.
        if (! isset($this->original_dates[ $post_id ])) {
            $original_post = get_post($post_id);

            if ($original_post instanceof \WP_Post) {
                $this->original_dates[ $post_id ] = array(
                    'post_modified'     => $original_post->post_modified,
                    'post_modified_gmt' => $original_post->post_modified_gmt,
                );
            }
        }

        if (! isset($this->original_dates[ $post_id ])) {
            return $data;
        }

        $is_frozen = $this->is_freeze_enabled($post_id);

        // In REST requests (Gutenberg Request 1), save pre-save dates to a transient.
        // A subsequent metabox POST (Request 2) may need them if the user checked
        // the freeze checkbox in the classic metabox.
        if (! $is_frozen && defined('REST_REQUEST') && REST_REQUEST) {
            set_transient(
                self::TRANSIENT_PREFIX . $post_id,
                $this->original_dates[ $post_id ],
                30,
            );
        }

        if (! $is_frozen) {
            return $data;
        }

        // In non-REST context (classic metabox Request 2), the dates from get_post()
        // may already be stale (updated by Gutenberg's REST save in Request 1).
        // Recover the true pre-save dates from the transient if available.
        if (! defined('REST_REQUEST') || ! REST_REQUEST) {
            $transient_dates = get_transient(self::TRANSIENT_PREFIX . $post_id);

            if (is_array($transient_dates)) {
                $this->original_dates[ $post_id ] = $transient_dates;
                delete_transient(self::TRANSIENT_PREFIX . $post_id);
            }
        }

        // Preserve the original modified dates in the data being written to the DB.
        $data['post_modified']     = $this->original_dates[ $post_id ]['post_modified'];
        $data['post_modified_gmt'] = $this->original_dates[ $post_id ]['post_modified_gmt'];

        return $data;
    }

    /**
     * Backup capture of original dates just before the database write.
     *
     * pre_post_update fires after wp_insert_post_data but immediately before
     * $wpdb->update(). If the dates were not captured by maybe_preserve_modified_date()
     * for any reason, this ensures we still have them before they are overwritten.
     *
     * @param int   $post_id Post ID.
     * @param array $data Array of unslashed post data about to be written.
     * @return void
     */
    public function capture_pre_update_date(int $post_id, array $data): void
    {
        $post_id = absint($post_id);

        if (! $post_id || isset($this->original_dates[ $post_id ])) {
            return;
        }

        $original_post = get_post($post_id);

        if ($original_post instanceof \WP_Post) {
            $this->original_dates[ $post_id ] = array(
                'post_modified'     => $original_post->post_modified,
                'post_modified_gmt' => $original_post->post_modified_gmt,
            );
        }
    }

    /**
     * Restore the original modified date after the post and meta are both saved.
     *
     * Acts as a safety net. wp_after_insert_post fires after wp_insert_post AND
     * after all save_post handlers (including meta saves) have completed.
     *
     * This catches edge cases where something modifies dates after our
     * wp_insert_post_data filter ran.
     *
     * @param int      $post_id Post ID.
     * @param \WP_Post $post Post object.
     * @param bool     $update Whether this is an update.
     * @param \WP_Post $post_before Post object before the update (WP 6.0+, nullable).
     * @return void
     */
    public function maybe_restore_date(int $post_id, \WP_Post $post, bool $update, ?\WP_Post $post_before): void
    {
        if (! $update || ! isset($this->original_dates[ $post_id ])) {
            return;
        }

        $is_frozen = $this->is_freeze_enabled($post_id);

        if (! $is_frozen) {
            // In REST context, save dates to transient before discarding.
            // A subsequent metabox POST may need them.
            if (defined('REST_REQUEST') && REST_REQUEST) {
                set_transient(
                    self::TRANSIENT_PREFIX . $post_id,
                    $this->original_dates[ $post_id ],
                    30,
                );
            }

            unset($this->original_dates[ $post_id ]);

            return;
        }

        // In non-REST context, recover true pre-save dates from transient
        // (set during Gutenberg's REST save in Request 1).
        if (! defined('REST_REQUEST') || ! REST_REQUEST) {
            $transient_dates = get_transient(self::TRANSIENT_PREFIX . $post_id);

            if (is_array($transient_dates)) {
                $this->original_dates[ $post_id ] = $transient_dates;
                delete_transient(self::TRANSIENT_PREFIX . $post_id);
            }
        }

        $frozen = $this->original_dates[ $post_id ];

        global $wpdb;

        // Use direct $wpdb->update() to bypass wp_update_post() which would
        // trigger wp_insert_post_data again causing an infinite loop.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
        $wpdb->update(
            $wpdb->posts,
            array(
                'post_modified'     => $frozen['post_modified'],
                'post_modified_gmt' => $frozen['post_modified_gmt'],
            ),
            array( 'ID' => $post_id ),
            array( '%s', '%s' ),
            array( '%d' ),
        );

        clean_post_cache($post_id);
        unset($this->original_dates[ $post_id ]);
    }

    /**
     * Capture original date before WooCommerce saves a product.
     *
     * WooCommerce CRUD bypasses wp_insert_post_data entirely when
     * doing_action('save_post') is true. This hook captures the dates
     * for pure CRUD saves that happen outside of wp_insert_post().
     *
     * @param object $product The WooCommerce product object (\WC_Product).
     * @return void
     */
    public function capture_wc_original_date(object $product): void
    {
        $post_id = $product->get_id();

        if (! $post_id || isset($this->original_dates[ $post_id ])) {
            return;
        }

        $post = get_post($post_id);

        if ($post instanceof \WP_Post) {
            $this->original_dates[ $post_id ] = array(
                'post_modified'     => $post->post_modified,
                'post_modified_gmt' => $post->post_modified_gmt,
            );
        }
    }

    /**
     * Restore the frozen modified date after WooCommerce saves a product.
     *
     * WooCommerce data store uses $wpdb->update() directly when
     * doing_action('save_post'), bypassing our wp_insert_post_data filter.
     * This hook runs after WC has written its changes and restores the frozen dates.
     *
     * @param int $product_id The product post ID.
     * @return void
     */
    public function maybe_restore_wc_date(int $product_id): void
    {
        if (! isset($this->original_dates[ $product_id ])) {
            return;
        }

        $is_frozen = $this->is_freeze_enabled($product_id);

        if (! $is_frozen) {
            unset($this->original_dates[ $product_id ]);

            return;
        }

        $frozen = $this->original_dates[ $product_id ];

        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
        $wpdb->update(
            $wpdb->posts,
            array(
                'post_modified'     => $frozen['post_modified'],
                'post_modified_gmt' => $frozen['post_modified_gmt'],
            ),
            array( 'ID' => $product_id ),
            array( '%s', '%s' ),
            array( '%d' ),
        );

        clean_post_cache($product_id);
        unset($this->original_dates[ $product_id ]);
    }

    /**
     * Check if the freeze modified date option is enabled for a post.
     *
     * For classic editor: reads from $_POST because the metabox save handler
     * (save_freeze_meta on save_post) may not have fired yet when this is called
     * from wp_insert_post_data.
     *
     * For block editor / REST API: reads from post meta, which was already
     * saved via the REST API before the post save.
     *
     * @param int $post_id Post ID.
     * @return bool Whether freeze is enabled.
     */
    private function is_freeze_enabled(int $post_id): bool
    {
        // Classic editor: our nonce is present in $_POST.
        $is_classic_editor = isset($_POST[ self::NONCE_NAME ]);

        if ($is_classic_editor) {
            $nonce = sanitize_text_field(wp_unslash($_POST[ self::NONCE_NAME ]));
            if (wp_verify_nonce($nonce, self::NONCE_ACTION)) {
                return ! empty($_POST[ self::META_KEY ]);
            }
        }

        // Block editor: the toggle travels with the post, but its meta is stored after the post.
        // The value of the request wins over the stored one, so a change applies on the same save.
        if (isset($this->rest_freeze_values[ $post_id ])) {
            $value = $this->rest_freeze_values[ $post_id ];
        } else {
            // REST API / WP-CLI / imports: read persisted meta.
            $value = get_post_meta($post_id, self::META_KEY, true);
        }

        /**
         * Filters whether the modified date should be frozen for a specific post.
         *
         * @since 1.0.0
         *
         * @param bool $is_frozen Whether the date is frozen.
         * @param int $post_id Post ID.
         */
        return (bool) apply_filters('seopulse_is_modified_date_frozen', (bool) $value, $post_id);
    }
}
?>