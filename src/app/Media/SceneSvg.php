<?php
namespace Andmarruda\Lpb\Media;

use Andmarruda\Lpb\Exceptions\InvalidValueException;
use Andmarruda\Lpb\Widgets\Library\Scene;
use Andmarruda\Lpb\Widgets\Schema;
use DOMDocument;
use DOMElement;
use DOMNode;
use enshrined\svgSanitize\Sanitizer;

/**
 * Splits a layered SVG drawing into one standalone SVG per layer (ADR 18).
 *
 * The drawing is parsed without a DTD or network access and within element
 * and depth limits, cleaned by enshrined/svg-sanitize and by the rules below
 * (links only to #fragments and data: images, no @import or external url()
 * in CSS, no event handlers, scripts or href animations), and re-serialized.
 *
 * Every top-level <g id> is a part with the drawing's viewBox (or the one of
 * its data-lpb-box) and only the definitions it refers to. Groups without
 * an id and content outside groups are the part "base", at the bottom.
 */
final class SceneSvg
{
    public const MAX_ELEMENTS = 20000;

    public const MAX_DEPTH = 64;

    /** Largest coordinate accepted in a viewBox, box or origin */
    public const MAX_COORDINATE = 1000000;

    /** A part name: a lowercased group id */
    public const PART_NAME = Schema::PART_PATTERN;

    private const SVG = 'http://www.w3.org/2000/svg';

    private const DATA_IMAGE = '#^\s*data:image/(png|jpeg|webp|avif)[;,]#i';

    private const ANIMATIONS = ['animate', 'set', 'animatemotion', 'animatetransform', 'animatecolor'];

    private const SKIPPED = ['title', 'desc', 'metadata'];

    /** Attributes of the root that a part does not copy */
    private const ROOT_OWN = ['id', 'x', 'y', 'width', 'height', 'viewbox', 'version', 'baseprofile'];

