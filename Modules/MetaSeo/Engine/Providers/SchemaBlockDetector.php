<?php

/**
 * Detects JSON-LD printed by seopulse/schema blocks inside post content.
 *
 * @package SEOPulse\Modules\MetaSeo\Engine\Providers
 * @since 1.8.0
 */

declare(strict_types=1);

namespace SEOPulse\Modules\MetaSeo\Engine\Providers;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * SchemaBlockDetector — a validated seopulse/schema block wins over the automatic providers.
 *
 * HowTo (decision, 2.2.0): the detector still reads a HowTo node of a hand-written block. The block prints what the
 * author validated (Assets::render_schema_block()), so the headless payload must carry the same node, or the two
 * front ends would differ. Google no longer shows HowTo rich results (2023): the plugin generates none itself, and the
 * block editor warns the author (assets/src/blocks/schema/deprecatedTypes.ts). Nothing is removed or blocked.
 */
final class SchemaBlockDetector
{
    /**
     * Parsed nodes per content hash (parse_blocks() is expensive and called by several providers).
     *
     * @var array<string, array<int, array<string, mixed>>>
     */
    private static array $cache = [];

    /**
     * Whether a seopulse/schema block outputs a node of the given schema.org type.
     *
     * @param string $content Post content.
     * @param string $type Schema.org type, e.g. "FAQPage".
     *
     * @return bool
     */
    public static function has_type(string $content, string $type): bool
    {
        return !empty(self::nodes($content, [$type]));
    }

    /**
     * Nodes printed by validated seopulse/schema blocks, optionally filtered by type.
     *
     * Mirrors Assets::render_schema_block(): only validated blocks holding a JSON object print anything.
     *
     * @param string $content Post content.
     * @param array<string> $types Types to keep; empty keeps all.
     *
     * @return array<int, array<string, mixed>> Nodes without @context.
     */
    public static function nodes(string $content, array $types = []): array
    {
        // Quick string check before the expensive parse_blocks().
        if ($content === '' || strpos($content, '<!-- wp:seopulse/schema') === false) {
            return [];
        }

        $key = md5($content);

        if (!isset(self::$cache[ $key ])) {
            if (count(self::$cache) >= 5) {
                self::$cache = [];
            }

            self::$cache[ $key ] = self::parse_nodes($content);
        }

        if (empty($types)) {
            return self::$cache[ $key ];
        }

        return array_values(
            array_filter(
                self::$cache[ $key ],
                static fn (array $node): bool => self::matches($node, $types),
            ),
        );
    }

    /**
     * Parses every validated seopulse/schema block of the content.
     *
     * @param string $content Post content.
     *
     * @return array<int, array<string, mixed>> Nodes without @context.
     */
    private static function parse_nodes(string $content): array
    {
        $nodes = [];

        foreach (self::collect(parse_blocks($content)) as $block) {
            $attrs = $block['attrs'] ?? [];

            if (empty($attrs['isValidated'])) {
                continue;
            }

            $decoded = json_decode((string) ($attrs['schemaJson'] ?? ''), true);

            if (!is_array($decoded) || empty($decoded) || isset($decoded[0])) {
                continue;
            }

            $candidates = isset($decoded['@graph']) && is_array($decoded['@graph']) ? $decoded['@graph'] : [$decoded];

            foreach ($candidates as $node) {
                if (!is_array($node)) {
                    continue;
                }

                unset($node['@context']);

                $nodes[] = $node;
            }
        }

        return $nodes;
    }

    /**
     * @param array<string, mixed> $node Schema node.
     * @param array<string> $types Accepted types.
     *
     * @return bool
     */
    private static function matches(array $node, array $types): bool
    {
        $node_types = (array) ($node['@type'] ?? []);

        return !empty(array_intersect($types, array_map('strval', $node_types)));
    }

    /**
     * Flattens parsed blocks (including nested ones) down to seopulse/schema blocks.
     *
     * @param array<int, array<string, mixed>> $blocks Parsed blocks.
     *
     * @return array<int, array<string, mixed>>
     */
    private static function collect(array $blocks): array
    {
        $found = [];

        foreach ($blocks as $block) {
            if (($block['blockName'] ?? '') === 'seopulse/schema') {
                $found[] = $block;
            }

            if (!empty($block['innerBlocks'])) {
                $found = array_merge($found, self::collect($block['innerBlocks']));
            }
        }

        return $found;
    }
}
