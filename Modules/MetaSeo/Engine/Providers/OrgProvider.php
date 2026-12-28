<?php

/**
 * Organisation variable provider (org.*).
 *
 * @package SEOPulse\Modules\MetaSeo\Engine\Providers
 * @since 1.0.0
 */

declare(strict_types=1);

namespace SEOPulse\Modules\MetaSeo\Engine\Providers;

if (!defined('ABSPATH')) {
    exit();
}

use SEOPulse\Core\Constants\Options;
use SEOPulse\Modules\MetaSeo\Engine\ContextBag;
use SEOPulse\Modules\MetaSeo\Engine\VariableDefinition;
use SEOPulse\Modules\MetaSeo\Engine\VariableProviderInterface;

/**
 * OrgProvider — resolves org.* variables from Local SEO / organisation settings.
 */
final class OrgProvider implements VariableProviderInterface
{
    private const VARIABLES = ['name', 'logo', 'address', 'city', 'country', 'phone', 'email'];

    public function supports(string $variable): bool
    {
        return in_array($variable, self::VARIABLES, true);
    }

    public function resolve(string $variable, ContextBag $context): ?string
    {
        $settings = $this->getSettings();
        $address = isset($settings['address']) && is_array($settings['address']) ? $settings['address'] : [];

        return match ($variable) {
            'name' => $this->str($settings['name'] ?? get_bloginfo('name')),
            'logo' => $this->str($settings['logo'] ?? ''),
            'address' => $this->str($address['streetAddress'] ?? ''),
            'city' => $this->str($address['addressLocality'] ?? ''),
            'country' => $this->str($address['addressCountry'] ?? ''),
            'phone' => $this->str($settings['telephone'] ?? ''),
            // Never fall back to the admin e-mail: it would be published in the page source.
            'email' => $this->str($settings['email'] ?? ''),
            default => null,
        };
    }

    public function getDefinitions(): array
    {
        return [
            new VariableDefinition('name', __('Organisation name', 'seopulse'), 'Acme Corp', 'organisation'),
            new VariableDefinition(
                'logo',
                __('Organisation logo URL', 'seopulse'),
                'https://example.com/logo.png',
                'organisation',
            ),
            new VariableDefinition('address', __('Street address', 'seopulse'), '123 Main St', 'organisation'),
            new VariableDefinition('city', __('City', 'seopulse'), 'Paris', 'organisation'),
            new VariableDefinition('country', __('Country', 'seopulse'), 'France', 'organisation'),
            new VariableDefinition('phone', __('Phone number', 'seopulse'), '+33 1 23 45 67 89', 'organisation'),
            new VariableDefinition('email', __('Contact email', 'seopulse'), 'contact@example.com', 'organisation'),
        ];
    }

    /**
     * Read organisation settings from the Local SEO option.
     *
     * @return array<string, mixed>
     */
    private function getSettings(): array
    {
        $geo = get_option(Options::LOCAL_SEO, []);

        return is_array($geo) ? $geo : [];
    }

    /**
     * Safely casts a settings value to string (stored values may be arrays).
     *
     * @param mixed $value Value.
     *
     * @return string
     */
    private function str(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }
}
