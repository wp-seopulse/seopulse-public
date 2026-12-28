<?php

/**
 * Editor-driven Schema.org provider (Article, FAQPage, Recipe, Event, Course, VideoObject, SoftwareApplication)
 *
 * @package SEOPulse\Modules\MetaSeo\Engine\Providers
 * @since 1.0.0
 */

declare(strict_types=1);

namespace SEOPulse\Modules\MetaSeo\Engine\Providers;

use SEOPulse\Modules\MetaSeo\Engine\ContextBag;
use SEOPulse\Modules\MetaSeo\Engine\MetaEngine;

if (!defined('ABSPATH')) {
    exit();
}

/**
 * AdvancedSchemaProvider — builds the JSON-LD of the type chosen in the editor panel
 */
final class AdvancedSchemaProvider implements SchemaProvider
{
    private ?string $error = null;

    /**
     * Get the schema type
     *
     * @return string
     */
    public function get_type(): string
    {
        return SchemaCatalog::current_type() ?? 'Thing';
    }

    /**
     * Inject only when the post has an editor configuration
     *
     * @return bool
     */
    public function should_inject(): bool
    {
        return SchemaCatalog::current_types() !== [] && get_queried_object() instanceof \WP_Post;
    }

    /**
     * Build the first schema of the current post
     *
     * Kept for callers written when a post held one schema; the factory uses build_nodes().
     *
     * @return array<string, mixed>
     */
    public function build(): array
    {
        return $this->build_nodes()[0] ?? [];
    }

    /**
     * Build every schema of the current post
     *
     * A schema is skipped when a schema block of the post already prints the same type, and a Product is
     * skipped on a WooCommerce product page, which gets the richer Product built from the product itself.
     *
     * @return list<array<string, mixed>>
     * @since 2.2.0
     */
    public function build_nodes(): array
    {
        $post = get_queried_object();

        if (!($post instanceof \WP_Post)) {
            return [];
        }

        $nodes = [];

        foreach (SchemaCatalog::all($post->ID) as $entry) {
            $type = $entry['type'];

            if ($type === 'Product' && function_exists('is_product') && is_product()) {
                continue;
            }

            if (SchemaBlockDetector::has_type((string) $post->post_content, $type)) {
                continue;
            }

            $node = $this->build_for($post, $type, $entry['data']);

            if ($node !== []) {
                $nodes[] = $node;
            }
        }

        return $nodes;
    }

    /**
     * Build the schema of a given post and type (also used by the REST preview)
     *
     * @param \WP_Post $post Post.
     * @param string $type Schema.org type.
     * @param array<string, mixed> $data Sanitized field values.
     *
     * @return array<string, mixed> Empty when mandatory data is missing.
     */
    public function build_for(\WP_Post $post, string $type, array $data): array
    {
        $this->error = null;
        $data = $this->resolve_variables($post, $type, $data);

        $node = match ($type) {
            'Article' => $this->article($post, $data),
            'FAQPage' => $this->faq($data),
            'Recipe' => $this->recipe($post, $data),
            'Event' => $this->event($post, $data),
            'Course' => $this->course($post, $data),
            'VideoObject' => $this->video($post, $data),
            'SoftwareApplication' => $this->software($post, $data),
            'Product' => $this->product($post, $data),
            default => $this->extension_node($post, $type, $data),
        };

        if ($node === []) {
            $this->error = 'Missing required data for ' . $type;

            return [];
        }

        $schema = array_merge(['@context' => 'https://schema.org'], $node);

        /**
         * Filters an editor-driven Schema.org node.
         *
         * @param array<string, mixed> $schema JSON-LD node.
         * @param string $type Schema.org type.
         * @param \WP_Post $post Post.
         */
        $filtered = apply_filters('seopulse_advanced_schema', $schema, $type, $post);

        return is_array($filtered) ? $filtered : [];
    }

    /**
     * Node of a type added by an add-on (see the `seopulse_schema_catalog` filter)
     *
     * @param \WP_Post $post Post.
     * @param string $type Schema.org type.
     * @param array<string, mixed> $data Sanitized and resolved field values.
     *
     * @return array<string, mixed> Empty when nothing is built.
     */
    private function extension_node(\WP_Post $post, string $type, array $data): array
    {
        /**
         * Builds the JSON-LD node of a type an add-on added to the editor panel.
         *
         * @param array<string, mixed> $node Empty node: return the node (without `@context`) or an empty array.
         * @param string $type Schema.org type.
         * @param array<string, mixed> $data Field values, with their %%variables%% resolved.
         * @param \WP_Post $post Post.
         *
         * @since 2.2.0
         */
        $node = apply_filters('seopulse_schema_build_node', [], $type, $data, $post);

        return is_array($node) ? $node : [];
    }

