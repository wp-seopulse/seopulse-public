<?php

declare(strict_types=1);

namespace SEOPulse\Core\Serialization;

defined('ABSPATH') || exit;

/**
 * Drop-in replacement for maybe_unserialize() for data that originates outside SEOPulse
 * (Rank Math tables and post meta, stored score payloads).
 *
 * maybe_unserialize() instantiates any class named in the payload, which turns a poisoned
 * database row into PHP object injection. Here objects are never instantiated: they come
 * back as __PHP_Incomplete_Class, which the callers (they all expect arrays) ignore.
 *
 * @since 1.9.5
 */
final class SafeUnserialize
{
    /**
     * @param mixed $value Raw value, possibly a serialized string.
     * @return mixed The unserialized value, or $value unchanged when it is not serialized / invalid.
     */
    public static function maybe(mixed $value): mixed
    {
        if (!is_string($value)) {
            return $value;
        }

        $trimmed = trim($value);

        if ($trimmed === 'N;') {
            return null;
        }

        // Cheap structural pre-check: serialized data always starts with "<type>:" or "<type>;".
        if (strlen($trimmed) < 4 || !preg_match('/^(?:[aOsibdCE]:|N;)/', $trimmed)) {
            return $value;
        }

        // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize, WordPress.PHP.NoSilencedErrors.Discouraged -- allowed_classes=false below; invalid input yields false.
        $result = @unserialize($trimmed, ['allowed_classes' => false]);

        if ($result === false && $trimmed !== 'b:0;') {
            return $value;
        }

        return $result;
    }
}
