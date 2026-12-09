<?php

/**
 * Upgrade step 1.
 *
 * @package SEOPulse\Core\Migration\Steps
 * @since 1.9.5
 */

declare(strict_types=1);

namespace SEOPulse\Core\Migration\Steps;

use SEOPulse\Core\Migration\MigrationStep;

if (!defined('ABSPATH')) {
    exit;
}

/** Creates or completes the redirect, 404 and indexing tables (dbDelta), imports legacy option data. */
final class CreateCoreTables implements MigrationStep
{
    public function number(): int
    {
        return 1;
    }

    public function description(): string
    {
        return 'Create or complete the core SQL tables';
    }

    public function run(): bool
    {
        \SEOPulse\Core\Installer::ensureTables();

        return true;
    }
}
