<?php

/**
 * ACF (Advanced Custom Fields) variable provider (acf:field_name).
 *
 * @package SEOPulse\Modules\MetaSeo\Engine\Providers
 * @since 1.0.0
 */

declare(strict_types=1);

namespace SEOPulse\Modules\MetaSeo\Engine\Providers;

if (!defined('ABSPATH')) {
    exit;
}

use SEOPulse\Modules\MetaSeo\Engine\ContextBag;
use SEOPulse\Modules\MetaSeo\Engine\VariableDefinition;
use SEOPulse\Modules\MetaSeo\Engine\VariableProviderInterface;

/**
 * AcfProvider — dynamic provider for ACF fields.
 *
 * Usage: {{acf:field_name}} or {{acf:group.subfield}}
 */
final class AcfProvider implements VariableProviderInterface
{
    public function supports(string $variable): bool
    {
        // Dynamic: accepts any variable name when ACF is active
        return function_exists('get_field');
    }

    public function resolve(string $variable, ContextBag $context): ?string
    {
        if (!function_exists('get_field')) {
            return null;
        }

        $postId = $context->getPost()?->ID;
        $public = $context->getExtra('public_output') === true;

        // Dot notation for grouped fields: "group.subfield"
        [$name, $sub] = str_contains($variable, '.') ? explode('.', $variable, 2) : [$variable, null];

        // get_field() falls back to the raw post meta: protected keys and password fields stay private.
        if ($public && (is_protected_meta($name, 'post') || $this->isPassword($name, $sub, $postId))) {
            return null;
        }

        $value = get_field($name, $postId);

        if (null !== $sub) {
            return is_array($value) && isset($value[ $sub ]) ? $this->toString($value[ $sub ], $public) : null;
        }

        return $this->toString($value, $public);
    }

    private function isPassword(string $name, ?string $sub, ?int $postId): bool
    {
        if (!function_exists('get_field_object')) {
            return false;
        }

        $field = get_field_object($name, $postId, false, false);
        if (!is_array($field)) {
            return false;
        }

        if (null !== $sub) {
            foreach ((array) ($field['sub_fields'] ?? []) as $child) {
                if (($child['name'] ?? '') === $sub) {
                    return 'password' === ($child['type'] ?? '');
                }
            }
        }

        return 'password' === ($field['type'] ?? '');
    }

    public function getDefinitions(): array
    {
        $definitions = [
            new VariableDefinition(
                'field_name',
                __('Any ACF field by slug. Use %%acf:your_field_name%%.', 'seopulse'),
                'Custom value',
                'acf',
                dynamic: true,
            ),
        ];

        // If ACF is active, enumerate known field groups for better autocomplete
        if (function_exists('acf_get_field_groups') && function_exists('acf_get_fields')) {
            /** @var array $groups */
            $groups = acf_get_field_groups();

            foreach ($groups as $group) {
                $fields = acf_get_fields($group['key'] ?? '');

                if (!is_array($fields)) {
                    continue;
                }

                foreach ($fields as $field) {
                    // Layout fields have no name; protected and password fields are never printed.
                    $name = (string) ($field['name'] ?? '');
                    if ('' === $name || str_starts_with($name, '_') || 'password' === ($field['type'] ?? '')) {
                        continue;
                    }

                    $definitions[] = new VariableDefinition(
                        $name,
                        ($field['label'] ?? '') . ' (' . ($group['title'] ?? '') . ')',
                        '',
                        'acf',
                        dynamic: true,
                    );
                }
            }
        }

        return $definitions;
    }

    /**
     * Coerce an ACF value to a string.
     *
     * The user, image or link return formats give arrays or objects: only the part meant to be shown is kept,
     * so a user field never prints the e-mail address and login that come with it.
     */
    private function toString(mixed $value, bool $public = false): ?string
    {
        if (is_string($value)) {
            return $value;
        }
        if (is_numeric($value)) {
            return (string) $value;
        }
        if (is_bool($value)) {
            return $value ? 'true' : '';
        }
        if ($value instanceof \WP_Post) {
            return !$public || is_post_publicly_viewable($value) ? (string) $value->post_title : '';
        }
        if ($value instanceof \WP_Term) {
            return (string) $value->name;
        }
        if ($value instanceof \WP_User) {
            return (string) $value->display_name;
        }
        if (is_array($value)) {
            if (isset($value['user_email']) || isset($value['user_nicename'])) {
                return (string) ($value['display_name'] ?? '');
            }
            if (isset($value['url']) && is_string($value['url'])) {
                return $value['url'];
            }
            if (array_key_exists('value', $value) && array_key_exists('label', $value)) {
                return (string) $value['label'];
            }

            $flat = array_filter(
                array_map(fn ($v) => $this->toString($v, $public), $value),
                static fn ($v) => $v !== null && $v !== '',
            );

            return implode(', ', $flat);
        }

        return null;
    }
}
