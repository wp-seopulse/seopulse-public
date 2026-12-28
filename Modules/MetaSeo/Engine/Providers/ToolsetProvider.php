<?php

/**
 * Toolset Types variable provider (toolset:field-slug).
 *
 * @package SEOPulse\Modules\MetaSeo\Engine\Providers
 * @since 2.2.0
 */

declare(strict_types=1);

namespace SEOPulse\Modules\MetaSeo\Engine\Providers;

if (!defined('ABSPATH')) {
    exit();
}

use SEOPulse\Modules\MetaSeo\Engine\ContextBag;
use SEOPulse\Modules\MetaSeo\Engine\VariableDefinition;
use SEOPulse\Modules\MetaSeo\Engine\VariableProviderInterface;

/**
 * ToolsetProvider — the post fields declared in Toolset Types.
 *
 * Usage: %%toolset:field-slug%%
 *
 * No Toolset function is called: the field list is read from the option Types saves and the values from
 * post meta. Only declared post fields resolve, so this is not a way to read any meta key.
 */
final class ToolsetProvider implements VariableProviderInterface
{
    private const FIELDS_OPTION = 'wpcf-fields';
    private const META_PREFIX = 'wpcf-';

    public static function isActive(): bool
    {
        if (defined('TYPES_VERSION') || defined('WPCF_VERSION') || function_exists('types_render_field')) {
            return true;
        }

        // Types may define its symbols after the engine is built.
        return function_exists('get_option') &&
            in_array('types/wpcf.php', (array) get_option('active_plugins', []), true);
    }

    public function supports(string $variable): bool
    {
        return null !== $this->field($variable);
    }

    public function resolve(string $variable, ContextBag $context): ?string
    {
        $field = $this->field($variable);
        $postId = $context->getPost()?->ID;

        if (null === $field || null === $postId) {
            return null;
        }

        $key =
            !empty($field['meta_key']) && is_string($field['meta_key'])
                ? $field['meta_key']
                : self::META_PREFIX . $variable;

        if ($context->getExtra('public_output') === true && is_protected_meta($key, 'post')) {
            return null;
        }

        // A repeating field has one meta row per value.
        $repeating = !empty($field['data']['repetitive']);
        $stored = get_post_meta($postId, $key, !$repeating);
        $values = [];

        foreach ($repeating ? (array) $stored : [$stored] as $value) {
            $text = $this->format($value, $field);
            if ('' !== $text) {
                $values[] = $text;
            }
        }

        return implode(', ', $values);
    }

    public function getDefinitions(): array
    {
        $definitions = [];

        foreach ($this->fields() as $slug => $field) {
            $definitions[] = new VariableDefinition(
                (string) $slug,
                (string) ($field['name'] ?? $slug),
                '',
                'toolset',
                dynamic: true,
            );
        }

        return $definitions;
    }

    /**
     * @return array<string, array<string, mixed>> Declared and enabled post fields, by slug.
     */
    private function fields(): array
    {
        $fields = function_exists('get_option') ? get_option(self::FIELDS_OPTION, []) : [];

        if (!is_array($fields)) {
            return [];
        }

        return array_filter(
            $fields,
            static fn($field, $slug): bool => is_array($field) &&
                empty($field['data']['disabled']) &&
                1 === preg_match('/^[a-z0-9_\-]+$/i', (string) $slug),
            ARRAY_FILTER_USE_BOTH,
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    private function field(string $slug): ?array
    {
        return $this->fields()[$slug] ?? null;
    }

    /**
     * One stored value as text.
     *
     * @param array<string, mixed> $field
     */
    private function format(mixed $value, array $field): string
    {
        // Checkboxes: one entry per ticked option, itself an array.
        if (is_array($value)) {
            $parts = [];
            array_walk_recursive($value, static function ($item) use (&$parts): void {
                if (is_scalar($item) && '' !== (string) $item && '0' !== (string) $item) {
                    $parts[] = (string) $item;
                }
            });

            return implode(', ', $parts);
        }

        if (!is_scalar($value)) {
            return '';
        }

        $text = trim((string) $value);
        $type = (string) ($field['type'] ?? '');

        if ('' === $text || ('checkbox' === $type && '0' === $text)) {
            return '';
        }

        // Types stores a date as a timestamp of the local date and time; schema.org reads ISO 8601.
        if ('date' === $type && is_numeric($text)) {
            $withTime = 'and_time' === ($field['data']['date_and_time'] ?? '');

            return gmdate($withTime ? 'Y-m-d\TH:i' : 'Y-m-d', (int) $text);
        }

        return function_exists('strip_shortcodes') ? strip_shortcodes($text) : $text;
    }
}
