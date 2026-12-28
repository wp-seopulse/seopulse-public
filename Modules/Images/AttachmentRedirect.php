<?php

/**
 * Attachment page redirect.
 *
 * An attachment page has no content of its own. When "Redirect attachment pages" is on, the visitor goes
 * to the published parent post, or to the file when there is no public parent (or when "Redirect to the
 * file" is on). The two switches stay in the Tools preferences; the Images page changes them through the
 * same Preferences class, so nothing is copied.
 *
 * @package SEOPulse\Modules\Images
 * @since 2.1.1
 */

declare(strict_types=1);

namespace SEOPulse\Modules\Images;

if (!defined('ABSPATH')) {
    exit();
}

use SEOPulse\Core\Contracts\ExecuteHooks;
use SEOPulse\Core\Settings\Preferences;

/**
 * AttachmentRedirect class
 */
final class AttachmentRedirect implements ExecuteHooks
{
    /**
     * {@inheritDoc}
     */
    public function hooks(): void
    {
        // Same moment and priority as the archive redirects it replaces
        add_action('template_redirect', [$this, 'maybeRedirect'], 1);
    }

    /**
     * Sends an attachment page away when the redirect is on.
     */
    public function maybeRedirect(): void
    {
        if (is_admin() || wp_doing_ajax() || wp_doing_cron() || !is_attachment()) {
            return;
        }

        if (!get_option(Preferences::ATTACHMENT_REDIRECT_OPTION, false)) {
            return;
        }

        $attachment = get_queried_object();

        if (!($attachment instanceof \WP_Post)) {
            return;
        }

        $target = $this->target($attachment);

        if ('' === $target) {
            return;
        }

        // The target is the site's own permalink or media URL (possibly on a CDN host that
        // wp_safe_redirect() would refuse), never visitor input.
        // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect
        wp_redirect(esc_url_raw($target), 301, 'SEOPulse');
        exit();
    }

    /**
     * Where an attachment page redirects: the published parent post, else the file itself
     * (always the file when "Redirect to the file" is on).
     *
     * @param \WP_Post $attachment The attachment.
     * @return string URL, or '' to leave the page alone.
     */
    public function target(\WP_Post $attachment): string
    {
        $target = '';
        $parent = (int) $attachment->post_parent;

        // "Redirect to the file" comes first: the parent post is not used
        if (
            !get_option(Preferences::ATTACHMENT_FILE_REDIRECT_OPTION, false) &&
            $parent > 0 &&
            'publish' === get_post_status($parent)
        ) {
            $target = (string) get_permalink($parent);
        }

        if ('' === $target) {
            $target = (string) wp_get_attachment_url($attachment->ID);
        }

        /**
         * Filters where an attachment page redirects. Return '' to leave the page alone.
         *
         * @since 1.9.5
         * @param string $target Parent permalink, or file URL.
         * @param \WP_Post $attachment The attachment.
         */
        return (string) apply_filters('seopulse_attachment_redirect_url', $target, $attachment);
    }
}
