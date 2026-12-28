<?php

/**
 * Safe rename of a media file.
 *
 * What a rename touches, and why it can be undone:
 *  - every file of the media (original, "-scaled" copy, each size) is renamed on disk, nothing is left behind;
 *  - the media record and its metadata point to the new names;
 *  - every address found in content, custom fields (page builders included) and options is rewritten,
 *    JSON and serialized values understood;
 *  - the old addresses get a 301 redirect when the Redirections module is on;
 *  - a journal entry keeps what is needed to put everything back.
 *
 * A media can be kept out of renames with its "Keep this file name" option.
 *
 * @package SEOPulse\Services
 * @since 2.1.1
 */

declare(strict_types=1);

namespace SEOPulse\Services;

if (!defined('ABSPATH')) {
    exit();
}

/**
 * ImageRenamer class
 */
class ImageRenamer
{
    public const LOG_OPTION = 'seopulse_image_rename_log';

    public const LOG_LIMIT = 50;

    /** Media option: never rename this file. */
    public const META_NO_RENAME = ImageMediaOptions::NO_RENAME;

    /**
     * What a rename would do, without doing it.
     *
     * @return array{attachment_id: int, old_base: string, new_base: string, files: array<int, array{old: string,
     *     new: string}>, map: array<string, string>}|\WP_Error
     */
    public function plan(int $attachment_id, string $new_base)
    {
        if ($this->meta($attachment_id, self::META_NO_RENAME) !== '') {
            return new \WP_Error('seopulse_rename_locked', 'This image is set to keep its file name.');
        }

        $new_base = $this->clean_base($new_base);

        if ($new_base === '') {
            return new \WP_Error('seopulse_rename_name', 'The new file name is empty.');
        }

        $relative = $this->attached_file($attachment_id);

        if ($relative === '') {
            return new \WP_Error('seopulse_rename_missing', 'This media has no file.');
        }

        $uploads = $this->uploads();
        $dir = dirname($relative) === '.' ? '' : dirname($relative) . '/';
        $abs_dir = rtrim($uploads['basedir'], '/') . '/' . $dir;
        $filename = basename($relative);
        $ext = strtolower((string) pathinfo($filename, PATHINFO_EXTENSION));
        $old_main = (string) pathinfo($filename, PATHINFO_FILENAME);
        $scaled = str_ends_with($old_main, '-scaled');
        $old_root = $scaled ? substr($old_main, 0, -7) : $old_main;
        $new_main = $new_base . ($scaled ? '-scaled' : '');

        if (!$this->file_exists($abs_dir . $filename)) {
            return new \WP_Error('seopulse_rename_missing', 'The file is not on the disk.');
        }

        if ($old_main === $new_main) {
            return new \WP_Error('seopulse_rename_same', 'The file already has this name.');
        }

        // Every file that belongs to the media: the ones in the metadata and any sibling on the disk
        $names = [$filename => true];
        $meta = $this->metadata($attachment_id);

        if (!empty($meta['original_image']) && is_string($meta['original_image'])) {
            $names[basename($meta['original_image'])] = true;
        }

        foreach (is_array($meta['sizes'] ?? null) ? $meta['sizes'] : [] as $size) {
            if (is_array($size) && !empty($size['file'])) {
                $names[basename((string) $size['file'])] = true;
            }
        }

        $sibling =
            '/^(?:' .
            preg_quote($old_main, '/') .
            '|' .
            preg_quote($old_root, '/') .
            ')(?:-\d+x\d+)?\.' .
            preg_quote($ext, '/') .
            '(?:\.(?:webp|avif))?$/i';
        $sibling_alt =
            '/^(?:' .
            preg_quote($old_main, '/') .
            '|' .
            preg_quote($old_root, '/') .
            ')(?:-\d+x\d+)?\.(?:webp|avif)$/i';

        foreach ($this->list_files($abs_dir) as $candidate) {
            if (preg_match($sibling, $candidate) || preg_match($sibling_alt, $candidate)) {
                $names[$candidate] = true;
            }
        }

        $files = [];
        $map = [];

        foreach (array_keys($names) as $name) {
            $name = (string) $name;

            if (!$this->file_exists($abs_dir . $name)) {
                continue;
            }

            $new_name = $this->new_name($name, $old_main, $new_main, $old_root, $new_base);

            if ($new_name === null) {
                continue;
            }

            if ($this->file_exists($abs_dir . $new_name)) {
                return new \WP_Error('seopulse_rename_exists', sprintf('A file named %s already exists.', $new_name));
            }

            $files[] = ['old' => $dir . $name, 'new' => $dir . $new_name];

            $map[$uploads['path'] . '/' . $dir . $name] = $uploads['path'] . '/' . $dir . $new_name;
        }

        if ($files === []) {
            return new \WP_Error('seopulse_rename_missing', 'No file to rename.');
        }

        return [
            'attachment_id' => $attachment_id,
            'old_base' => $old_main,
            'new_base' => $new_main,
            'files' => $files,
            'map' => $map,
        ];
    }