    /**
     * Resolve the %%variables%% of the values for a post, then sanitize them again
     *
     * Nothing to do (and no engine call) when no value holds a variable. The result is plain text and never
     * holds the author's e-mail or a protected custom field (the `public_output` context flag).
     *
     * @param \WP_Post $post Post.
     * @param string $type Schema.org type.
     * @param array<string, mixed> $data Sanitized field values.
     *
     * @return array<string, mixed>
     */
    private function resolve_variables(\WP_Post $post, string $type, array $data): array
    {
        $found = false;

        array_walk_recursive($data, static function ($value) use (&$found): void {
            if (is_string($value) && SchemaCatalog::has_variable($value)) {
                $found = true;
            }
        });

        if (!$found) {
            return $data;
        }

        $context = ContextBag::fromArray(['type' => 'singular', 'post_id' => $post->ID])->withExtra(
            'public_output',
            true,
        );
        $engine = MetaEngine::shared();

        $resolve = static function ($value) use (&$resolve, $engine, $context) {
            if (is_array($value)) {
                return array_map($resolve, $value);
            }

            return is_string($value) && SchemaCatalog::has_variable($value)
                ? $engine->resolve($value, $context, 'raw', false)
                : $value;
        };

        return SchemaCatalog::sanitize($type, array_map($resolve, $data));
    }

    /**
     * Validate the schema
     *
     * @return bool
     */
    public function validate(): bool
    {
        return $this->build() !== [];
    }

    /**
     * Get error message
     *
     * @return string|null
     */
    public function get_error(): ?string
    {
        return $this->error;
    }

    // ──────────────────────────────────────────────
    // GENERATORS
    // ──────────────────────────────────────────────

    /**
     * @param array<string, mixed> $d Data.
     * @return array<string, mixed>
     */
    private function article(\WP_Post $post, array $d): array
    {
        $headline = $this->str($d, 'headline') ?: get_the_title($post);

        if ($headline === '') {
            return [];
        }

        $author_name =
            $this->str($d, 'author_name') ?: (string) get_the_author_meta('display_name', (int) $post->post_author);
        $author_url = $this->str($d, 'author_url') ?: (string) get_author_posts_url((int) $post->post_author);

        $author = ['@type' => 'Person', 'name' => $author_name];
        if ($author_url !== '') {
            $author['url'] = $author_url;
        }

        $node = [
            '@type' => $this->str($d, 'subtype') ?: 'Article',
            'headline' => mb_substr($headline, 0, 110),
            'description' => $this->str($d, 'description') ?: $this->excerpt($post),
            'datePublished' => wp_date('c', (int) strtotime($post->post_date_gmt . ' UTC')),
            'dateModified' => wp_date('c', (int) strtotime($post->post_modified_gmt . ' UTC')),
            'author' => $author,
            'mainEntityOfPage' => ['@type' => 'WebPage', '@id' => get_permalink($post)],
        ];

        $image = $this->str($d, 'image');
        if ($image === '') {
            // Google's ratios (16x9, 4x3, 1x1) when the media library has them, else the large size.
            $urls = array_map(
                static fn(array $v): string => $v[0],
                ArticleProvider::image_ratio_variants((int) get_post_thumbnail_id($post)),
            );
            $node['image'] = $urls ? (count($urls) === 1 ? $urls[0] : $urls) : $this->featured_image($post);
            if ($node['image'] === '') {
                unset($node['image']);
            }
        } else {
            $node['image'] = $image;
        }

        $publisher = OrgSchemaProvider::reference();
        if ($publisher !== null) {
            $node['publisher'] = $publisher;
        }

        return $node;
    }

    /**
     * @param array<string, mixed> $d Data.
     * @return array<string, mixed>
     */
    private function faq(array $d): array
    {
        $entities = [];

        foreach ($this->rows($d, 'items') as $row) {
            $question = $this->str($row, 'question');
            $answer = $this->str($row, 'answer');

            if ($question === '' || $answer === '') {
                continue;
            }

            $entities[] = [
                '@type' => 'Question',
                'name' => $question,
                'acceptedAnswer' => ['@type' => 'Answer', 'text' => $answer],
            ];
        }

        if ($entities === []) {
            return [];
        }

        return ['@type' => 'FAQPage', 'mainEntity' => $entities];
    }

