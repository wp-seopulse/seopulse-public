<?php

/**
 * Upgrade step 5.
 *
 * @package SEOPulse\Core\Migration\Steps
 * @since 1.9.5
 */

declare(strict_types=1);

namespace SEOPulse\Core\Migration\Steps;

use SEOPulse\Core\Compat\ConflictGuard;
use SEOPulse\Core\Migration\MigrationStep;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Stores the default conflict mode (autoloaded), so reading it never costs a
 * query for a missing option on sites where another SEO plugin is active.
 */
final class ConflictModeDefaultStep implements MigrationStep
{
    public function number(): int
    {
        return 5;
    }

    public function description(): string
    {
        return 'Store the default conflict mode';
    }

    public function run(): bool
    {
        // No-op when the option already exists (a choice made by the user is never overwritten).
        add_option(ConflictGuard::MODE_OPTION, ConflictGuard::MODE_DEFER, '', 'yes');

        return true;
    }
}