    /**
     * The plan plus what a rename would rewrite in the database.
     *
     * @return array<string, mixed>|\WP_Error
     */
    public function preview(int $attachment_id, string $new_base)
    {
        $plan = $this->plan($attachment_id, $new_base);

        if ($plan instanceof \WP_Error) {
            return $plan;
        }

        $plan['references'] = $this->store()->rewrite($plan['map'], false);
        $plan['redirects'] = $this->redirects_available();

        return $plan;
    }

    /**
     * A new file name for a media, from the same rules as the rename on upload, free on the disk.
     *
     * @return string|\WP_Error Name without extension
     */
    public function suggest(int $attachment_id)
    {
        $relative = $this->attached_file($attachment_id);

        if ($relative === '') {
            return new \WP_Error('seopulse_rename_missing', 'This media has no file.');
        }

        $base = $this->suggest_base($attachment_id, (string) pathinfo($relative, PATHINFO_FILENAME));

        // First free name: the plan refuses a name that is already taken
        for ($i = 0; $i < 30; ++$i) {
            $candidate = $i === 0 ? $base : $base . '-' . ($i + 1);
            $plan = $this->plan($attachment_id, $candidate);

            if (!($plan instanceof \WP_Error) || $plan->get_error_code() !== 'seopulse_rename_exists') {
                return $plan instanceof \WP_Error ? $plan : $candidate;
            }
        }

        return new \WP_Error('seopulse_rename_exists', 'No free file name found.');
    }

    /**
     * Renames the media and everything that points to it.
     *
     * @return array<string, mixed>|\WP_Error The journal entry
     */
    public function rename(int $attachment_id, string $new_base, bool $redirect = true)
    {
        $plan = $this->plan($attachment_id, $new_base);

        if ($plan instanceof \WP_Error) {
            return $plan;
        }

        $uploads = $this->uploads();
        $old_rel = $this->attached_file($attachment_id);
        $old_meta = $this->metadata($attachment_id);
        $moved = [];

        // 1. Files
        foreach ($plan['files'] as $file) {
            $from = rtrim($uploads['basedir'], '/') . '/' . $file['old'];
            $to = rtrim($uploads['basedir'], '/') . '/' . $file['new'];

            if (!$this->move($from, $to)) {
                $this->move_back($moved, $uploads['basedir']);

                return new \WP_Error(
                    'seopulse_rename_move',
                    sprintf('The file %s could not be renamed. Nothing was changed.', $file['old']),
                );
            }

            $moved[] = $file;
        }

        // 2. The media record
        $main_old = basename($old_rel);
        $new_rel = $old_rel;
        $new_meta = $old_meta;
        $rename_of = [];

        foreach ($plan['files'] as $file) {
            $rename_of[basename($file['old'])] = basename($file['new']);
        }

        if (isset($rename_of[$main_old])) {
            $new_rel = (dirname($old_rel) === '.' ? '' : dirname($old_rel) . '/') . $rename_of[$main_old];
        }

        if (isset($new_meta['file']) && is_string($new_meta['file'])) {
            $new_meta['file'] = $new_rel;
        }

        if (!empty($new_meta['original_image']) && isset($rename_of[(string) $new_meta['original_image']])) {
            $new_meta['original_image'] = $rename_of[(string) $new_meta['original_image']];
        }

        foreach (is_array($new_meta['sizes'] ?? null) ? $new_meta['sizes'] : [] as $key => $size) {
            if (is_array($size) && isset($size['file'], $rename_of[(string) $size['file']])) {
                $new_meta['sizes'][$key]['file'] = $rename_of[(string) $size['file']];
            }
        }

        $this->save_attachment($attachment_id, $new_rel, $new_meta);

        // 3. Addresses in content, custom fields and options
        $replaced = $this->store()->rewrite($plan['map'], true);

        // 4. Redirects from the old addresses
        $redirects = [];

        if ($redirect) {
            foreach ($plan['map'] as $old => $new) {
                $id = $this->create_redirect($old, $uploads['host'] . $new);

                if ($id) {
                    $redirects[] = (int) $id;
                }
            }
        }

        $this->after_change($attachment_id);

        $entry = [
            'id' => 0,
            'time' => $this->now(),
            'user' => $this->user_id(),
            'attachment_id' => $attachment_id,
            'old_base' => $plan['old_base'],
            'new_base' => $plan['new_base'],
            'files' => $plan['files'],
            'map' => $plan['map'],
            'old_file' => $old_rel,
            'old_meta' => $old_meta,
            'replaced' => [
                'posts' => $replaced['posts']['rows'],
                'postmeta' => $replaced['postmeta']['rows'],
                'options' => $replaced['options']['rows'],
            ],
            'redirects' => $redirects,
            'undone' => 0,
        ];

        $entry['id'] = $this->log_add($entry);

        return $entry;
    }