    /**
     * @param array<string, mixed> $d Data.
     * @return array<string, mixed>
     */
    private function recipe(\WP_Post $post, array $d): array
    {
        $name = $this->str($d, 'name') ?: get_the_title($post);
        $ingredients = $this->lines($d, 'ingredients');

        if ($name === '' || $ingredients === []) {
            return [];
        }

        $node = [
            '@type' => 'Recipe',
            'name' => $name,
            'recipeIngredient' => $ingredients,
            'datePublished' => wp_date('c', (int) strtotime($post->post_date_gmt . ' UTC')),
        ];

        $this->put($node, 'description', $this->str($d, 'description') ?: $this->excerpt($post));
        $this->put($node, 'image', $this->str($d, 'image') ?: $this->featured_image($post));
        $this->put($node, 'prepTime', $this->minutes($this->str($d, 'prep_time')));
        $this->put($node, 'cookTime', $this->minutes($this->str($d, 'cook_time')));
        $this->put($node, 'recipeYield', $this->str($d, 'yield'));
        $this->put($node, 'recipeCategory', $this->str($d, 'category'));
        $this->put($node, 'recipeCuisine', $this->str($d, 'cuisine'));
        $this->put($node, 'keywords', $this->str($d, 'keywords'));

        $total = (float) $this->str($d, 'prep_time') + (float) $this->str($d, 'cook_time');
        if ($total > 0) {
            $node['totalTime'] = $this->minutes((string) $total);
        }

        $author = $this->str($d, 'author_name');
        if ($author !== '') {
            $node['author'] = ['@type' => 'Person', 'name' => $author];
        }

        $calories = $this->str($d, 'calories');
        if ($calories !== '') {
            $node['nutrition'] = ['@type' => 'NutritionInformation', 'calories' => $calories];
        }

        $steps = [];
        foreach ($this->lines($d, 'instructions') as $text) {
            $steps[] = ['@type' => 'HowToStep', 'text' => $text];
        }
        if ($steps !== []) {
            $node['recipeInstructions'] = $steps;
        }

        $this->rating($node, $d);

        return $node;
    }

    /**
     * @param array<string, mixed> $d Data.
     * @return array<string, mixed>
     */
    private function event(\WP_Post $post, array $d): array
    {
        $name = $this->str($d, 'name') ?: get_the_title($post);
        $start = $this->datetime($this->str($d, 'start_date'));

        if ($name === '' || $start === '') {
            return [];
        }

        $mode = $this->str($d, 'attendance_mode') ?: 'OfflineEventAttendanceMode';

        $node = [
            '@type' => 'Event',
            'name' => $name,
            'startDate' => $start,
            'eventStatus' => 'https://schema.org/' . ($this->str($d, 'status') ?: 'EventScheduled'),
            'eventAttendanceMode' => 'https://schema.org/' . $mode,
            'url' => get_permalink($post),
        ];

        $this->put($node, 'description', $this->str($d, 'description') ?: $this->excerpt($post));
        $this->put($node, 'image', $this->str($d, 'image') ?: $this->featured_image($post));
        $this->put($node, 'endDate', $this->datetime($this->str($d, 'end_date')));

        $locations = [];
        if ($mode !== 'OnlineEventAttendanceMode') {
            $place = $this->place($d);
            if ($place !== []) {
                $locations[] = $place;
            }
        }
        if ($mode !== 'OfflineEventAttendanceMode' && $this->str($d, 'online_url') !== '') {
            $locations[] = ['@type' => 'VirtualLocation', 'url' => $this->str($d, 'online_url')];
        }
        if ($locations !== []) {
            $node['location'] = count($locations) === 1 ? $locations[0] : $locations;
        }

        $organizer = $this->str($d, 'organizer_name');
        if ($organizer !== '') {
            $node['organizer'] = ['@type' => 'Organization', 'name' => $organizer];
        }

        $offer = $this->offer($d, $this->str($d, 'ticket_url'));
        if ($offer !== []) {
            $node['offers'] = $offer;
        }

        return $node;
    }