    /**
     * Sanitize and split a drawing.
     *
     * @return array{svg: string, width: float, height: float, aspect: string,
     *               parts: array<int, array{name: string, svg: string, width: float, height: float}>,
     *               layers: array<int, array>}
     * @throws InvalidValueException When the drawing is unsafe, too large or cannot be split
     */
    public static function import(string $svg): array
    {
        // enshrined does not know WebP and AVIF data images; the rules below allow them
        $sanitizer = new class () extends Sanitizer {
            protected function isHrefSafeValue($value)
            {
                return parent::isHrefSafeValue($value) || preg_match('#^data:image/(webp|avif)[;,]#i', (string) $value) === 1;
            }
        };
        $sanitizer->removeRemoteReferences(true);
        // Checked first: enshrined would strip a DOCTYPE instead of refusing it
        self::load($svg);
        $clean = $sanitizer->sanitize($svg);
        if (!is_string($clean) || trim($clean) === '') {
            throw new InvalidValueException('The SVG could not be sanitized.');
        }

        $doc = self::load($clean);
        $root = $doc->documentElement;
        self::clean($root);
        [$minX, $minY, $width, $height] = $viewBox = self::viewBox($root);

        $ids = [];
        foreach ($doc->getElementsByTagName('*') as $element) {
            if ($element->hasAttribute('id')) {
                $ids[$element->getAttribute('id')] ??= $element;
            }
        }

        $styles = [];
        $base = [];
        $groups = [];
        foreach (self::children($root) as $child) {
            $name = strtolower($child->localName);
            if ($name === 'defs') {
                foreach (self::children($child) as $definition) {
                    if (strtolower($definition->localName) === 'style') {
                        $styles[] = $definition;
                    }
                }
            } elseif ($name === 'style') {
                $styles[] = $child;
            } elseif (in_array($name, self::SKIPPED, true)) {
                continue;
            } elseif ($name === 'g' && $child->getAttribute('id') !== '') {
                if (!$child->hasAttribute('data-lpb-skip')) {
                    $groups[] = $child;
                }
            } else {
                $base[] = $child;
            }
        }

        $invalid = array_filter($groups, fn (DOMElement $g) => !preg_match('/' . self::PART_NAME . '/', strtolower($g->getAttribute('id'))));
        if ($invalid !== []) {
            throw new InvalidValueException('Group ids must be lowercase letters, digits and hyphens, at most 40 characters: ' . implode(', ', array_map(fn (DOMElement $g) => $g->getAttribute('id'), $invalid)) . '.');
        }
        $layerCount = count($groups) + ($base === [] ? 0 : 1);
        if ($layerCount === 0) {
            throw new InvalidValueException('The SVG has nothing to import.');
        }
        if ($layerCount > Scene::MAX_LAYERS) {
            $extra = array_slice($groups, Scene::MAX_LAYERS - ($base === [] ? 0 : 1));
            throw new InvalidValueException('A scene has at most ' . Scene::MAX_LAYERS . ' layers; remove or merge these groups: ' . implode(', ', array_map(fn (DOMElement $g) => $g->getAttribute('id'), $extra)) . '.');
        }

        $make = fn (array $content, array $box) => self::part($root, $content, $box, $styles, $ids);
        $parts = [];
        $layers = [];
        if ($base !== []) {
            $parts[] = ['name' => 'base'] + $make($base, $viewBox);
            $layers[] = self::layer('image', ['base'], '', $viewBox, null, null, null);
        }

        foreach ($groups as $group) {
            $name = strtolower($group->getAttribute('id'));
            $box = $group->hasAttribute('data-lpb-box') ? self::box($group, $name) : null;
            $partBox = $box ?? $viewBox;

            if ($group->hasAttribute('data-lpb-frames')) {
                $frames = array_values(array_filter(self::children($group), fn (DOMElement $e) => strtolower($e->localName) === 'g'));
                if (count($frames) < 2 || count($frames) > Scene::MAX_FRAMES) {
                    throw new InvalidValueException("The frames group '{$name}' needs between 2 and " . Scene::MAX_FRAMES . ' child groups.');
                }
                $names = [];
                foreach ($frames as $index => $frame) {
                    $names[] = $frameName = "{$name}-" . ($index + 1);
                    if (!preg_match('/' . self::PART_NAME . '/', $frameName)) {
                        throw new InvalidValueException("The frame name '{$frameName}' is longer than 40 characters; shorten the id of '{$name}'.");
                    }
                    // The frame keeps the transform and paint of its group
                    $wrapper = $group->cloneNode(false);
                    $wrapper->appendChild($frame->cloneNode(true));
                    $parts[] = ['name' => $frameName] + $make([$wrapper], $partBox);
                }
                $type = 'frames';
            } else {
                $parts[] = ['name' => $name] + $make([$group], $partBox);
                $names = [$name];
                $type = 'image';
            }

            $layers[] = self::layer($type, $names, self::title($group), $viewBox, $box, self::origin($group, $name, $partBox), self::depth($group, $name));
        }

        $seen = [];
        foreach ($parts as $part) {
            if (isset($seen[$part['name']])) {
                throw new InvalidValueException("Two parts are named '{$part['name']}'; group ids must be unique, ignoring case, and 'base' is used by content outside groups.");
            }
            $seen[$part['name']] = true;
        }

        return [
            'svg' => $doc->saveXML($root),
            'width' => $width,
            'height' => $height,
            'aspect' => self::aspect($width, $height),
            'background_color' => self::background($base, $viewBox),
            'parts' => $parts,
            'layers' => $layers,
        ];
    }

    /**
     * The suggested scene config of an import, its parts referenced in media $mediaId.
     */
    public static function scene(array $import, int|string $mediaId): array
    {
        $layers = [];
        foreach ($import['layers'] as $z => $layer) {
            $refs = array_map(fn (string $part) => ['$media' => $mediaId, 'part' => $part], $layer['parts']);
            $entry = ['type' => $layer['type']];
            if ($layer['type'] === 'frames') {
                $entry['frames'] = array_map(fn (array $ref) => ['image' => $ref], $refs);
            } else {
                $entry['media'] = $refs[0];
            }
            $layers[] = $entry + array_filter([
                'alt' => $layer['alt'] === '' ? null : $layer['alt'],
                'z' => $z,
                'placements' => [$layer['placement']],
                'origin' => $layer['origin'],
                'depth' => $layer['depth'],
            ], fn ($value) => $value !== null);
        }
        return array_filter([
            'aspect' => $import['aspect'],
            'background_color' => $import['background_color'] ?? null,
        ], fn ($value) => $value !== null) + ['layers' => $layers];
    }

    /**
     * What an agent should know about the suggested config (ADR 25), such
     * as the ratio written reduced.
     *
     * @return array{aspect_note?: string}
     */
    public static function notes(array $import): array
    {
        $width = $import['width'] ?? 0;
        $height = $import['height'] ?? 0;
        $aspect = $import['aspect'] ?? 'none';
        if ($aspect === 'none' || floor($width) !== $width || floor($height) !== $height) {
            return [];
        }
        $size = (int) $width . ':' . (int) $height;
        return $size === $aspect ? [] : ['aspect_note' => "{$aspect} is the same ratio as the drawing's {$size}, written reduced."];
    }