    /**
     * Puts everything of one rename back: files, record, addresses, redirects.
     *
     * @return array<string, mixed>|\WP_Error The entry, marked undone
     */
    public function undo(int $entry_id)
    {
        $log = $this->log_load();
        $entry = null;

        foreach ($log['entries'] as $item) {
            if ((int) $item['id'] === $entry_id) {
                $entry = $item;
                break;
            }
        }

        if ($entry === null) {
            return new \WP_Error('seopulse_undo_missing', 'This rename is no longer in the journal.');
        }

        if (!empty($entry['undone'])) {
            return new \WP_Error('seopulse_undo_done', 'This rename was already undone.');
        }

        $uploads = $this->uploads();
        $base = rtrim($uploads['basedir'], '/') . '/';

        // Check first: every renamed file is there and no old name was taken since
        foreach ($entry['files'] as $file) {
            if (!$this->file_exists($base . $file['new'])) {
                return new \WP_Error(
                    'seopulse_undo_missing_file',
                    sprintf('The file %s is no longer there.', $file['new']),
                );
            }

            if ($this->file_exists($base . $file['old'])) {
                return new \WP_Error(
                    'seopulse_undo_taken',
                    sprintf('The name %s is used by another file.', $file['old']),
                );
            }
        }

        $moved = [];

        foreach ($entry['files'] as $file) {
            if (!$this->move($base . $file['new'], $base . $file['old'])) {
                foreach ($moved as $done) {
                    $this->move($base . $done['old'], $base . $done['new']);
                }

                return new \WP_Error('seopulse_undo_move', 'A file could not be moved back. Nothing was changed.');
            }

            $moved[] = $file;
        }

        $this->save_attachment((int) $entry['attachment_id'], (string) $entry['old_file'], (array) $entry['old_meta']);
        $this->store()->rewrite(array_flip((array) $entry['map']), true);

        foreach ((array) $entry['redirects'] as $redirect_id) {
            $this->delete_redirect((int) $redirect_id);
        }

        $this->after_change((int) $entry['attachment_id']);

        $entry['undone'] = $this->now();
        $this->log_replace($entry);

        return $entry;
    }

    /**
     * The journal, newest first.
     *
     * @return array<int, array<string, mixed>>
     */
    public function log(): array
    {
        return array_reverse($this->log_load()['entries']);
    }

    // ──────────────────────────────────────────────
    // NAMES
    // ──────────────────────────────────────────────

    /**
     * New name of one file of the media, or null when it is not one of its files.
     */
    private function new_name(
        string $name,
        string $old_main,
        string $new_main,
        string $old_root,
        string $new_root,
    ): ?string {
        // The longer start first: "pic-scaled-300x200.jpg" belongs to "pic-scaled", not to "pic"
        foreach ([[$old_main, $new_main], [$old_root, $new_root]] as [$old, $new]) {
            if (
                $name === $old ||
                str_starts_with($name, $old . '.') ||
                preg_match('/^' . preg_quote($old, '/') . '-\d+x\d+\./', $name)
            ) {
                return $new . substr($name, strlen($old));
            }
        }

        return null;
    }

    private function clean_base(string $base): string
    {
        $base = strtolower(trim($base));
        $base = (string) preg_replace('/\.[a-z0-9]{2,5}$/', '', $base);
        $base = (string) preg_replace('/[^a-z0-9\-]+/', '-', $base);
        $base = (string) preg_replace('/-+/', '-', $base);

        return trim($base, '-');
    }

    protected function suggest_base(int $attachment_id, string $current): string
    {
        $filler = new ImageAltFiller();
        $post = get_post($attachment_id);
        $parent = $post instanceof \WP_Post && $post->post_parent > 0 ? get_post($post->post_parent) : null;

        return $filler->build_base_slug($current, $parent instanceof \WP_Post ? $parent : null);
    }

    // ──────────────────────────────────────────────
    // JOURNAL
    // ──────────────────────────────────────────────

    /**
     * @return array{next: int, entries: array<int, array<string, mixed>>}
     */
    private function log_load(): array
    {
        $log = get_option(self::LOG_OPTION, []);

        if (!is_array($log)) {
            $log = [];
        }

        return [
            'next' => max(1, (int) ($log['next'] ?? 1)),
            'entries' => array_values(is_array($log['entries'] ?? null) ? $log['entries'] : []),
        ];
    }