    /**
     * @param array<string, mixed> $d Data.
     * @return array<string, mixed>
     */
    private function course(\WP_Post $post, array $d): array
    {
        $name = $this->str($d, 'name') ?: get_the_title($post);
        $description = $this->str($d, 'description');
        $provider = $this->str($d, 'provider_name');

        if ($name === '' || $description === '' || $provider === '') {
            return [];
        }

        $organization = ['@type' => 'Organization', 'name' => $provider];
        $this->put($organization, 'sameAs', $this->str($d, 'provider_url'));

        $node = [
            '@type' => 'Course',
            'name' => $name,
            'description' => $description,
            'provider' => $organization,
            'url' => get_permalink($post),
        ];

        $this->put($node, 'courseCode', $this->str($d, 'course_code'));
        $this->put($node, 'image', $this->str($d, 'image') ?: $this->featured_image($post));

        $offer = $this->offer($d, '');
        if ($offer !== []) {
            $node['offers'] = $offer;
        }

        return $node;
    }

    /**
     * @param array<string, mixed> $d Data.
     * @return array<string, mixed>
     */
    private function video(\WP_Post $post, array $d): array
    {
        $name = $this->str($d, 'name') ?: get_the_title($post);
        $thumbnail = $this->str($d, 'thumbnail_url');
        $uploaded = $this->str($d, 'upload_date');

        if ($name === '' || $thumbnail === '' || $uploaded === '') {
            return [];
        }

        $node = [
            '@type' => 'VideoObject',
            'name' => $name,
            'description' => $this->str($d, 'description') ?: ($this->excerpt($post) ?: $name),
            'thumbnailUrl' => [$thumbnail],
            'uploadDate' => $uploaded,
        ];

        $this->put($node, 'contentUrl', $this->str($d, 'content_url'));
        $this->put($node, 'embedUrl', $this->str($d, 'embed_url'));

        $seconds = (int) round((float) $this->str($d, 'duration'));
        if ($seconds > 0) {
            $node['duration'] = sprintf(
                'PT%dH%dM%dS',
                intdiv($seconds, 3600),
                intdiv($seconds % 3600, 60),
                $seconds % 60,
            );
        }

        return $node;
    }

    /**
     * @param array<string, mixed> $d Data.
     * @return array<string, mixed>
     */
    private function software(\WP_Post $post, array $d): array
    {
        $name = $this->str($d, 'name') ?: get_the_title($post);

        if ($name === '') {
            return [];
        }

        $node = ['@type' => 'SoftwareApplication', 'name' => $name];

        $this->put($node, 'description', $this->str($d, 'description') ?: $this->excerpt($post));
        $this->put($node, 'image', $this->str($d, 'image') ?: $this->featured_image($post));
        $this->put($node, 'applicationCategory', $this->str($d, 'category'));
        $this->put($node, 'operatingSystem', $this->str($d, 'operating_system'));
        $this->put($node, 'downloadUrl', $this->str($d, 'download_url'));

        $offer = $this->offer($d, '');
        if ($offer !== []) {
            $node['offers'] = $offer;
        }

        $this->rating($node, $d);

        return $node;
    }

    /**
     * Product of an ordinary post or page (WooCommerce products get their own provider).
     * Google needs an offer or a rating: without either the node is not printed.
     *
     * @param array<string, mixed> $d Data.
     * @return array<string, mixed>
     */
    private function product(\WP_Post $post, array $d): array
    {
        $name = $this->str($d, 'name') ?: get_the_title($post);

        if ($name === '') {
            return [];
        }

        $node = ['@type' => 'Product', 'name' => $name];

        $this->put($node, 'description', $this->str($d, 'description') ?: $this->excerpt($post));
        $this->put($node, 'image', $this->str($d, 'image') ?: $this->featured_image($post));
        $this->put($node, 'sku', $this->str($d, 'sku'));
        $this->put($node, 'mpn', $this->str($d, 'mpn'));

        $brand = $this->str($d, 'brand');
        if ($brand !== '') {
            $node['brand'] = ['@type' => 'Brand', 'name' => $brand];
        }

        $gtin = preg_replace('/\D+/', '', $this->str($d, 'gtin'));
        if (in_array(strlen((string) $gtin), [8, 12, 13, 14], true)) {
            $node['gtin' . strlen((string) $gtin)] = $gtin;
        }

        $offer = $this->offer($d, (string) get_permalink($post));
        if ($offer !== []) {
            $offer['availability'] = 'https://schema.org/' . ($this->str($d, 'availability') ?: 'InStock');
            $this->put($offer, 'priceValidUntil', $this->str($d, 'price_valid_until'));
            $node['offers'] = $offer;
        }

        $this->rating($node, $d);

        if (!isset($node['offers']) && !isset($node['aggregateRating'])) {
            return [];
        }

        return $node;
    }