    /**
     * The drawing's background: a first base element that is a rect over
     * the whole viewBox with a solid hex fill.
     *
     * @param DOMElement[] $base Elements outside groups, in order
     */
    private static function background(array $base, array $viewBox): ?string
    {
        $first = $base[0] ?? null;
        if (!$first instanceof DOMElement || strtolower($first->localName) !== 'rect') {
            return null;
        }
        [$minX, $minY, $width, $height] = $viewBox;
        $length = fn (string $attribute, float $full): ?float => match (true) {
            $first->getAttribute($attribute) === '' => in_array($attribute, ['x', 'y'], true) ? 0.0 : null,
            str_ends_with($first->getAttribute($attribute), '%') => (float) $first->getAttribute($attribute) / 100 * $full,
            is_numeric($first->getAttribute($attribute)) => (float) $first->getAttribute($attribute),
            default => null,
        };
        $x = $length('x', $width);
        $y = $length('y', $height);
        $w = $length('width', $width);
        $h = $length('height', $height);
        if ($x === null || $y === null || $w === null || $h === null || $x > $minX || $y > $minY || $x + $w < $minX + $width || $y + $h < $minY + $height) {
            return null;
        }
        $fill = $first->getAttribute('fill');
        if (preg_match('/(?:^|;)\s*fill\s*:\s*([^;]+)/i', $first->getAttribute('style'), $match)) {
            $fill = $match[1];
        }
        $fill = strtolower(trim($fill));
        if (!preg_match('/^#([0-9a-f]{3}|[0-9a-f]{6})$/', $fill)) {
            return null;
        }
        return strlen($fill) === 4 ? '#' . $fill[1] . $fill[1] . $fill[2] . $fill[2] . $fill[3] . $fill[3] : $fill;
    }

