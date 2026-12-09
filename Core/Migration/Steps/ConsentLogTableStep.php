<?php

/**
 * Upgrade step 6.
 *
 * @package SEOPulse\Core\Migration\Steps
 * @since 1.9.5
 */

declare(strict_types=1);

namespace SEOPulse\Core\Migration\Steps;

use SEOPulse\Core\Migration\MigrationStep;
use SEOPulse\Modules\Analytics\ConsentLog;

if (!defined('ABSPATH')) {
    exit;
}

/** Creates the consent log table (ANA-01). */
final class ConsentLogTableStep implements MigrationStep
{
    public function number(): int
    {
        return 6;
    }

    public function description(): string
    {
        return 'Consent log table';
    }

    public function run(): bool
    {
        ConsentLog::createTable();

        return true;
    }
}