    // ──────────────────────────────────────────────
    // HELPERS
    // ──────────────────────────────────────────────

    /**
     * @param array<string, mixed> $data Data.
     */
    private function str(array $data, string $key): string
    {
        $value = $data[$key] ?? '';

        return is_string($value) ? $value : '';
    }

    /**
     * @param array<string, mixed> $data Data.
     * @return array<int, string>
     */
    private function lines(array $data, string $key): array
    {
        $value = $data[$key] ?? [];

        return is_array($value) ? array_values(array_filter($value, 'is_string')) : [];
    }

    /**
     * @param array<string, mixed> $data Data.
     * @return array<int, array<string, mixed>>
     */
    private function rows(array $data, string $key): array
    {
        $value = $data[$key] ?? [];

        return is_array($value) ? array_values(array_filter($value, 'is_array')) : [];
    }

    /**
     * Set a key only when the value is not empty
     *
     * @param array<string, mixed> $node Node.
     */
    private function put(array &$node, string $key, string $value): void
    {
        if ($value !== '') {
            $node[$key] = $value;
        }
    }

    /**
     * Minutes to ISO 8601 duration
     */
    private function minutes(string $value): string
    {
        $minutes = (int) round((float) $value);

        if ($minutes <= 0) {
            return '';
        }

        return sprintf('PT%dH%dM', intdiv($minutes, 60), $minutes % 60);
    }

    /**
     * Form date-time (Y-m-dTH:i, site timezone) to ISO 8601
     */
    private function datetime(string $value): string
    {
        if ($value === '') {
            return '';
        }

        try {
            return (new \DateTimeImmutable($value, wp_timezone()))->format('c');
        } catch (\Exception $e) {
            return '';
        }
    }

    /**
     * @param array<string, mixed> $d Data.
     * @return array<string, mixed>
     */
    private function place(array $d): array
    {
        $address = ['@type' => 'PostalAddress'];
        $this->put($address, 'streetAddress', $this->str($d, 'street'));
        $this->put($address, 'addressLocality', $this->str($d, 'city'));
        $this->put($address, 'postalCode', $this->str($d, 'postal_code'));
        $this->put($address, 'addressCountry', $this->str($d, 'country'));

        $name = $this->str($d, 'location_name');

        if ($name === '' && count($address) === 1) {
            return [];
        }

        $place = ['@type' => 'Place', 'name' => $name !== '' ? $name : $this->str($d, 'city')];

        if (count($address) > 1) {
            $place['address'] = $address;
        }

        return $place;
    }

    /**
     * @param array<string, mixed> $d Data.
     * @return array<string, mixed>
     */
    private function offer(array $d, string $url): array
    {
        $price = $this->str($d, 'price');

        if ($price === '') {
            return [];
        }

        $offer = [
            '@type' => 'Offer',
            'price' => $price,
            'priceCurrency' => strtoupper($this->str($d, 'currency') ?: 'EUR'),
        ];
        $this->put($offer, 'url', $url);

        return $offer;
    }

    /**
     * @param array<string, mixed> $node Node.
     * @param array<string, mixed> $d Data.
     */
    private function rating(array &$node, array $d): void
    {
        $value = $this->str($d, 'rating_value');
        $count = $this->str($d, 'rating_count');

        if ($value === '' || $count === '') {
            return;
        }

        $node['aggregateRating'] = [
            '@type' => 'AggregateRating',
            'ratingValue' => $value,
            'ratingCount' => (int) $count,
        ];
    }

    private function excerpt(\WP_Post $post): string
    {
        if ($post->post_excerpt !== '') {
            return wp_strip_all_tags($post->post_excerpt);
        }

        return wp_trim_words(wp_strip_all_tags($post->post_content), 30, '…');
    }

    private function featured_image(\WP_Post $post): string
    {
        $url = get_the_post_thumbnail_url($post, 'large');

        return is_string($url) ? $url : '';
    }
}
