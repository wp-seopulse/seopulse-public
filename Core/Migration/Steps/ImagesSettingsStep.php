<?php

/**
 * Upgrade step 7.
 *
 * @package SEOPulse\Core\Migration\Steps
 * @since 2.1.1
 */

declare(strict_types=1);

namespace SEOPulse\Core\Migration\Steps;

use SEOPulse\Core\Constants\Options;
use SEOPulse\Core\Migration\MigrationStep;
use SEOPulse\Services\ImageSettings;

if (!defined('ABSPATH')) {
    exit();
}

/**
 * Image SEO moves out of Meta SEO: one option for its settings, and the new "images" module follows the
 * state of Meta SEO (a site that turned Meta SEO off keeps Image SEO off).
 *
 * Safe to run again: nothing already migrated is changed.
 */
final class ImagesSettingsStep implements MigrationStep
{
    public function number(): int
    {
        return 7;
    }

    public function description(): string
    {
        return 'Image SEO settings and module';
    }

    public function run(): bool
    {
        ImageSettings::migrate();

        $states = get_option(Options::MODULES_ENABLED, []);

        if (
            is_array($states) &&
            array_key_exists('meta_seo', $states) &&
            !$states['meta_seo'] &&
            !array_key_exists('images', $states)
        ) {
            $states['images'] = false;
            update_option(Options::MODULES_ENABLED, $states);
        }

        return true;
    }
}
