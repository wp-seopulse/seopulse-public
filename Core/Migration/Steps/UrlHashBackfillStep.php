<?php

/**
 * Upgrade step 3.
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

use SEOPulse\Core\Database\UrlHashSchema;

/** Fills url_hash on existing rows, in bounded slices across requests. */
final class UrlHashBackfillStep implements MigrationStep
{
    public function number(): int
    {
        return 3;
    }

    public function description(): string
    {
        return 'Backfill url_hash on existing rows';
    }

    public function run(): bool
    {
        UrlHashSchema::backfill();

        return 'done' === get_option(UrlHashSchema::BACKFILL_OPTION, '');
    }
}
