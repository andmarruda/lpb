<?php
namespace Andmarruda\Lpb\Widgets;

use Andmarruda\Lpb\Exceptions\InvalidValueException;
use Andmarruda\Lpb\Support\SafeUrl;
use Closure;

/**
 * Fluent builder of a widget config schema, producing JSON Schema 2020-12.
 *
 * Each field method adds a property and makes it current; modifiers apply
 * to the current field:
 *
 *     $s->string('title')->required()->maxLength(120)
 *       ->media('image')
 *       ->array('buttons', fn (Schema $b) => $b->string('label')->link('url'));
 *
 * Objects reject unknown properties. label() and help() become the title
 * and description annotations shown by the editor. media, link, url, color
 * and richText fields carry an "x-lpb-type" annotation so editors pick the
 * right control; media fields also carry "x-lpb-media": true, the mark page
 * packages use to find media references (ADR 21). translatable() and
 * richText fields carry "x-lpb-translatable": true, the mark language
 * versions use to find the text they translate (ADR 22).
 */
final class Schema
{
    public const DIALECT = 'https://json-schema.org/draft/2020-12/schema';

    /** A CSS value that cannot escape its declaration (see StyleValidator) */
    public const COLOR_PATTERN = '^(?!.*/\\*)[^;{}<>\\\\\\n]*$';

    /** A kebab-case design token name */
    public const TOKEN_PATTERN = '^[a-z0-9]+(?:-[a-z0-9]+)*$';

    /** @var array<string, array> */
    private array $properties = [];

    /** @var string[] */
    private array $required = [];

    private ?string $current = null;

    private ?array $raw = null;

    public static function make(): self
    {
        return new self();
    }

    /**
     * Use a hand-written JSON Schema instead of the builder.
     *
     * @param array $schema
     * @return self
     */
    public static function raw(array $schema): self
    {
        $instance = new self();
        $instance->raw = $schema;
        return $instance;
    }

    public function string(string $name): self
    {
        return $this->field($name, ['type' => 'string']);
    }

    public function integer(string $name): self
    {
        return $this->field($name, ['type' => 'integer']);
    }

    public function number(string $name): self
    {
        return $this->field($name, ['type' => 'number']);
    }

    public function boolean(string $name): self
    {
        return $this->field($name, ['type' => 'boolean']);
    }

    /**
     * @param string $name
     * @param array<int, string|int|float|bool|null> $values
     * @return self
     */
    public function enum(string $name, array $values): self
    {
        return $this->field($name, ['enum' => array_values($values)]);
    }

    /**
     * A list; items are objects described by the callback, or any value.
     *
     * @param string $name
     * @param Closure(Schema): Schema|null $items
     * @return self
     */
    public function array(string $name, ?Closure $items = null): self
    {
        $definition = ['type' => 'array'];
        if ($items !== null) {
            $definition['items'] = $items(new self())->objectSchema();
        }
        return $this->field($name, $definition);
    }

    /**
     * A list of strings, e.g. rotating words or tags.
     */
    public function strings(string $name): self
    {
        return $this->field($name, ['type' => 'array', 'items' => ['type' => 'string']]);
    }

    /**
     * A nested object described by the callback.
     *
     * @param string $name
     * @param Closure(Schema): Schema $properties
     * @return self
     */
    public function object(string $name, Closure $properties): self
    {
        return $this->field($name, $properties(new self())->objectSchema());
    }

    /** A part name of a media record (ADR 18) */
    public const PART_PATTERN = '^[a-z0-9-]{1,40}$';

    /**
     * A media reference: {"$media": id}, or {"$media": id, "part": name} for
     * a part of the record (a layer of a scene SVG); resolved in delivery
     * payloads. Marked "x-lpb-media" so page packages (ADR 21) find and
     * rewrite the reference.
     */
    public function media(string $name): self
    {
        return $this->field($name, [
            'type' => 'object',
            'properties' => ['$media' => ['type' => ['integer', 'string']], 'part' => ['type' => 'string', 'pattern' => self::PART_PATTERN]],
            'required' => ['$media'],
            'additionalProperties' => false,
            'x-lpb-type' => 'media',
            'x-lpb-media' => true,
        ]);
    }

    /**
     * A link: {"url": "...", "target": "_self|_blank", "label": "..."}.
     */
    public function link(string $name): self
    {
        return $this->field($name, [
            'type' => 'object',
            'properties' => [
                'url' => ['type' => 'string', 'maxLength' => 2048, 'pattern' => SafeUrl::PATTERN],
                'target' => ['enum' => ['_self', '_blank']],
                'label' => ['type' => 'string'],
            ],
            'required' => ['url'],
            'additionalProperties' => false,
            'x-lpb-type' => 'link',
        ]);
    }

