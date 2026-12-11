<?php

/**
 * Deactivating the SEO plugin a site was just imported from.
 *
 * Two SEO plugins print the same tags, so once the import is done the old one should go.
 * Deactivating does not delete anything: its data stays in the database and the plugin can be
 * turned back on from the Plugins screen. A plugin activated for the whole network cannot be
 * deactivated from a single site, so it is left alone and reported.
 *
 * Pure: the controller does the WordPress calls.
 *
 * @package SEOPulse\Admin\SetupWizard
 * @since 2.1.0
 */

declare(strict_types=1);

namespace SEOPulse\Admin\SetupWizard;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Decides which plugin files can be deactivated from the wizard.
 */
final class SeoPluginDeactivation
{
    /**
     * Splits the active plugin files into those that can be deactivated here and those that
     * are network-activated.
     *
     * @param list<string> $active  Active plugin files of the source plugin.
     * @param list<string> $network Plugin files that are active for the whole network.
     * @return array{deactivate: list<string>, network: list<string>}
     */
    public static function split(array $active, array $network): array
    {
        $active  = array_values(array_unique($active));
        $network = array_values(array_intersect($active, $network));

        return [
            'deactivate' => array_values(array_diff($active, $network)),
            'network'    => $network,
        ];
    }
}
