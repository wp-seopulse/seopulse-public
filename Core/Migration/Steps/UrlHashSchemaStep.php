<?php

/**
 * Upgrade step 2.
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

use SEOPulse\Core\Database\UrlHash;
use SEOPulse\Core\Database\UrlHashSchema;

/** Adds url_hash + its index to existing tables. */
final class UrlHashSchemaStep implements MigrationStep
{
    public function number(): int
    {
        return 2;
    }

    public function description(): string
    {
        return 'Add the url_hash column and index';
    }

    public function run(): bool
    {
        UrlHashSchema::upgradeSchema();

        if (!UrlHash::isReady()) {
            throw new \RuntimeException('url_hash schema is incomplete (table missing or ALTER refused).');
        }

        return true;
    }
}