    /**
     * Parse without a DTD, entities or network access, within the limits.
     */
    private static function load(string $xml): DOMDocument
    {
        if (preg_match('/<!(DOCTYPE|ENTITY)/i', $xml)) {
            throw new InvalidValueException('SVG files with a DOCTYPE or entities are not accepted.');
        }

        $doc = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        try {
            $loaded = $doc->loadXML($xml, LIBXML_NONET);
            $errors = libxml_get_errors();
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        if (!$loaded) {
            throw new InvalidValueException(self::parseError($errors[0] ?? null));
        }
        $root = $doc->documentElement;
        if (!$root instanceof DOMElement || $doc->doctype !== null || $root->localName !== 'svg' || $root->namespaceURI !== self::SVG) {
            throw new InvalidValueException('The file is not an SVG: its root element must be <svg> in the SVG namespace (xmlns="http://www.w3.org/2000/svg").');
        }

        $count = 0;
        $walk = function (DOMElement $element, int $depth) use (&$walk, &$count): void {
            if (++$count > self::MAX_ELEMENTS) {
                throw new InvalidValueException('The SVG has more than ' . self::MAX_ELEMENTS . ' elements.');
            }
            if ($depth > self::MAX_DEPTH) {
                throw new InvalidValueException('The SVG is nested deeper than ' . self::MAX_DEPTH . ' levels.');
            }
            foreach (self::children($element) as $child) {
                $walk($child, $depth + 1);
            }
        };
        $walk($root, 1);

        return $doc;
    }

    /**
     * The rules enshrined/svg-sanitize does not cover, on every element.
     */
    private static function clean(DOMElement $element): void
    {
        foreach (self::children($element) as $child) {
            $name = strtolower($child->localName);
            if (in_array($name, ['script', 'foreignobject'], true)
                || (in_array($name, self::ANIMATIONS, true) && str_ends_with(strtolower($child->getAttribute('attributeName')), 'href'))) {
                $element->removeChild($child);
                continue;
            }
            self::clean($child);
        }

        foreach (iterator_to_array($element->attributes) as $attribute) {
            $name = strtolower($attribute->localName);
            $value = $attribute->value;
            if (str_starts_with($name, 'on')
                || ($name === 'href' && !str_starts_with(trim($value), '#') && !preg_match(self::DATA_IMAGE, $value))) {
                $element->removeAttributeNode($attribute);
            } elseif ($name === 'style' || stripos($value, 'url(') !== false || str_contains($value, '\\')) {
                $attribute->namespaceURI
                    ? $element->setAttributeNS($attribute->namespaceURI, $attribute->nodeName, self::css($value))
                    : $element->setAttribute($attribute->nodeName, self::css($value));
            }
        }

        if (strtolower($element->localName) === 'style') {
            $element->textContent = self::css($element->textContent);
        }
    }

    /**
     * CSS without comments, escapes, @import or url() other than #fragments.
     */
    /**
     * CSS that can only point inside the drawing: url(#id) with a plain id is
     * kept, every other url() becomes none, and a drawing whose CSS could
     * still load something (image-set(), @import, a scheme) is refused.
     */
    private static function css(string $css): string
    {
        $css = str_replace('\\', '', preg_replace('#/\*.*?(\*/|$)#s', '', $css));
        $fragments = [];
        $css = preg_replace_callback('/url\(\s*([\'"]?)#([A-Za-z0-9_.:-]+)\1\s*\)/i', function (array $m) use (&$fragments) {
            $fragments[] = "url(#{$m[2]})";
            return "\u{1}" . (count($fragments) - 1) . "\u{1}";
        }, $css);
        $css = preg_replace('/url\([^)]*\)?/i', 'none', $css);
        $css = preg_replace('/@import[^;]*;?/i', '', $css);
        if (preg_match('#@import|image-set\s*\(|image\s*\(|cross-fade\s*\(|element\s*\(|://|\burl\b#i', $css)) {
            throw new InvalidValueException('The SVG has CSS that could load files from elsewhere; only url(#id) is allowed.');
        }
        return preg_replace_callback("/\u{1}(\d+)\u{1}/", fn (array $m) => $fragments[(int) $m[1]], $css);
    }

    /**
     * [min-x, min-y, width, height] from viewBox, or from width and height.
     */
    private static function viewBox(DOMElement $root): array
    {
        $numbers = self::numbers($root->getAttribute('viewBox'));
        if ($numbers === null) {
            $width = preg_match('/^\s*([\d.]+)\s*(px)?\s*$/', $root->getAttribute('width'), $w) ? (float) $w[1] : 0;
            $height = preg_match('/^\s*([\d.]+)\s*(px)?\s*$/', $root->getAttribute('height'), $h) ? (float) $h[1] : 0;
            $numbers = [0.0, 0.0, $width, $height];
        }
        if (count($numbers) !== 4 || $numbers[2] <= 0 || $numbers[3] <= 0) {
            throw new InvalidValueException('The SVG needs a viewBox (or a width and height in pixels).');
        }
        return $numbers;
    }

    /**
     * A standalone SVG of some content, with the definitions it refers to.
     *
     * @param DOMElement[] $content
     * @param float[] $box [x, y, width, height]
     * @param DOMElement[] $styles
     * @param array<string, DOMElement> $ids
     * @return array{svg: string, width: float, height: float}
     */
    private static function part(DOMElement $root, array $content, array $box, array $styles, array $ids): array
    {
        $doc = new DOMDocument('1.0', 'UTF-8');
        $svg = $doc->createElementNS(self::SVG, 'svg');
        $doc->appendChild($svg);
        foreach ($root->attributes as $attribute) {
            $name = strtolower($attribute->localName);
            if (!in_array($name, self::ROOT_OWN, true) && !str_starts_with($name, 'data-')) {
                $attribute->namespaceURI
                    ? $svg->setAttributeNS($attribute->namespaceURI, $attribute->nodeName, $attribute->value)
                    : $svg->setAttribute($attribute->nodeName, $attribute->value);
            }
        }
        $svg->setAttribute('viewBox', implode(' ', array_map(self::number(...), $box)));
        $svg->setAttribute('width', self::number($box[2]));
        $svg->setAttribute('height', self::number($box[3]));

        // Definitions referred to, followed through what they refer to
        $local = [];
        foreach ($content as $node) {
            foreach ([$node, ...iterator_to_array($node->getElementsByTagName('*'))] as $element) {
                $local[$element->getAttribute('id')] = true;
            }
        }
        $definitions = [];
        // Styles apply to the whole part: what they refer to comes too
        $queue = [...$content, ...$styles];
        while ($queue !== []) {
            foreach (self::references(array_shift($queue)) as $id) {
                $target = $ids[$id] ?? null;
                if ($target === null || isset($local[$id])) {
                    continue;
                }
                $unit = self::definition($target, $root);
                if (!isset($definitions[spl_object_id($unit)])) {
                    $definitions[spl_object_id($unit)] = $unit;
                    $queue[] = $unit;
                }
            }
        }

        if ($styles !== [] || $definitions !== []) {
            $defs = $svg->appendChild($doc->createElementNS(self::SVG, 'defs'));
            foreach ([...$styles, ...$definitions] as $node) {
                $defs->appendChild($doc->importNode($node, true));
            }
        }
        foreach ($content as $node) {
            $svg->appendChild($doc->importNode($node, true));
        }
        foreach ($doc->getElementsByTagName('*') as $element) {
            foreach (iterator_to_array($element->attributes) as $attribute) {
                if (str_starts_with($attribute->nodeName, 'data-lpb-')) {
                    $element->removeAttributeNode($attribute);
                }
            }
        }

        return ['svg' => $doc->saveXML($svg), 'width' => $box[2], 'height' => $box[3]];
    }

    /**
     * Ids an element and its descendants refer to: href="#id" and url(#id).
     *
     * @return string[]
     */
    private static function references(DOMNode $node): array
    {
        $ids = [];
        $elements = $node instanceof DOMElement ? [$node, ...iterator_to_array($node->getElementsByTagName('*'))] : [];
        foreach ($elements as $element) {
            foreach ($element->attributes as $attribute) {
                if (strtolower($attribute->localName) === 'href' && str_starts_with(trim($attribute->value), '#')) {
                    $ids[] = substr(trim($attribute->value), 1);
                }
                if (preg_match_all('/url\(\s*[\'"]?#([^\'")\s]+)/i', $attribute->value, $m)) {
                    array_push($ids, ...$m[1]);
                }
            }
            if (strtolower($element->localName) === 'style' && preg_match_all('/url\(\s*[\'"]?#([^\'")\s]+)/i', $element->textContent, $m)) {
                array_push($ids, ...$m[1]);
            }
        }
        return array_unique($ids);
    }

    /**
     * What to copy for a referenced element: its top-level definition when it
     * sits in <defs>, else the element itself.
     */
    private static function definition(DOMElement $target, DOMElement $root): DOMElement
    {
        for ($node = $target; $node->parentNode !== null && $node->parentNode !== $root; $node = $node->parentNode) {
            if ($node->parentNode instanceof DOMElement && strtolower($node->parentNode->localName) === 'defs' && $node->parentNode->parentNode === $root) {
                return $node;
            }
        }
        return $target;
    }

    private static function layer(string $type, array $parts, string $alt, array $viewBox, ?array $box, ?array $origin, ?float $depth): array
    {
        [$minX, $minY, $width, $height] = $viewBox;
        $placement = $box === null
            ? ['anchor' => 'top-left', 'width' => '100%', 'fit' => 'contain']
            : [
                'anchor' => 'top-left',
                'offset_x' => self::percent(($box[0] - $minX) / $width * 100),
                'offset_y' => self::percent(($box[1] - $minY) / $height * 100),
                'width' => self::percent($box[2] / $width * 100),
                'fit' => 'contain',
            ];
        return ['type' => $type, 'parts' => $parts, 'alt' => $alt, 'placement' => $placement, 'origin' => $origin, 'depth' => $depth];
    }

    private static function box(DOMElement $group, string $name): array
    {
        $box = self::numbers($group->getAttribute('data-lpb-box'));
        if ($box === null || count($box) !== 4 || $box[2] <= 0 || $box[3] <= 0) {
            throw new InvalidValueException("data-lpb-box of '{$name}' must be \"x y width height\" with a positive width and height.");
        }
        return $box;
    }

    /**
     * Where a parse failed and the usual cause (ADR 25): libxml's first
     * error, with its line and column.
     */
    private static function parseError(?\LibXMLError $error): string
    {
        if ($error === null) {
            return 'The file is not a well-formed SVG.';
        }
        $message = trim($error->message);
        $hint = match (true) {
            str_contains($message, 'EntityRef') || str_contains($message, 'xmlParseCharRef') => ' An & in text or in an attribute must be written &amp;.',
            str_contains($message, 'Namespace prefix') => ' Declare the prefix on the <svg> element, for example xmlns:xlink="http://www.w3.org/1999/xlink", or remove the prefixed attributes.',
            str_contains($message, 'tag mismatch') || str_contains($message, 'Premature end') || str_contains($message, 'EndTag') => ' An element is not closed, or is closed in the wrong order.',
            str_contains($message, 'AttValue') || str_contains($message, 'attributes construct') => ' An attribute value is missing its quotes, or has a " inside it (write &quot;).',
            default => '',
        };
        return "The SVG is not well formed at line {$error->line}, column {$error->column}: {$message}.{$hint}";
    }

    /**
     * data-lpb-origin as percent of the layer's box: given in the drawing's
     * units (viewBox), or already in percent of the group's box with %.
     */
    private static function origin(DOMElement $group, string $name, array $box): ?array
    {
        if (!$group->hasAttribute('data-lpb-origin')) {
            return null;
        }
        $value = trim($group->getAttribute('data-lpb-origin'));
        $percent = substr_count($value, '%');
        if ($percent === 2) {
            $point = self::numbers(str_replace('%', '', $value));
            if ($point === null || count($point) !== 2) {
                throw new InvalidValueException("data-lpb-origin of '{$name}' must be \"x y\" in the drawing's units (viewBox), or \"x% y%\" of the group's box.");
            }
            $origin = ['x' => round($point[0], 2), 'y' => round($point[1], 2)];
        } elseif ($percent !== 0) {
            throw new InvalidValueException("data-lpb-origin of '{$name}' mixes units: give both values in the drawing's units, or both in percent.");
        } else {
            $point = self::numbers($value);
            if ($point === null || count($point) !== 2) {
                throw new InvalidValueException("data-lpb-origin of '{$name}' must be \"x y\" in the drawing's units (viewBox), or \"x% y%\" of the group's box.");
            }
            $origin = ['x' => round(($point[0] - $box[0]) / $box[2] * 100, 2), 'y' => round(($point[1] - $box[1]) / $box[3] * 100, 2)];
        }
        if (min($origin) < -100 || max($origin) > 200) {
            throw new InvalidValueException("data-lpb-origin of '{$name}' is too far outside the layer (from -100% to 200% of its box).");
        }
        return $origin;
    }

    private static function depth(DOMElement $group, string $name): ?float
    {
        if (!$group->hasAttribute('data-lpb-depth')) {
            return null;
        }
        $depth = self::numbers($group->getAttribute('data-lpb-depth'));
        if ($depth === null || count($depth) !== 1 || abs($depth[0]) > 1) {
            throw new InvalidValueException("data-lpb-depth of '{$name}' must be a number from -1 to 1.");
        }
        return $depth[0];
    }

    private static function title(DOMElement $group): string
    {
        foreach (self::children($group) as $child) {
            if (strtolower($child->localName) === 'title') {
                return mb_substr(trim(preg_replace('/\s+/', ' ', $child->textContent)), 0, 200);
            }
        }
        return '';
    }

    /**
     * The reduced ratio W:H of whole-number sizes with both sides up to 32, else none.
     */
    private static function aspect(float $width, float $height): string
    {
        if (floor($width) !== $width || floor($height) !== $height) {
            return 'none';
        }
        [$a, $b] = [(int) $width, (int) $height];
        while ($b !== 0) {
            [$a, $b] = [$b, $a % $b];
        }
        [$w, $h] = [intdiv((int) $width, $a), intdiv((int) $height, $a)];
        return max($w, $h) <= Scene::MAX_ASPECT ? "{$w}:{$h}" : 'none';
    }

    /**
     * @return float[]|null Numbers separated by spaces or commas
     */
    private static function numbers(string $value): ?array
    {
        $items = preg_split('/[\s,]+/', trim($value), -1, PREG_SPLIT_NO_EMPTY);
        foreach ($items as $item) {
            // Drawing coordinates stay within a million units, so sizes and ratios stay exact
            if (!is_numeric($item) || !is_finite((float) $item) || abs((float) $item) > self::MAX_COORDINATE) {
                return null;
            }
        }
        return $items === [] ? null : array_map('floatval', $items);
    }

    /**
     * A placement length in percent, with at most two decimals.
     */
    private static function percent(float $value): string
    {
        return self::number(round($value, 2)) . '%';
    }

    private static function number(float $value): string
    {
        $text = rtrim(rtrim(number_format($value, 4, '.', ''), '0'), '.');
        return $text === '-0' ? '0' : $text;
    }

    /**
     * @return DOMElement[]
     */
    private static function children(DOMElement $element): array
    {
        return array_values(array_filter(iterator_to_array($element->childNodes), fn (DOMNode $node) => $node instanceof DOMElement));
    }
}
