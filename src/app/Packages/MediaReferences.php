<?php
namespace Andmarruda\Lpb\Packages;

use Andmarruda\Lpb\Validation\JsonPointer;

/**
 * Finds and rewrites media references in widget configs (ADR 21).
 *
 * A reference is {"$media": id} or {"$media": id, "part": name}. A schema
 * field marked "x-lpb-media": true holds one; marked() walks a JSON schema
 * alongside a config to list the references sitting under such fields.
 * Paths are JSON pointers relative to the config.
 */
final class MediaReferences
{
    public static function isReference(mixed $value): bool
    {
        if (!is_array($value) || !array_key_exists('$media', $value) || !(is_int($value['$media']) || is_string($value['$media']))) {
            return false;
        }
        $keys = array_keys($value);
        sort($keys);
        return $keys === ['$media'] || ($keys === ['$media', 'part'] && is_string($value['part']));
    }

    /**
     * Every reference in a value.
     *
     * @return array<string, array> References by path
     */
    public static function find(mixed $value, string $path = ''): array
    {
        if (!is_array($value)) {
            return [];
        }
        if (self::isReference($value)) {
            return [$path => $value];
        }
        $found = [];
        foreach ($value as $key => $item) {
            $found += self::find($item, JsonPointer::append($path, $key));
        }
        return $found;
    }

    /**
     * Paths of the references that sit under fields marked "x-lpb-media".
     *
     * @param array $schema JSON schema of the value
     * @param mixed $value
     * @param string $path
     * @return string[]
     */
    public static function marked(array $schema, mixed $value, string $path = ''): array
    {
        if (($schema['x-lpb-media'] ?? false) === true) {
            return array_keys(self::find($value, $path));
        }

        $paths = [];
        foreach (['anyOf', 'oneOf', 'allOf'] as $keyword) {
            foreach ((array) ($schema[$keyword] ?? []) as $branch) {
                if (is_array($branch)) {
                    array_push($paths, ...self::marked($branch, $value, $path));
                }
            }
        }
        if (!is_array($value)) {
            return $paths;
        }

        if (array_is_list($value) && is_array($schema['items'] ?? null)) {
            foreach ($value as $index => $item) {
                array_push($paths, ...self::marked($schema['items'], $item, JsonPointer::append($path, $index)));
            }
            return array_values(array_unique($paths));
        }

        $properties = is_array($schema['properties'] ?? null) ? $schema['properties'] : [];
        $additional = is_array($schema['additionalProperties'] ?? null) ? $schema['additionalProperties'] : null;
        foreach ($value as $key => $item) {
            $field = $properties[$key] ?? $additional;
            if (is_array($field)) {
                array_push($paths, ...self::marked($field, $item, JsonPointer::append($path, $key)));
            }
        }
        return array_values(array_unique($paths));
    }

    /**
     * Replace every reference with what $map returns for it.
     *
     * @param mixed $value
     * @param callable(array $reference, string $path): ?array $map Null removes the reference
     * @param string $path
     * @return mixed
     */
    public static function rewrite(mixed $value, callable $map, string $path = ''): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        if (self::isReference($value)) {
            return $map($value, $path);
        }
        $list = array_is_list($value);
        foreach ($value as $key => $item) {
            $rewritten = self::rewrite($item, $map, JsonPointer::append($path, $key));
            if ($rewritten === null && is_array($item) && self::isReference($item)) {
                unset($value[$key]);
            } else {
                $value[$key] = $rewritten;
            }
        }
        return $list ? array_values($value) : $value;
    }

    /**
     * Call $visit for each widget instance of nested blocks.
     *
     * @param array $blocks
     * @param callable(array $instance, string $path): ?array $visit Returns the instance to keep, or null to drop it
     * @param string $path JSON pointer of the blocks
     * @return array The blocks with the returned instances
     */
    public static function eachWidget(array $blocks, callable $visit, string $path = '/blocks'): array
    {
        foreach ($blocks as $index => $block) {
            $at = JsonPointer::append($path, $index);
            $widgets = [];
            foreach ($block['widgets'] ?? [] as $w => $instance) {
                $kept = $visit($instance, JsonPointer::append($at, 'widgets', $w));
                if ($kept !== null) {
                    $widgets[] = $kept;
                }
            }
            if (isset($block['widgets'])) {
                $block['widgets'] = $widgets;
            }
            $block['children'] = self::eachWidget($block['children'] ?? [], $visit, JsonPointer::append($at, 'children'));
            $blocks[$index] = $block;
        }
        return $blocks;
    }
}
