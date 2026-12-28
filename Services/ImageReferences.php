<?php

/**
 * Finds the media a piece of text points to, and rewrites file addresses inside stored values.
 *
 * Pure functions, no database: the usage scan and the safe rename build on them.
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
 * ImageReferences class
 */
final class ImageReferences
{
    private const IMAGE_EXTENSIONS = 'jpe?g|png|gif|webp|avif|svg|bmp|tiff?|ico|heic';

    /** Keys of block attributes and widget data that hold media IDs. */
    private const ID_KEYS = [
        'id',
        'ids',
        'mediaid',
        'imageid',
        'attachmentid',
        'attachment_id',
        'image_id',
        'backgroundimageid',
        'logoid',
    ];

    /**
     * Media IDs and upload files mentioned in a text (post content, option, custom field).
     *
     * `files` are candidate paths relative to the uploads folder: a resized address (`pic-300x200.jpg`)
     * also gives the original (`pic.jpg`) and the scaled one (`pic-scaled.jpg`).
     *
     * @param string $text Any stored text, JSON and serialized values included
     * @param string $uploadsBaseUrl Address of the uploads folder (https://example.com/wp-content/uploads)
     *
     * @return array{ids: array<int, int>, files: array<int, string>}
     */
    public static function extract(string $text, string $uploadsBaseUrl): array
    {
        if ($text === '') {
            return ['ids' => [], 'files' => []];
        }

        // JSON escapes slashes: look at the plain form
        $plain = str_contains($text, '\\/') ? str_replace('\\/', '/', $text) : $text;

        return [
            'ids' => self::extract_ids($plain),
            'files' => self::extract_files($plain, $uploadsBaseUrl),
        ];
    }

    /**
     * @return array<int, int>
     */
    private static function extract_ids(string $text): array
    {
        $ids = [];

        // Classic editor and Gutenberg image classes
        if (preg_match_all('/\bwp-image-(\d+)\b/', $text, $m)) {
            foreach ($m[1] as $id) {
                $ids[(int) $id] = (int) $id;
            }
        }

        // Block attributes: <!-- wp:image {"id":12} -->
        if (
            str_contains($text, '<!-- wp:') &&
            preg_match_all('/<!--\s+wp:[a-z0-9_\/-]+\s+(\{.*?\})\s+\/?-->/s', $text, $blocks)
        ) {
            foreach ($blocks[1] as $json) {
                $data = json_decode($json, true);

                if (is_array($data)) {
                    self::collect_ids($data, $ids);
                }
            }
        }

        // [gallery ids="1,2,3"]
        if (preg_match_all('/\bids=["\']?([\d,\s]+)["\']?/i', $text, $m)) {
            foreach ($m[1] as $list) {
                foreach (self::id_list($list) as $id) {
                    $ids[$id] = $id;
                }
            }
        }

        // data-id="12" (older galleries), attachment_id=12, "attachment_id":12
        if (
            preg_match_all(
                '/\b(?:data-id|data-attachment-id|attachment[_-]?id)["\']?\s*[=:]\s*["\']?(\d+)/i',
                $text,
                $m,
            )
        ) {
            foreach ($m[1] as $id) {
                $ids[(int) $id] = (int) $id;
            }
        }

        unset($ids[0]);

        return array_values($ids);
    }

    /**
     * @param array<mixed> $data Decoded block attributes
     * @param array<int, int> $ids Collected IDs
     */
    private static function collect_ids(array $data, array &$ids): void
    {
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                if (is_string($key) && in_array(strtolower($key), self::ID_KEYS, true)) {
                    foreach ($value as $item) {
                        if (is_int($item) || (is_string($item) && ctype_digit($item))) {
                            $ids[(int) $item] = (int) $item;
                        }
                    }
                }

                self::collect_ids($value, $ids);
                continue;
            }

