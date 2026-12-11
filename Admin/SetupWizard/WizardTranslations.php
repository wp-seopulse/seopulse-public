<?php

/**
 * Translations of the wizard's lazy-loaded steps.
 *
 * WordPress loads one translation file per script handle: the one of `setup-wizard.js`.
 * The Local SEO and Summary steps are separate chunks, so their strings are extracted into
 * the files of those chunks, which WordPress would never read. This merges them into what
 * the wizard receives.
 *
 * @package SEOPulse\Admin\SetupWizard
 * @since 2.1.0
 */

declare(strict_types=1);

namespace SEOPulse\Admin\SetupWizard;

if (!defined('ABSPATH')) {
    exit;
}

final class WizardTranslations
{
    public const HANDLE = 'seopulse-setup-wizard';

    public const DOMAIN = 'seopulse';

    /** Chunk names given with `webpackChunkName` in SetupWizard.tsx; the files are `assets/build/<name>.js`. */
    public const CHUNKS = ['setup-wizard-local-seo', 'setup-wizard-summary'];

    public function hooks(): void
    {
        add_filter('load_script_translations', [$this, 'filter'], 10, 4);
    }

    /**
     * @param mixed  $translations JSON of the handle's translation file, or false.
     * @param string $file         Path of that file.
     * @param string $handle       Script handle.
     * @param string $domain       Text domain.
     * @return mixed
     */
    public function filter($translations, $file, $handle, $domain)
    {
        if (self::HANDLE !== $handle || self::DOMAIN !== $domain || !is_string($translations) || '' === $translations) {
            return $translations;
        }

        // languages/seopulse-fr_FR-<md5 of the script path>.json → languages/seopulse-fr_FR
        $prefix = preg_replace('/-[a-f0-9]{32}\.json$/', '', (string) $file);
        if (!is_string($prefix) || $prefix === (string) $file) {
            return $translations;
        }

        $extra = [];
        foreach (self::CHUNKS as $chunk) {
            $path = $prefix . '-' . md5('assets/build/' . $chunk . '.js') . '.json';
            if (is_readable($path)) {
                $extra[] = (string) file_get_contents($path);
            }
        }

        return self::merge($translations, $extra);
    }

    /**
     * Adds the messages of the chunk files to the main file's. The main file wins on a conflict.
     *
     * @param string       $main   JSON of the main translation file.
     * @param list<string> $chunks JSON of the chunk files.
     */
    public static function merge(string $main, array $chunks): string
    {
        $data = json_decode($main, true);
        if (!is_array($data) || !isset($data['locale_data']) || !is_array($data['locale_data'])) {
            return $main;
        }

        $domain = array_key_first($data['locale_data']) ?? self::DOMAIN;
        $merged = is_array($data['locale_data'][ $domain ] ?? null) ? $data['locale_data'][ $domain ] : [];

        foreach ($chunks as $json) {
            $chunk = json_decode($json, true);
            $block = is_array($chunk) ? ($chunk['locale_data'][ $domain ] ?? $chunk['locale_data'][ self::DOMAIN ] ?? null) : null;
            if (!is_array($block)) {
                continue;
            }
            foreach ($block as $key => $value) {
                if ('' === $key) {
                    continue; // The header describes the file, not a message.
                }
                if (!array_key_exists($key, $merged)) {
                    $merged[ $key ] = $value;
                }
            }
        }

        $data['locale_data'][ $domain ] = $merged;

        $encoded = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return false === $encoded ? $main : $encoded;
    }
}
