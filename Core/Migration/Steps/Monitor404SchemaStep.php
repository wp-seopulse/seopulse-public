<?php

/**
 * Upgrade step 4.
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

use SEOPulse\Modules\Monitor404\Monitor404Database;

/** Extends the 404 table with Monitor columns and creates the stats table. */
final class Monitor404SchemaStep implements MigrationStep
{
    public function number(): int
    {
        return 4;
    }

    public function description(): string
    {
        return '404 Monitor columns and stats table';
    }

    public function run(): bool
    {
        Monitor404Database::migrate();

        return true;
    }
}
