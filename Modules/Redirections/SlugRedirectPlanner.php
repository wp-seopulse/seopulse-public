<?php

/**
 * Decides which redirect rules a changed permalink needs (SEO-02).
 *
 * Pure logic, no database: the watcher feeds it the rules it found and applies the returned
 * operations. The plan never leaves a chain (A→B→C) nor a loop (A→B, B→A):
 *
 *  - a rule that already sends the old URL elsewhere is retargeted, not duplicated;
 *  - rules that pointed at the old URL are retargeted to the new one (flattening);
 *  - a rule whose source is the new URL (an earlier redirect the owner just reverted) is removed.
 *
 * @package SEOPulse
 * @since   1.10.0
 */

declare(strict_types=1);

namespace SEOPulse\Modules\Redirections;

if (!defined('ABSPATH')) {
    exit;
}

final class SlugRedirectPlanner
{
    /**
     * @param string                                                    $oldPath  Path of the previous permalink (with leading slash).
     * @param string                                                    $newPath  Path of the new permalink.
     * @param string                                                    $oldUrl   Previous permalink.
     * @param string                                                    $newUrl   New permalink (the destination).
     * @param list<array{id:int|string,source_url:string,target_url:string,status:string,match_type:string}> $rules Active exact rules that touch any of the four values above.
     * @return list<array{op:string,id?:int,source?:string,target?:string}>
     */
    public static function plan(string $oldPath, string $newPath, string $oldUrl, string $newUrl, array $rules): array
    {
        if ('' === $oldPath || self::norm($oldPath) === self::norm($newPath) || $oldUrl === $newUrl) {
            return [];
        }

        $ops       = [];
        $hasSource = false;

        foreach ($rules as $rule) {
            if ('active' !== ($rule['status'] ?? 'active') || 'exact' !== ($rule['match_type'] ?? 'exact')) {
                continue;
            }

            $id     = (int) $rule['id'];
            $source = self::norm((string) $rule['source_url']);
            $target = (string) $rule['target_url'];

            if ($source === self::norm($newPath)) {
                // The live URL must not redirect away (revert, or an old rule on a reused slug).
                $ops[] = ['op' => 'delete', 'id' => $id];

                continue;
            }

            if ($source === self::norm($oldPath)) {
                $hasSource = true;
                $ops[]     = ['op' => 'retarget', 'id' => $id, 'target' => $newUrl];

                continue;
            }

            if ($target === $oldUrl || self::norm($target) === self::norm($oldPath)) {
                $ops[] = ['op' => 'retarget', 'id' => $id, 'target' => $newUrl];
            }
        }

        if (!$hasSource) {
            $ops[] = ['op' => 'create', 'source' => $oldPath, 'target' => $newUrl];
        }

        return $ops;
    }

    private static function norm(string $path): string
    {
        return '/' . trim($path, '/');
    }
}
