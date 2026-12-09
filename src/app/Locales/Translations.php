<?php
namespace Andmarruda\Lpb\Locales;

use Andmarruda\Lpb\Exceptions\InvalidValueException;
use Andmarruda\Lpb\Packages\MediaReferences;
use Andmarruda\Lpb\Widgets\WidgetRegistry;

/**
 * Translations of a language version (ADR 22): keys, pointers into widget
 * configs, source hashes and applying them to a tree.
 *
 * A key is "<node id>:<json pointer>", e.g. "01JC…:/items/0/title". A
 * stored translation is ['value' => …, 'source' => hash of the default
 * text it was made from]; the hash tells a stale translation from a
 * current one.
 */
final class Translations
{
    public static function key(string $node, string $pointer): string
    {
        return TranslatableFields::node($node) . ':' . $pointer;
    }

    /**
     * @return array{0: string, 1: string}|null [node id, pointer], null when the key is malformed
     */
    public static function parse(mixed $key): ?array
    {
        if (!is_string($key) || !str_contains($key, ':')) {
            return null;
        }
        [$node, $pointer] = explode(':', $key, 2);
        if ($node === '' || $pointer === '' || $pointer[0] !== '/') {
            return null;
        }
        return [TranslatableFields::node($node), $pointer];
    }

    /**
     * A key with its node id normalized, or null when malformed.
     */
    public static function normalizeKey(mixed $key): ?string
    {
        $parsed = self::parse($key);
        return $parsed === null ? null : self::key(...$parsed);
    }

    /**
     * Hash of a default-language value, independent of object key order
     * (JSON columns may reorder keys).
     */
    public static function hash(mixed $value): string
    {
        return sha1(json_encode(self::canonical($value), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    /**
     * Set the value at an existing pointer of a config.
     *
     * @throws InvalidValueException When the pointer does not resolve
     */
    public static function set(array $config, string $pointer, mixed $value): array
    {
        return self::change($config, self::segments($pointer), $value, $pointer);
    }

    /**
     * The tree with translations applied; a translatable value without a
     * translation keeps the default text and is reported as missing.
     *
     * A stale translation (the default text changed since it was saved) is
     * reported, and still applied, except inside list items: their keys are
     * indexes, so after a reorder or removal it may belong to another item,
     * and the default text is kept instead.
     *
     * @param array $blocks Nested blocks
     * @param array<string, array{value: mixed, source?: string}> $translations Stored translations by key
     * @return array{blocks: array, missing: string[], stale: string[]}
     */
    public static function apply(array $blocks, array $translations, WidgetRegistry $widgets): array
    {
        $missing = [];
        $stale = [];
        $blocks = MediaReferences::eachWidget($blocks, function (array $instance) use ($translations, $widgets, &$missing, &$stale) {
            $name = (string) ($instance['widget'] ?? '');
            if (!$widgets->has($name) || !isset($instance['id']) || !is_array($instance['config'] ?? null)) {
                return $instance;
            }
            foreach (TranslatableFields::paths($widgets->schema($name), $instance['config']) as $path => $source) {
                $key = self::key((string) $instance['id'], (string) $path);
                $entry = $translations[$key] ?? null;
                if (!is_array($entry) || !array_key_exists('value', $entry)) {
                    $missing[] = $key;
                    continue;
                }
                if (($entry['source'] ?? null) !== self::hash($source)) {
                    $stale[] = $key;
                    if (preg_match('#/\d+(/|$)#', (string) $path)) {
                        continue;
                    }
                }
                $instance['config'] = self::set($instance['config'], (string) $path, $entry['value']);
            }
            return $instance;
        });
        return ['blocks' => $blocks, 'missing' => $missing, 'stale' => $stale];
    }

    /**
     * Stored translations (key => ['value' => …]) as values by key.
     *
     * @param array<string, array{value: mixed, source?: string}> $translations
     * @return array<string, mixed>
     */
    public static function values(array $translations): array
    {
        return array_map(fn ($entry) => is_array($entry) && array_key_exists('value', $entry) ? $entry['value'] : null, $translations);
    }

    /**
     * Rewrite the node ids of translation keys; keys of unknown nodes are dropped.
     *
     * @param array<string, mixed> $translations By key
     * @param array<string, string> $map New node ids by old (uppercase) node id
     */
    public static function renumber(array $translations, array $map): array
    {
        $renumbered = [];
        foreach ($translations as $key => $entry) {
            $parsed = self::parse((string) $key);
            if ($parsed !== null && isset($map[strtoupper($parsed[0])])) {
                $renumbered[self::key($map[strtoupper($parsed[0])], $parsed[1])] = $entry;
            }
        }
        return $renumbered;
    }

    /**
     * @return string[]
     */
    private static function segments(string $pointer): array
    {
        return array_map(fn (string $s) => str_replace(['~1', '~0'], ['/', '~'], $s), explode('/', substr($pointer, 1)));
    }

    private static function change(mixed $container, array $segments, mixed $value, string $pointer): array
    {
        $segment = array_shift($segments);
        if (!is_array($container)) {
            throw new InvalidValueException("The path {$pointer} does not resolve.");
        }
        $key = array_is_list($container) && $container !== []
            ? (ctype_digit((string) $segment) && (int) $segment < count($container) ? (int) $segment : null)
            : (array_key_exists($segment, $container) ? $segment : null);
        if ($key === null) {
            throw new InvalidValueException("The path {$pointer} does not resolve.");
        }
        $container[$key] = $segments === [] ? $value : self::change($container[$key], $segments, $value, $pointer);
        return $container;
    }

    private static function canonical(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        if (!array_is_list($value)) {
            ksort($value, SORT_STRING);
        }
        return array_map(fn ($item) => self::canonical($item), $value);
    }
}