    /**
     * @param array<string, mixed> $entry
     */
    private function log_add(array $entry): int
    {
        $log = $this->log_load();
        $entry['id'] = $log['next'];

        $log['entries'][] = $entry;
        $log['next'] = $entry['id'] + 1;
        $log['entries'] = array_slice($log['entries'], -self::LOG_LIMIT);

        // Not autoloaded: only the Diagnostic reads it
        update_option(self::LOG_OPTION, $log, false);

        return (int) $entry['id'];
    }

    /**
     * @param array<string, mixed> $entry
     */
    private function log_replace(array $entry): void
    {
        $log = $this->log_load();

        foreach ($log['entries'] as $i => $item) {
            if ((int) $item['id'] === (int) $entry['id']) {
                $log['entries'][$i] = $entry;
            }
        }

        update_option(self::LOG_OPTION, $log, false);
    }

    /**
     * @param array<int, array{old: string, new: string}> $moved
     */
    private function move_back(array $moved, string $basedir): void
    {
        $base = rtrim($basedir, '/') . '/';

        foreach (array_reverse($moved) as $file) {
            $this->move($base . $file['new'], $base . $file['old']);
        }
    }

    // ──────────────────────────────────────────────
    // WORDPRESS AND DISK (replaced in tests)
    // ──────────────────────────────────────────────

    protected function store(): ImageReferenceStore
    {
        return new ImageReferenceStore();
    }

    /**
     * @return array{basedir: string, baseurl: string, path: string, host: string}
     */
    protected function uploads(): array
    {
        $uploads = wp_get_upload_dir();
        $baseurl = (string) ($uploads['baseurl'] ?? '');
        $path = '/' . trim((string) parse_url($baseurl, PHP_URL_PATH), '/');
        $host = rtrim(substr($baseurl, 0, strlen($baseurl) - strlen($path)), '/');

        return [
            'basedir' => (string) ($uploads['basedir'] ?? ''),
            'baseurl' => $baseurl,
            'path' => $path === '/' ? '' : $path,
            'host' => $host,
        ];
    }

    protected function attached_file(int $attachment_id): string
    {
        return (string) get_post_meta($attachment_id, '_wp_attached_file', true);
    }

    /**
     * @return array<string, mixed>
     */
    protected function metadata(int $attachment_id): array
    {
        $meta = wp_get_attachment_metadata($attachment_id);

        return is_array($meta) ? $meta : [];
    }

    protected function meta(int $attachment_id, string $key): string
    {
        return (string) get_post_meta($attachment_id, $key, true);
    }

    /**
     * @param array<string, mixed> $metadata
     */
    protected function save_attachment(int $attachment_id, string $relative, array $metadata): void
    {
        update_post_meta($attachment_id, '_wp_attached_file', $relative);

        if ($metadata !== []) {
            wp_update_attachment_metadata($attachment_id, $metadata);
        }
    }

    protected function after_change(int $attachment_id): void
    {
        clean_post_cache($attachment_id);
        ImageAltFiller::bump_generation();
    }

    protected function file_exists(string $absolute): bool
    {
        return is_file($absolute);
    }

    /**
     * @return array<int, string>
     */
    protected function list_files(string $absolute_dir): array
    {
        // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a missing folder is an empty list
        $names = @scandir($absolute_dir);

        return is_array($names) ? array_values(array_diff($names, ['.', '..'])) : [];
    }

    protected function move(string $from, string $to): bool
    {
        // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename -- same folder, the result is checked
        return @rename($from, $to);
    }

    protected function now(): int
    {
        return time();
    }

    protected function user_id(): int
    {
        return function_exists('get_current_user_id') ? (int) get_current_user_id() : 0;
    }

    protected function redirects_available(): bool
    {
        return class_exists('SEOPulse\\Modules\\Redirections\\RedirectRepository') &&
            \SEOPulse\Core\Module\ModuleManager::instance()->isModuleEnabled('redirections') &&
            (new \SEOPulse\Modules\Redirections\RedirectRepository())->tableExists();
    }

    /**
     * @return int|false Redirect ID
     */
    protected function create_redirect(string $source_path, string $target_url)
    {
        if (!$this->redirects_available()) {
            return false;
        }

        return (new \SEOPulse\Modules\Redirections\RedirectRepository())->create([
            'source_url' => $source_path,
            'target_url' => $target_url,
            'redirect_type' => 301,
            'match_type' => 'exact',
            'group_name' => 'Images',
            'description' => 'Image renamed',
        ]);
    }

    protected function delete_redirect(int $redirect_id): void
    {
        if ($this->redirects_available()) {
            (new \SEOPulse\Modules\Redirections\RedirectRepository())->delete($redirect_id);
        }
    }
}
