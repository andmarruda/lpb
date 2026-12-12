<?php
namespace Andmarruda\Lpb\Validation;

use Andmarruda\Lpb\Widgets\WidgetRegistry;

/**
 * Problems in a valid tree that do not stop a save (ADR 25, ADR 28). They are
 * returned with the save, the partial edit and the publish, in the shape of
 * the language report's warnings: {path, message}.
 *
 * - A widget's own warnings (WidgetDefinition::warnings), such as a scene
 *   camera that would show the band around the stage.
 * - Links to #id when no block anchor or anchor widget on the page has that
 *   id. "#" and "#top" are not checked.
 */
final class TreeWarnings
{
    private const UNCHECKED = ['', 'top'];

    /** @var array<int, array{path: string, message: string}> */
    private array $warnings = [];

    /** @var array<string, true> */
    private array $ids = [];

    /** @var array<int, array{path: string, id: string}> */
    private array $links = [];

    public function __construct(private WidgetRegistry $widgets)
    {
    }

    public static function make(): self
    {
        return new self(app(WidgetRegistry::class));
    }

    /**
     * @param array $blocks Nested blocks of a tree that passed TreeValidator
     * @return array<int, array{path: string, message: string}>
     */
    public function of(array $blocks): array
    {
        $this->warnings = [];
        $this->ids = [];
        $this->links = [];

        $this->blocks($blocks, '/blocks');

        $known = array_keys($this->ids);
        sort($known);
        foreach ($this->links as $link) {
            if (!isset($this->ids[$link['id']])) {
                $this->warnings[] = [
                    'path' => $link['path'],
                    'message' => "This link points to #{$link['id']}, which is not on the page. "
                        . ($known === [] ? 'The page has no ids yet: set an anchor on the block it should go to.' : 'The ids on the page are: ' . implode(', ', $known) . '.'),
                ];
            }
        }

        return $this->warnings;
    }

    /**
     * The element ids on a page and where each one is.
     *
     * @param array $blocks Nested blocks
     * @return array<int, array{id: string, path: string, kind: string}>
     */
    public static function anchors(array $blocks, string $path = '/blocks'): array
    {
        $anchors = [];
        foreach (array_values($blocks) as $index => $block) {
            $at = JsonPointer::append($path, $index);
            if (is_string($block['anchor'] ?? null) && $block['anchor'] !== '') {
                $anchors[] = ['id' => $block['anchor'], 'path' => JsonPointer::append($at, 'anchor'), 'kind' => 'block'];
            }
            foreach (array_values($block['widgets'] ?? []) as $position => $widget) {
                if (($widget['widget'] ?? null) === 'anchor' && is_string($widget['config']['id'] ?? null)) {
                    $anchors[] = ['id' => $widget['config']['id'], 'path' => JsonPointer::append($at, 'widgets', $position, 'config', 'id'), 'kind' => 'widget'];
                }
            }
            array_push($anchors, ...self::anchors($block['children'] ?? [], JsonPointer::append($at, 'children')));
        }
        return $anchors;
    }

    private function blocks(array $blocks, string $path): void
    {
        foreach (array_values($blocks) as $index => $block) {
            if (!is_array($block)) {
                continue;
            }
            $at = JsonPointer::append($path, $index);
            if (is_string($block['anchor'] ?? null) && $block['anchor'] !== '') {
                $this->ids[$block['anchor']] = true;
            }
            foreach (array_values(is_array($block['widgets'] ?? null) ? $block['widgets'] : []) as $position => $widget) {
                if (is_array($widget)) {
                    $this->widget($widget, JsonPointer::append($at, 'widgets', $position));
                }
            }
            $this->blocks(is_array($block['children'] ?? null) ? $block['children'] : [], JsonPointer::append($at, 'children'));
        }
    }

    private function widget(array $widget, string $path): void
    {
        $name = $widget['widget'] ?? null;
        $config = is_array($widget['config'] ?? null) ? $widget['config'] : [];
        $configPath = JsonPointer::append($path, 'config');

        if ($name === 'anchor' && is_string($config['id'] ?? null)) {
            $this->ids[$config['id']] = true;
        }

        $definition = is_string($name) ? $this->widgets->get($name) : null;
        if ($definition !== null) {
            foreach ($definition->warnings($config) as $warning) {
                $this->warnings[] = ['path' => $configPath . ($warning['path'] ?? ''), 'message' => (string) $warning['message']];
            }
        }

        $this->links($config, $configPath);
    }

    /**
     * Every in-page link in a config: url fields and href attributes in
     * rich text.
     */
    private function links(array $value, string $path): void
    {
        foreach ($value as $key => $item) {
            $at = JsonPointer::append($path, (string) $key);
            if (is_array($item)) {
                $this->links($item, $at);
                continue;
            }
            if (!is_string($item)) {
                continue;
            }
            if ($key === 'url' && str_starts_with($item, '#')) {
                $this->link(substr($item, 1), $at);
            } elseif (str_contains($item, 'href=')) {
                preg_match_all('/href\s*=\s*(["\'])#([^"\']*)\1/i', $item, $matches);
                foreach ($matches[2] as $id) {
                    $this->link($id, $at);
                }
            }
        }
    }

    private function link(string $id, string $path): void
    {
        $id = rawurldecode($id);
        if (!in_array($id, self::UNCHECKED, true)) {
            $this->links[] = ['path' => $path, 'id' => $id];
        }
    }
}
