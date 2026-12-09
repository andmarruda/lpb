<?php
namespace Andmarruda\Lpb\Locales;

use Andmarruda\Lpb\Packages\MediaReferences;
use Andmarruda\Lpb\Support\Ulid;
use Andmarruda\Lpb\Validation\JsonPointer;
use Andmarruda\Lpb\Widgets\WidgetRegistry;

/**
 * Finds the text language versions translate (ADR 22) by walking a widget's
 * JSON schema alongside its config, as MediaReferences does for media.
 *
 * A field is translatable when its schema has "x-lpb-translatable": true,
 * or is rich text ("x-lpb-type": "richText") not marked false. Under such
 * a field, a non-empty string, each non-empty string of a list, and a media
 * reference of a media field are translatable values. Paths are JSON
 * pointers relative to the config.
 */
final class TranslatableFields
{
    public static function isMarked(array $schema): bool
    {
        $mark = $schema['x-lpb-translatable'] ?? null;
        return $mark === true || ($mark === null && ($schema['x-lpb-type'] ?? null) === 'richText');
    }

    /**
     * Translatable values of a config, by path.
     *
     * @param array $schema JSON schema of the value
     * @param mixed $value
     * @param string $path
     * @return array<string, mixed> The default-language value, by path
     */
    public static function paths(array $schema, mixed $value, string $path = ''): array
    {
        if (self::isMarked($schema)) {
            return self::values($schema, $value, $path);
        }

        $found = [];
        foreach (self::branches($schema) as $branch) {
            $found += self::paths($branch, $value, $path);
        }
        foreach (self::children($schema, $value) as $key => [$field, $item]) {
            $found += self::paths($field, $item, JsonPointer::append($path, $key));
        }
        return $found;
    }

    /**
     * Paths of plain strings under string fields that carry no
     * translatable mark at all: likely text the widget forgot to mark.
     * Strings with an enum, a pattern, a format or an x-lpb-type (URLs,
     * colours) are not text.
     *
     * @return string[]
     */
    public static function unmarked(array $schema, mixed $value, string $path = ''): array
    {
        if (array_key_exists('x-lpb-translatable', $schema) || self::isMarked($schema)) {
            return [];
        }
        if (is_string($value)) {
            $plain = ($schema['type'] ?? null) === 'string'
                && !array_key_exists('enum', $schema) && !array_key_exists('pattern', $schema)
                && !array_key_exists('format', $schema) && !array_key_exists('x-lpb-type', $schema);
            return $plain && trim($value) !== '' ? [$path] : [];
        }

        $found = [];
        foreach (self::children($schema, $value) as $key => [$field, $item]) {
            array_push($found, ...self::unmarked($field, $item, JsonPointer::append($path, $key)));
        }
        return $found;
    }

    /**
     * Every translatable value of a tree's widgets, in tree order. Widgets
     * that are not registered are skipped.
     *
     * @param array $blocks Nested blocks
     * @return array<string, array{node: string, widget: string, path: string, source: mixed}> By translation key
     */
    public static function ofTree(array $blocks, WidgetRegistry $widgets): array
    {
        $found = [];
        MediaReferences::eachWidget($blocks, function (array $instance) use ($widgets, &$found) {
            $name = (string) ($instance['widget'] ?? '');
            if (!$widgets->has($name) || !isset($instance['id'])) {
                return $instance;
            }
            $node = self::node((string) $instance['id']);
            foreach (self::paths($widgets->schema($name), $instance['config'] ?? [], '') as $path => $source) {
                $found[Translations::key($node, $path)] = ['node' => $node, 'widget' => $name, 'path' => $path, 'source' => $source];
            }
            return $instance;
        });
        return $found;
    }

    /**
     * Node ids as translation keys hold them: ULIDs uppercase.
     */
    public static function node(string $id): string
    {
        return Ulid::isValid($id) ? Ulid::normalize($id) : $id;
    }

    private static function values(array $schema, mixed $value, string $path): array
    {
        if (is_string($value)) {
            return trim($value) === '' ? [] : [$path => $value];
        }
        if (($schema['x-lpb-media'] ?? false) === true && MediaReferences::isReference($value)) {
            return [$path => $value];
        }
        $found = [];
        if (is_array($value) && array_is_list($value)) {
            foreach ($value as $index => $item) {
                if (is_string($item) && trim($item) !== '') {
                    $found[JsonPointer::append($path, $index)] = $item;
                }
            }
        }
        return $found;
    }

    /**
     * @return array<int, array>
     */
    private static function branches(array $schema): array
    {
        $branches = [];
        foreach (['anyOf', 'oneOf', 'allOf'] as $keyword) {
            foreach ((array) ($schema[$keyword] ?? []) as $branch) {
                if (is_array($branch)) {
                    $branches[] = $branch;
                }
            }
        }
        return $branches;
    }

    /**
     * Schema and value of each child of an object or a list.
     *
     * @return array<string|int, array{0: array, 1: mixed}>
     */
    private static function children(array $schema, mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }
        $children = [];
        if (array_is_list($value) && $value !== []) {
            $items = is_array($schema['items'] ?? null) ? $schema['items'] : null;
            foreach ($value as $index => $item) {
                if ($items !== null) {
                    $children[$index] = [$items, $item];
                }
            }
            return $children;
        }

        // Schema order first: stored configs may come back with their keys
        // reordered (MySQL JSON columns), so the order never depends on them
        $properties = is_array($schema['properties'] ?? null) ? $schema['properties'] : [];
        foreach ($properties as $key => $field) {
            if (is_array($field) && array_key_exists($key, $value)) {
                $children[$key] = [$field, $value[$key]];
            }
        }
        $additional = is_array($schema['additionalProperties'] ?? null) ? $schema['additionalProperties'] : null;
        if ($additional !== null) {
            $rest = array_diff_key($value, $properties);
            ksort($rest, SORT_STRING);
            foreach ($rest as $key => $item) {
                $children[$key] = [$additional, $item];
            }
        }
        return $children;
    }
}
