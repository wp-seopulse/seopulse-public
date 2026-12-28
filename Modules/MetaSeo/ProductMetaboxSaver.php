<?php

/**
 * Saves the React SEO box when the post form is submitted (`save_post`): products, and since 2.0.0 every post type of
 * the classic editor.
 *
 * The box saves as the person types, through the REST route `POST /seopulse/v1/meta-seo/{id}`. That stays the
 * way it works: it feeds the previews and the analysis. This class is the safety net behind it. Each field the
 * box sent to the REST route is also kept in a hidden field of the product form; when "Publish" or "Update" is
 * clicked, the same values reach the server with the form and are saved again, the same way. A request that was
 * lost on the way (page left, network cut, a plugin that blocks the REST API) no longer loses the edit.
 *
 * Only the fields the person touched are in the hidden field, never the defaults shown in the box: saving does
 * not freeze a default into the product (see 1.9.6).
 *
 * The values go through the REST route itself (`rest_do_request`), so the permissions, the sanitising, the
 * keyword rules and the cache clearing are the ones of the route, with no second copy to keep in step.
 *
 * @package SEOPulse
 * @since   2.0.0
 */

declare(strict_types=1);

namespace SEOPulse\Modules\MetaSeo;

if (!defined('ABSPATH')) {
    exit();
}

final class ProductMetaboxSaver
{
    /** Action of the nonce that protects the form field. */
    public const NONCE_ACTION = 'seopulse_product_seo_save';

    /** Name of the nonce field. */
    public const NONCE_FIELD = 'seopulse_product_seo_save_nonce';

    /** Name of the hidden field that carries the JSON of the fields sent to the REST route. */
    public const PAYLOAD_FIELD = 'seopulse_product_seo_payload';

    /** Id of the hidden field, read by the box's script. */
    public const PAYLOAD_ID = 'seopulse-product-seo-payload';

    /** Largest payload taken in, in bytes. Anything bigger is not something the box sends. */
    public const MAX_BYTES = 65536;

    /**
     * Registers the save.
     */
    public static function hooks(): void
    {
        // Every post type that shows the React box: the nonce of the form tells whether it was there.
        add_action('save_post', [self::class, 'save'], 20, 1);
    }

    /**
     * Prints the nonce and the hidden field inside the product form.
     */
    public static function render_fields(): void
    {
        wp_nonce_field(self::NONCE_ACTION, self::NONCE_FIELD, false);

        printf(
            '<input type="hidden" id="%1$s" name="%2$s" value="" autocomplete="off" />',
            esc_attr(self::PAYLOAD_ID),
            esc_attr(self::PAYLOAD_FIELD),
        );
    }

    /**
     * Saves the fields that came with the product form.
     *
     * @param int $post_id Product ID.
     */
    public static function save(int $post_id): void
    {
        if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) {
            return;
        }

        if (wp_is_post_revision($post_id)) {
            return;
        }

        if (
            !isset($_POST[self::NONCE_FIELD]) ||
            !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST[self::NONCE_FIELD])), self::NONCE_ACTION)
        ) {
            return;
        }

        if (!current_user_can('edit_post', $post_id)) {
            return;
        }

        if (!\SEOPulse\Core\Security\EditorAccess::can(\SEOPulse\Core\Security\EditorAccess::METABOX)) {
            return;
        }

        $data = self::read_payload();
        if ($data === []) {
            return;
        }

        self::apply($post_id, $data);
    }

    /**
     * The fields of the hidden input, or an empty list when it is missing or not what the box sends.
     *
     * @return array<string, mixed>
     */
    private static function read_payload(): array
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- read-only routing flag, or the nonce is verified by the caller.
        if (!isset($_POST[self::PAYLOAD_FIELD])) {
            return [];
        }

        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.NonceVerification.Missing -- JSON text: decoded here, then every field goes through the sanitising of the REST route. read-only routing flag, or the nonce is verified by the caller.
        $raw = wp_unslash($_POST[self::PAYLOAD_FIELD]);

        if (!is_string($raw) || $raw === '' || strlen($raw) > self::MAX_BYTES) {
            return [];
        }

        $data = json_decode($raw, true);
        if (!is_array($data)) {
            return [];
        }

        // An object, not a list: the route reads named fields.
        foreach (array_keys($data) as $key) {
            if (!is_string($key)) {
                return [];
            }
        }

        return $data;
    }

    /**
     * Sends the fields to the REST route of the box, as if the box had sent them.
     *
     * @param int                  $post_id Product ID.
     * @param array<string, mixed> $data    Fields, named like the REST route names them.
     */
    private static function apply(int $post_id, array $data): void
    {
        $request = new \WP_REST_Request('POST', '/seopulse/v1/meta-seo/' . $post_id);
        $request->set_header('content-type', 'application/json');
        $request->set_body((string) wp_json_encode($data));

        // The answer is not needed: a refused value (a keyword that is too short, say) was refused the same way
        // when the box sent it, and the person saw it then.
        rest_do_request($request);
    }
}