    /**
     * A URL: http(s), mailto, tel or relative (javascript: and other schemes are refused).
     */
    public function url(string $name): self
    {
        return $this->field($name, ['type' => 'string', 'maxLength' => 2048, 'pattern' => SafeUrl::PATTERN, 'x-lpb-type' => 'url']);
    }

    /**
     * A colour: a CSS colour string (hex, rgb(), hsl(), a keyword...) of at
     * most 40 characters, or a design token reference {"$var": "token"}.
     * Strings follow the style value rule: no ; { } < > \ or comments.
     */
    public function color(string $name): self
    {
        return $this->field($name, [
            'anyOf' => [
                ['type' => 'string', 'minLength' => 1, 'maxLength' => 40, 'pattern' => self::COLOR_PATTERN],
                [
                    'type' => 'object',
                    'properties' => ['$var' => ['type' => 'string', 'pattern' => self::TOKEN_PATTERN]],
                    'required' => ['$var'],
                    'additionalProperties' => false,
                ],
            ],
            'x-lpb-type' => 'color',
        ]);
    }

    /**
     * Rich text as an HTML string. Renderers must sanitise it before output.
     */
    public function richText(string $name): self
    {
        return $this->field($name, ['type' => 'string', 'x-lpb-type' => 'richText', 'x-lpb-translatable' => true]);
    }

    /**
     * Mark the current field as text that language versions translate
     * (ADR 22): a string, a list of strings, or a media field for an image
     * with text drawn in it. On a link, the label is marked, not the URL.
     * translatable(false) says a string is not text (an icon name, code),
     * which keeps it out of the language report's warnings.
     */
    public function translatable(bool $translatable = true): self
    {
        $name = $this->currentField();
        if (($this->properties[$name]['x-lpb-type'] ?? null) === 'link') {
            $this->properties[$name]['properties']['label']['x-lpb-translatable'] = $translatable;
            return $this;
        }
        return $this->set('x-lpb-translatable', $translatable);
    }

    public function required(): self
    {
        $name = $this->currentField();
        if (!in_array($name, $this->required, true)) {
            $this->required[] = $name;
        }
        return $this;
    }

    public function default(mixed $value): self
    {
        return $this->set('default', $value);
    }

    /**
     * Minimum value (numbers), length (strings) or item count (arrays).
     */
    public function min(int|float $value): self
    {
        return $this->set($this->boundKeyword('minimum', 'minLength', 'minItems'), $value);
    }

    /**
     * Maximum value (numbers), length (strings) or item count (arrays).
     */
    public function max(int|float $value): self
    {
        return $this->set($this->boundKeyword('maximum', 'maxLength', 'maxItems'), $value);
    }

    public function maxLength(int $value): self
    {
        return $this->set('maxLength', $value);
    }

    public function pattern(string $regex): self
    {
        return $this->set('pattern', $regex);
    }

    public function label(string $label): self
    {
        return $this->set('title', $label);
    }

    public function help(string $help): self
    {
        return $this->set('description', $help);
    }

    /**
     * The complete JSON Schema document.
     *
     * @return array
     */
    public function toArray(): array
    {
        if ($this->raw !== null) {
            return $this->raw + ['$schema' => self::DIALECT];
        }
        return ['$schema' => self::DIALECT] + $this->objectSchema();
    }

    /**
     * @return array
     */
    private function objectSchema(): array
    {
        if ($this->raw !== null) {
            return $this->raw;
        }

        $schema = ['type' => 'object', 'properties' => $this->properties ?: new \stdClass(), 'additionalProperties' => false];
        if ($this->required !== []) {
            $schema['required'] = $this->required;
        }
        return $schema;
    }

    private function field(string $name, array $definition): self
    {
        if ($name === '' || str_starts_with($name, '$')) {
            throw new InvalidValueException("Invalid widget field name '{$name}'.");
        }
        $this->properties[$name] = $definition;
        $this->current = $name;
        return $this;
    }

    private function set(string $keyword, mixed $value): self
    {
        $this->properties[$this->currentField()][$keyword] = $value;
        return $this;
    }

    private function currentField(): string
    {
        return $this->current ?? throw new InvalidValueException('Add a field before setting its options.');
    }

    private function boundKeyword(string $number, string $string, string $array): string
    {
        return match ($this->properties[$this->currentField()]['type'] ?? null) {
            'string' => $string,
            'array' => $array,
            default => $number,
        };
    }
}
