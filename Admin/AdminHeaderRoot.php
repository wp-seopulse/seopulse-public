<?php

/**
 * Mount point of the React admin header.
 *
 * Shared by every SEOPulse admin page, including add-ons (SEOPulse PRO).
 *
 * @package SEOPulse\Admin
 * @since 1.9.5
 */

declare(strict_types=1);

namespace SEOPulse\Admin;

if (!defined('ABSPATH')) {
    exit();
}

/**
 * AdminHeaderRoot class
 */
final class AdminHeaderRoot
{
    /**
     * Outputs the #seopulse-admin-header-root container read by the header SPA
     * (data-page-title for the breadcrumb, data-dashboard-url for the home link).
     *
     * @param string $page_title Title shown in the breadcrumb. Defaults to "Dashboard".
     * @return void
     */
    public static function render(string $page_title = ''): void
    {
        printf(
            '<div class="seopulse-admin-header-wrapper"><div id="seopulse-admin-header-root" '
                . 'data-page-title="%s" data-dashboard-url="%s"></div></div>',
            esc_attr($page_title !== '' ? $page_title : __('Dashboard', 'seopulse')),
            esc_url(admin_url('admin.php?page=seopulse')),
        );
    }
}
