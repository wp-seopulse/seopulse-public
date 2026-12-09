<?php

/**
 * Identity card of an add-on (contract v1).
 *
 * @package SEOPulse
 * @since   1.10.0
 */

declare(strict_types=1);

namespace SEOPulse\Core\Addon;

if (!defined('ABSPATH')) {
    exit;
}

final class AddonDescriptor
{
    /**
     * @param string $slug     Unique lowercase identifier ("pro", "woo-bridge"...). Letters, digits, "-" and "_".
     * @param string $name     Human-readable name, used in admin notices.
     * @param string $version  Add-on version.
     * @param int    $contract Add-on contract version the add-on was written for (currently 1).
     * @param string $minCore  Lowest SEOPulse version the add-on works with ("" = any).
     * @param string $minPhp   Lowest PHP version the add-on works with ("" = any).
     */
    public function __construct(
        public readonly string $slug,
        public readonly string $name,
        public readonly string $version,
        public readonly int $contract = 1,
        public readonly string $minCore = '',
        public readonly string $minPhp = '',
    ) {
    }
}
