<?php

/**
 * Validation and sanitization for Local SEO
 *
 * @package SEOPulse\Modules\LocalSeo
 * @since 1.0.0
 */

declare(strict_types=1);

namespace SEOPulse\Modules\LocalSeo;

if (!defined('ABSPATH')) {
    exit();
}

/**
 * LocalSeoValidator class
 *
 * `sanitize_settings()` is idempotent: it accepts the settings-screen (form) shape
 * as well as the JSON-LD shape it stores, so already-sanitized data can safely go
 * through it again (Settings API filter, setup wizard merge, Abilities API…).
 */
class LocalSeoValidator
{
    /**
     * Maximum number of @type values that can be combined for a single
     * entity. Google's own multi-type example combines three
     * (`["Electrician", "Plumber", "Locksmith"]`).
     *
     * @var int
     */
    private const MAX_TYPES = 3;

    /**
     * Catalogue types that are not businesses (no address / opening hours semantics).
     *
     * @var string[]
     */
    private const NON_BUSINESS_TYPES = ['Organization', 'Person', 'Place'];

    /**
     * Schema.org types of the catalogue that behave like a LocalBusiness.
     *
     * @return string[]
     */
    public static function local_business_types(): array
    {
        return array_values(array_diff(LocalSeoDefaults::get_allowed_type_keys(), self::NON_BUSINESS_TYPES));
    }

    /**
     * Validates and sanitizes settings
     *
     * @param mixed $input Raw data (form shape or stored JSON-LD shape).
     * @return array<string, mixed> Validated JSON-LD data.
     */
    public static function sanitize_settings($input): array
    {
        if (!is_array($input)) {
            return [];
        }

        $input = self::normalize_input($input);

        // Accept either `type` or `@type`: the React screen mirrors the JSON-LD shape,
        // the Settings API form historically posted a flat `type`.
        $types = self::sanitize_type($input['type'] ?? ($input['@type'] ?? 'LocalBusiness'));

        $jsonld = [
            '@context' => 'https://schema.org',
            // Google supports @type as an array when a business spans several categories.
            // See https://developers.google.com/search/docs/appearance/structured-data/local-business
            '@type' => count($types) === 1 ? $types[0] : $types,
        ];

        // Plain text fields
        $text_fields = [
            'name',
            'alternateName',
            'slogan',
            'founder',
            'faxNumber',
            'telephone',
            'paymentAccepted',
            'currenciesAccepted',
            'priceRange',
        ];

        foreach ($text_fields as $field) {
            $value = self::text($input[$field] ?? '');
            if ($value !== '') {
                $jsonld[$field] = $value;
            }
        }

        $description = self::textarea($input['description'] ?? '');
        if ($description !== '') {
            $jsonld['description'] = $description;
        }

        // URL fields
        foreach (['url', 'image', 'logo', 'hasMap'] as $field) {
            $value = self::url($input[$field] ?? '');
            if ($value !== '') {
                $jsonld[$field] = $value;
            }
        }

        // Email
        if (isset($input['email']) && is_string($input['email'])) {
            $email = sanitize_email($input['email']);
            if ($email !== '') {
                $jsonld['email'] = $email;
            }
        }

        // Founding date (YYYY-MM-DD, real calendar date)
        $date = self::text($input['foundingDate'] ?? '');
        if (
            preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m) === 1 &&
            checkdate((int) $m[2], (int) $m[3], (int) $m[1])
        ) {
            $jsonld['foundingDate'] = $date;
        }

        // Number of employees
        if (
            isset($input['numberOfEmployees']) &&
            is_numeric($input['numberOfEmployees']) &&
            (int) $input['numberOfEmployees'] > 0
        ) {
            $jsonld['numberOfEmployees'] = [
                '@type' => 'QuantitativeValue',
                'value' => (int) $input['numberOfEmployees'],
            ];
        }

        // Keywords (Google expects a string)
        $keywords = self::text($input['keywords'] ?? '');
        if ($keywords !== '') {
            $list = array_filter(array_map('trim', explode(',', $keywords)));
            if (!empty($list)) {
                $jsonld['keywords'] = implode(', ', $list);
            }
        }

        $address = self::sanitize_address($input['address'] ?? null);
        if (!empty($address)) {
            $jsonld['address'] = $address;
        }

        $geo = self::sanitize_geo($input['geo'] ?? null);
        if (!empty($geo)) {
            $jsonld['geo'] = $geo;
        }