            if (
                is_string($key) &&
                in_array(strtolower($key), self::ID_KEYS, true) &&
                (is_int($value) || (is_string($value) && ctype_digit($value)))
            ) {
                $ids[(int) $value] = (int) $value;
            }
        }
    }

    /**
     * @return array<int, string>
     */
    private static function extract_files(string $text, string $uploadsBaseUrl): array
    {
        $path = (string) parse_url($uploadsBaseUrl, PHP_URL_PATH);
        $path = '/' . trim($path, '/');

        if ($path === '/' || !str_contains($text, $path . '/')) {
            return [];
        }

        $pattern =
            '#' .
            preg_quote($path . '/', '#') .
            '([A-Za-z0-9_\-./%+]+?\.(?:' .
            self::IMAGE_EXTENSIONS .
            '))(?![A-Za-z0-9_])#i';

        if (!preg_match_all($pattern, $text, $m)) {
            return [];
        }

        $files = [];

        foreach ($m[1] as $relative) {
            foreach (self::file_candidates(rawurldecode($relative)) as $candidate) {
                $files[$candidate] = $candidate;
            }
        }

        return array_values($files);
    }

    /**
     * Paths a media file may be stored under, from an address found in content.
     *
     * @param string $relative Path relative to the uploads folder
     *
     * @return array<int, string>
     */
    public static function file_candidates(string $relative): array
    {
        $relative = ltrim($relative, '/');
        $out = [$relative];

        if (!preg_match('/^(.*?)(?:-\d+x\d+)?(\.[A-Za-z0-9]+)$/', $relative, $m)) {
            return $out;
        }

        $root = (string) preg_replace('/-scaled$/', '', $m[1]);
        $ext = $m[2];

        $out[] = $root . $ext;
        $out[] = $root . '-scaled' . $ext;

        return array_values(array_unique($out));
    }

    /**
     * "12, 15,18" → [12, 15, 18]
     *
     * @return array<int, int>
     */
    public static function id_list(string $value): array
    {
        $ids = [];

        foreach (preg_split('/[\s,]+/', trim($value)) ?: [] as $part) {
            if ($part !== '' && ctype_digit($part) && (int) $part > 0) {
                $ids[(int) $part] = (int) $part;
            }
        }

        return array_values($ids);
    }

    /**
     * Replaces addresses in a stored value and says how many were replaced.
     *
     * Understands plain text, JSON (slashes escaped) and PHP serialized values (lengths are recomputed).
     * A value that looks serialized but cannot be read is left alone.
     *
     * @param string $value Stored value
     * @param array<string, string> $map Old address (or path) => new one
     *
     * @return array{0: string, 1: int} New value and number of replacements
     */
    public static function replace(string $value, array $map): array
    {
        if ($value === '' || $map === []) {
            return [$value, 0];
        }

        $full = [];

        foreach ($map as $old => $new) {
            if ($old === '' || $old === $new) {
                continue;
            }

            $full[$old] = $new;
            // JSON escapes the slashes of an address
            $full[str_replace('/', '\\/', $old)] = str_replace('/', '\\/', $new);
        }

        if ($full === []) {
            return [$value, 0];
        }

        if (self::looks_serialized($value)) {
            // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- stored value, no classes allowed
            $data = @unserialize($value, ['allowed_classes' => false]);

            if ($data === false && $value !== 'b:0;') {
                return [$value, 0];
            }

            $count = 0;
            $data = self::replace_in($data, $full, $count);

            // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
            return $count === 0 ? [$value, 0] : [serialize($data), $count];
        }

        $count = self::count_in($value, $full);

        return $count === 0 ? [$value, 0] : [strtr($value, $full), $count];
    }

    /**
     * @param mixed $data Unserialized value
     * @param array<string, string> $full Replacements (escaped forms included)
     */
    private static function replace_in($data, array $full, int &$count)
    {
        if (is_string($data)) {
            // A serialized value can hold another serialized value or a JSON document
            if (self::looks_serialized($data)) {
                [$inner, $n] = self::replace($data, $full);
                $count += $n;

                return $inner;
            }

            $n = self::count_in($data, $full);

            if ($n === 0) {
                return $data;
            }

            $count += $n;

            return strtr($data, $full);
        }

        if (is_array($data)) {
            foreach ($data as $key => $item) {
                $data[$key] = self::replace_in($item, $full, $count);
            }

            return $data;
        }

        if (is_object($data)) {
            foreach (get_object_vars($data) as $key => $item) {
                $data->$key = self::replace_in($item, $full, $count);
            }
        }

        return $data;
    }

    /**
     * @param array<string, string> $full
     */
    private static function count_in(string $text, array $full): int
    {
        $count = 0;

        foreach (array_keys($full) as $needle) {
            $count += substr_count($text, (string) $needle);
        }

        return $count;
    }

    private static function looks_serialized(string $value): bool
    {
        return (bool) preg_match('/^(?:a:\d+:\{|O:\d+:"|s:\d+:"|i:\d+;|b:[01];|d:[\d.eE+-]+;|N;)/', $value) &&
            $value !== 'N;';
    }
}
