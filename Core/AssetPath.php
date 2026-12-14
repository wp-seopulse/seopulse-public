<?php

/**
 * Picks the minified variant of a static asset when the build produced one.
 *
 * `assets/js/foo.js` and `assets/css/foo.css` are the readable sources. `npm run build` writes
 * `foo.min.js` / `foo.min.css` next to them. The minified file is served unless SCRIPT_DEBUG is on
 * or the file is missing (a checkout that was not built keeps working with the readable source).
 *
 * @package SEOPulse\Core
 * @since 2.1.2
 */

declare(strict_types=1);

namespace SEOPulse\Core;

if (!defined('ABSPATH')) {
    exit;
}

final class AssetPath
{
    /**
     * @param string $relative Path from the plugin root, for example `assets/js/seopulse-consent.js`.
     *
     * @return string The same path, or its `.min` variant when it exists and SCRIPT_DEBUG is off.
     */
    public static function resolve(string $relative): string
    {
        if (defined('SCRIPT_DEBUG') && SCRIPT_DEBUG) {
            return $relative;
        }

        if (1 !== preg_match('/^(.+)\.(js|css)$/', $relative, $parts) || str_ends_with($parts[1], '.min')) {
            return $relative;
        }

        $minified = $parts[1] . '.min.' . $parts[2];

        return is_readable(SEOPULSE_PLUGIN_DIR . $minified) ? $minified : $relative;
    }
}