        $area = self::sanitize_area_served($input['areaServed'] ?? null);
        if (!empty($area)) {
            $jsonld['areaServed'] = count($area) === 1 ? $area[0] : $area;
        }

        $same_as = self::sanitize_same_as($input['sameAs'] ?? null);
        if (!empty($same_as)) {
            $jsonld['sameAs'] = $same_as;
        }

        $hours = self::sanitize_opening_hours($input['openingHours'] ?? null);
        if (!empty($hours)) {
            $jsonld['openingHoursSpecification'] = $hours;
        }

        $rating = self::sanitize_rating($input['aggregateRating'] ?? null);
        if (!empty($rating)) {
            $jsonld['aggregateRating'] = $rating;
        }

        return self::clean_empty_values($jsonld);
    }

    /**
     * Human-readable completeness warnings for a (sanitized or stored) settings array.
     *
     * @param array<string, mixed> $settings Settings.
     * @return array<int, array{code: string, message: string}>
     */
    public static function get_warnings(array $settings): array
    {
        $warnings = [];
        $add = static function (string $code, string $message) use (&$warnings): void {
            $warnings[] = [
                'code' => $code,
                'message' => $message,
            ];
        };

        $types = (array) ($settings['@type'] ?? []);
        $is_business = !empty(array_intersect($types, self::local_business_types()));

        if (empty($settings['name'])) {
            $add('name_missing', __('The business name is required: without it no JSON-LD is printed.', 'seopulse'));
        }

        if ($is_business && empty($settings['address'])) {
            $add(
                'address_missing',
                __('Google requires an address for local businesses: without it no JSON-LD is printed.', 'seopulse'),
            );
        }

        if ($is_business && empty($settings['geo'])) {
            $add('geo_missing', __('GPS coordinates are recommended for local businesses.', 'seopulse'));
        }

        if (empty($settings['telephone'])) {
            $add('telephone_missing', __('A telephone number is recommended.', 'seopulse'));
        }

        if ($is_business && empty($settings['openingHoursSpecification'])) {
            $add('hours_missing', __('Opening hours are recommended for local businesses.', 'seopulse'));
        }

        if (empty($settings['image'])) {
            $add('image_missing', __('A business image is recommended for rich results.', 'seopulse'));
        }

        if (!empty($settings['aggregateRating'])) {
            $add(
                'rating_self_serving',
                __(
                    'Google ignores self-declared ratings for local businesses. Only keep this if the reviews are visible on the page and come from customers.',
                    'seopulse',
                ),
            );
        }

        return $warnings;
    }

    /**
     * Converts the stored JSON-LD shape back to the form shape, so that sanitizing is idempotent.
     *
     * @param array<string, mixed> $input Raw input.
     * @return array<string, mixed>
     */
    private static function normalize_input(array $input): array
    {
        // openingHoursSpecification (stored) → openingHours (form). An explicit `openingHours`
        // key always wins, even when empty (the user removed every slot).
        if (
            !array_key_exists('openingHours', $input) &&
            isset($input['openingHoursSpecification']) &&
            is_array($input['openingHoursSpecification'])
        ) {
            $hours = [];
            foreach ($input['openingHoursSpecification'] as $spec) {
                if (!is_array($spec)) {
                    continue;
                }

                $days = $spec['dayOfWeek'] ?? ($spec['days'] ?? []);
                $hours[] = [
                    'days' => is_array($days) ? $days : [$days],
                    'opens' => $spec['opens'] ?? '',
                    'closes' => $spec['closes'] ?? '',
                ];
            }
            $input['openingHours'] = $hours;
        }
        unset($input['openingHoursSpecification']);

        // numberOfEmployees: QuantitativeValue → scalar
        if (isset($input['numberOfEmployees']) && is_array($input['numberOfEmployees'])) {
            $input['numberOfEmployees'] = $input['numberOfEmployees']['value'] ?? '';
        }

        // founder: Person → name
        if (isset($input['founder']) && is_array($input['founder'])) {
            $input['founder'] = $input['founder']['name'] ?? '';
        }

        // areaServed: [{@type, name}, …] → {region, country}
        if (
            isset($input['areaServed']) &&
            is_array($input['areaServed']) &&
            !array_key_exists('region', $input['areaServed']) &&
            !array_key_exists('country', $input['areaServed'])
        ) {
            $items = isset($input['areaServed']['@type']) ? [$input['areaServed']] : $input['areaServed'];
            $area = [];

            foreach ($items as $item) {
                if (!is_array($item) || empty($item['name'])) {
                    continue;
                }

                $area[($item['@type'] ?? '') === 'Country' ? 'country' : 'region'] = $item['name'];
            }

            $input['areaServed'] = $area;
        }

        return $input;
    }

    /**
     * Sanitizes the raw `type` input into a list of valid Schema.org `@type` values.
     *
     * Unknown or duplicate values are dropped and the list is capped at self::MAX_TYPES.
     * Falls back to `["LocalBusiness"]` if nothing valid remains.
     *
     * @param mixed $raw_type Raw @type input: a string, or an array of strings.
     * @return string[]
     */
    private static function sanitize_type($raw_type): array
    {
        $allowed_types = LocalSeoDefaults::get_allowed_type_keys();
        $candidates = is_array($raw_type) ? $raw_type : [$raw_type];

        $types = [];
        foreach ($candidates as $candidate) {
            if (!is_string($candidate)) {
                continue;
            }

            $candidate = sanitize_text_field($candidate);

            if ($candidate === '' || !in_array($candidate, $allowed_types, true)) {
                continue;
            }

            if (!in_array($candidate, $types, true)) {
                $types[] = $candidate;
            }
        }

        if (empty($types)) {
            return ['LocalBusiness'];
        }

        return array_slice($types, 0, self::MAX_TYPES);
    }

    /**
     * Sanitizes the postal address.
     *
     * @param mixed $raw Raw address.
     * @return array<string, string>
     */
    private static function sanitize_address($raw): array
    {
        if (!is_array($raw)) {
            return [];
        }

        $address = ['@type' => 'PostalAddress'];

        foreach (['streetAddress', 'postalCode', 'addressLocality', 'addressRegion', 'addressCountry'] as $field) {
            $value = self::text($raw[$field] ?? '');

            if ($value === '') {
                continue;
            }

            // Google expects the ISO 3166-1 alpha-2 code for the country.
            if ($field === 'addressCountry' && preg_match('/^[A-Za-z]{2}$/', $value) === 1) {
                $value = strtoupper($value);
            }

            $address[$field] = $value;
        }

        return count($address) > 1 ? $address : [];
    }

    /**
     * Sanitizes GPS coordinates (numeric, within range; "0,0" is treated as "not set").
     *
     * @param mixed $raw Raw coordinates.
     * @return array<string, mixed>
     */
    private static function sanitize_geo($raw): array
    {
        if (!is_array($raw)) {
            return [];
        }

        $latitude = self::decimal($raw['latitude'] ?? '');
        $longitude = self::decimal($raw['longitude'] ?? '');

        if ($latitude === null || $longitude === null) {
            return [];
        }

        if ($latitude < -90.0 || $latitude > 90.0 || $longitude < -180.0 || $longitude > 180.0) {
            return [];
        }

        if ($latitude === 0.0 && $longitude === 0.0) {
            return [];
        }

        return [
            '@type' => 'GeoCoordinates',
            'latitude' => $latitude,
            'longitude' => $longitude,
        ];
    }

    /**
     * Parses a decimal number (coordinate, rating), accepting a decimal comma ("47,2184").
     *
     * @param mixed $value Raw value.
     * @return float|null
     */
    private static function decimal($value): ?float
    {
        if (is_string($value)) {
            $value = str_replace(',', '.', trim($value));
        }

        return is_numeric($value) ? (float) $value : null;
    }

    /**
     * Sanitizes the area served ({region, country} form shape).
     *
     * @param mixed $raw Raw area.
     * @return array<int, array<string, string>>
     */
    private static function sanitize_area_served($raw): array
    {
        if (!is_array($raw)) {
            return [];
        }

        $items = [];
        $region = self::text($raw['region'] ?? '');
        $nation = self::text($raw['country'] ?? '');

        if ($region !== '') {
            $items[] = [
                '@type' => 'AdministrativeArea',
                'name' => $region,
            ];
        }

        if ($nation !== '') {
            $items[] = [
                '@type' => 'Country',
                'name' => $nation,
            ];
        }

        return $items;
    }

    /**
     * Sanitizes social profile URLs.
     *
     * @param mixed $raw Raw URLs (array, or a single string).
     * @return string[]
     */
    private static function sanitize_same_as($raw): array
    {
        if (is_string($raw)) {
            $raw = [$raw];
        }

        if (!is_array($raw)) {
            return [];
        }

        $urls = [];
        foreach ($raw as $url) {
            $clean = self::url($url);
            if ($clean !== '' && !in_array($clean, $urls, true)) {
                $urls[] = $clean;
            }
        }

        return $urls;
    }

    /**
     * Sanitizes opening hours.
     *
     * Days are validated against the allowed list and kept in week order, times must be
     * HH:mm (closing time may be 24:00).
     *
     * @param mixed $raw Raw slots: [['days' => [], 'opens' => '', 'closes' => ''], …].
     * @return array<int, array<string, mixed>>
     */
    private static function sanitize_opening_hours($raw): array
    {
        if (!is_array($raw)) {
            return [];
        }

        $week = array_keys(LocalSeoDefaults::get_days_of_week());
        $spec = [];

        foreach ($raw as $slot) {
            if (!is_array($slot)) {
                continue;
            }

            $given = [];
            if (!empty($slot['days']) && is_array($slot['days'])) {
                foreach ($slot['days'] as $day) {
                    if (is_string($day)) {
                        $given[] = (string) preg_replace('#^https?://schema\.org/#i', '', trim($day));
                    }
                }
            }

            $days = array_values(array_intersect($week, $given));
            $opens = self::time($slot['opens'] ?? '', false);
            $closes = self::time($slot['closes'] ?? '', true);

            if (empty($days) || $opens === '' || $closes === '' || $opens === $closes) {
                continue;
            }

            $spec[] = [
                '@type' => 'OpeningHoursSpecification',
                'dayOfWeek' => $days,
                'opens' => $opens,
                'closes' => $closes,
            ];
        }

        return $spec;
    }

    /**
     * Normalizes a time to HH:mm, or returns '' when it is invalid.
     *
     * @param mixed $value Raw time ("9:00", "09:00", "09:00:00").
     * @param bool $allow_24 Whether "24:00" is accepted (closing time).
     * @return string
     */
    private static function time($value, bool $allow_24): string
    {
        if (!is_string($value)) {
            return '';
        }

        if (preg_match('/^(\d{1,2}):(\d{2})(?::\d{2})?$/', trim($value), $m) !== 1) {
            return '';
        }

        $time = sprintf('%02d:%02d', (int) $m[1], (int) $m[2]);

        if ($allow_24 && $time === '24:00') {
            return $time;
        }

        return preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $time) === 1 ? $time : '';
    }

    /**
     * Sanitizes the aggregate rating.
     *
     * @param mixed $raw Raw rating.
     * @return array<string, mixed>
     */
    private static function sanitize_rating($raw): array
    {
        if (!is_array($raw)) {
            return [];
        }

        $value = self::decimal($raw['ratingValue'] ?? '');
        $count = (int) ($raw['reviewCount'] ?? 0);
        $best = is_numeric($raw['bestRating'] ?? '') ? (float) $raw['bestRating'] : 5.0;
        $worst = is_numeric($raw['worstRating'] ?? '') ? (float) $raw['worstRating'] : 1.0;

        if ($value === null || $value <= 0 || $count <= 0 || $best <= $worst) {
            return [];
        }

        if ($value < $worst || $value > $best) {
            return [];
        }

        return [
            '@type' => 'AggregateRating',
            'ratingValue' => $value,
            'reviewCount' => $count,
            'bestRating' => $best,
            'worstRating' => $worst,
        ];
    }

    /**
     * Sanitizes a plain text value (non-scalars become '').
     *
     * @param mixed $value Raw value.
     * @return string
     */
    private static function text($value): string
    {
        return is_scalar($value) ? sanitize_text_field((string) $value) : '';
    }

    /**
     * Sanitizes a multi-line text value (non-scalars become '').
     *
     * @param mixed $value Raw value.
     * @return string
     */
    private static function textarea($value): string
    {
        return is_scalar($value) ? sanitize_textarea_field((string) $value) : '';
    }

    /**
     * Sanitizes a URL. Accepts a string, an ImageObject-like array (`url`) or a list (first item).
     *
     * @param mixed $value Raw value.
     * @return string
     */
    private static function url($value): string
    {
        if (is_array($value)) {
            $value = $value['url'] ?? reset($value);
        }

        return is_string($value) ? esc_url_raw(trim($value)) : '';
    }

    /**
     * Removes empty values (null, '' and empty arrays); 0, 0.0 and '0' are kept.
     *
     * @param array<string|int, mixed> $data Data to clean.
     * @return array<string|int, mixed>
     */
    private static function clean_empty_values(array $data): array
    {
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $value = self::clean_empty_values($value);

                if ($value === []) {
                    unset($data[$key]);
                    continue;
                }

                $data[$key] = $value;
            } elseif ($value === null || $value === '') {
                unset($data[$key]);
            }
        }

        return $data;
    }
}
