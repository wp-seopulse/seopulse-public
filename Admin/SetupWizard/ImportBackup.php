<?php

/**
 * Backup taken before an import from another SEO plugin, as the setup wizard sees it.
 *
 * `MigrationController` saves the plugin options in one option (`Options::CONFIG_BACKUP`) before
 * the first batch. This class reads that backup to offer "restore the settings saved before the
 * import". Only the exportable options are in the backup: post meta (titles, descriptions,
 * keywords) imported on posts is not, and a restore does not undo it. The backup has a single
 * slot, so a later import, reset or configuration import replaces it.
 *
 * Pure: the callers read and write the options.
 *
 * @package SEOPulse\Admin\SetupWizard
 * @since 2.1.0
 */

declare(strict_types=1);

namespace SEOPulse\Admin\SetupWizard;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Reads the pre-import backup.
 */
final class ImportBackup
{
    /**
     * Reason `MigrationController` gives to its backup. Any other backup (configuration file,
     * reset, CLI, a previous restore) is not offered by the wizard: it is not "before the import".
     */
    public const REASON = 'pre_migration';

    /**
     * What the wizard says about the backup, or null when there is nothing it can restore.
     *
     * @param mixed $backup Value of the backup option.
     * @return array{at: string, modules: list<string>}|null
     */
    public static function describe(mixed $backup): ?array
    {
        if (!is_array($backup) || ($backup['backup_reason'] ?? null) !== self::REASON) {
            return null;
        }

        $modules = self::modules($backup);

        if ($modules === []) {
            return null;
        }

        return [
            'at'      => is_string($backup['backup_at'] ?? null) ? $backup['backup_at'] : '',
            'modules' => array_keys($modules),
        ];
    }

    /**
     * The modules to put back: known ones, each with its saved values.
     *
     * @param mixed                 $backup     Value of the backup option.
     * @param array<string, string> $exportable Module key => option name, as the plugin exports them.
     * @return array<string, array<string, mixed>> Module key => values.
     */
    public static function plan(mixed $backup, array $exportable): array
    {
        if (!is_array($backup) || ($backup['backup_reason'] ?? null) !== self::REASON) {
            return [];
        }

        return array_intersect_key(self::modules($backup), $exportable);
    }

    /**
     * @param array<mixed> $backup
     * @return array<string, array<string, mixed>>
     */
    private static function modules(array $backup): array
    {
        $modules = [];

        foreach ((array) ($backup['modules'] ?? []) as $key => $values) {
            if (is_string($key) && is_array($values)) {
                $modules[ $key ] = $values;
            }
        }

        return $modules;
    }
}
