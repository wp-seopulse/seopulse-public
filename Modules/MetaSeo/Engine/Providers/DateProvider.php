<?php

/**
 * Date/time variable provider (date.*).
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
 * DateProvider — resolves date.* variables.
 */
final class DateProvider implements VariableProviderInterface
{
    private const VARIABLES = [
        'current_year',
        'current_month',
        'current_month_num',
        'current_day',
        'current_date',
        'current_time',
        'timestamp',
        'day_of_week',
    ];

    public function supports(string $variable): bool
    {
        return in_array($variable, self::VARIABLES, true);
    }

    public function resolve(string $variable, ContextBag $context): ?string
    {
        return match ($variable) {
            'current_year'      => date_i18n('Y'),
            'current_month'     => date_i18n('F'),
            'current_month_num' => date_i18n('m'),
            'current_day'       => date_i18n('j'),
            'current_date'      => date_i18n(get_option('date_format', 'F j, Y')),
            'current_time'      => date_i18n(get_option('time_format', 'g:i a')),
            'timestamp'         => (string) time(),
            'day_of_week'       => date_i18n('l'),
            default             => null,
        };
    }

    public function getDefinitions(): array
    {
        return [
            new VariableDefinition('current_year', __('Current year', 'seopulse'), '2026', 'date'),
            new VariableDefinition('current_month', __('Current month name', 'seopulse'), 'March', 'date'),
            new VariableDefinition('current_month_num', __('Current month number', 'seopulse'), '03', 'date'),
            new VariableDefinition('current_day', __('Current day of month', 'seopulse'), '2', 'date'),
            new VariableDefinition('current_date', __('Full formatted date', 'seopulse'), 'March 2, 2026', 'date'),
            new VariableDefinition('current_time', __('Current time', 'seopulse'), '3:45 pm', 'date'),
            new VariableDefinition('timestamp', __('Unix timestamp', 'seopulse'), '1772611200', 'date'),
            new VariableDefinition('day_of_week', __('Day of the week name', 'seopulse'), 'Monday', 'date'),
        ];
    }
}
