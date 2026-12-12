<?php
namespace Andmarruda\Lpb\Widgets;

/**
 * A widget defined in code: its name, config schema and schema version.
 *
 *     final class Hero extends WidgetDefinition
 *     {
 *         public string $name = 'hero';
 *         public int $version = 2;
 *
 *         public function schema(Schema $s): Schema
 *         {
 *             return $s->string('title')->required()->maxLength(120);
 *         }
 *
 *         public function upgrade(int $from, array $config): array
 *         {
 *             return $config; // migrate config stored at version $from to $from + 1
 *         }
 *     }
 *
 * Every frontend renders the widget with its own component registered under
 * the same name.
 */
abstract class WidgetDefinition
{
    /** Unique name, e.g. "hero" (lowercase, digits, hyphens and dots) */
    public string $name;

    /** Version of the config schema; bump it and add an upgrade() step when the config shape changes */
    public int $version = 1;

    /** Name shown in the editor */
    public ?string $label = null;

    /** Group in the editor's widget list */
    public ?string $category = null;

    /**
     * Describe the config with the builder, or return Schema::raw([...]).
     *
     * @param Schema $s
     * @return Schema
     */
    abstract public function schema(Schema $s): Schema;

    /**
     * A valid config showing what the widget does; used by editors (new
     * instances), documentation and renderer conformance fixtures.
     *
     * @return array
     */
    public function example(): array
    {
        return [];
    }

    /**
     * Checks the JSON Schema cannot express, e.g. values that depend on the
     * site's config. Runs only when the config is valid against the schema.
     *
     * @param array $config A config valid against schema()
     * @return array<int, array{path: string, message: string}> Errors; paths are JSON pointers relative to the config ("" for the config itself)
     */
    public function validate(array $config): array
    {
        return [];
    }

    /**
     * Problems that do not stop a save: they are returned with it, in the
     * response's warnings (ADR 25). Runs on a valid config.
     *
     * @param array $config A config valid against schema() and validate()
     * @return array<int, array{path: string, message: string}> Paths relative to the config
     */
    public function warnings(array $config): array
    {
        return [];
    }

    /**
     * The CSS custom properties the widget reads, with what each one colors
     * or sizes (ADR 26). A node's styles may set them. Built-in widgets list
     * theirs in Library\Variables; a host widget overrides this.
     *
     * @return array<int, array{name: string, label: string}>
     */
    public function variables(): array
    {
        return Library\Variables::for($this->name);
    }

    /**
     * Media references the schema does not mark, e.g. inside free content.
     * Fields built with Schema::media() (or marked "x-lpb-media": true in a
     * raw schema) need nothing here. Page package export (ADR 21) fails on
     * a {"$media": ...} reference found anywhere else.
     *
     * @param array $config A config at the current version
     * @return string[] JSON pointers relative to the config, e.g. "/body/blocks/3/image"
     */
    public function mediaReferences(array $config): array
    {
        return [];
    }

    /**
     * Upgrade a config stored at version $from by one version, to $from + 1.
     *
     * @param int $from
     * @param array $config
     * @return array
     */
    public function upgrade(int $from, array $config): array
    {
        return $config;
    }
}
