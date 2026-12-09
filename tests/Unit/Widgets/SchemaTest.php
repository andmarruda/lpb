<?php

namespace Andmarruda\Lpb\Tests\Unit\Widgets;

use PHPUnit\Framework\TestCase;
use Andmarruda\Lpb\Exceptions\InvalidValueException;
use Andmarruda\Lpb\Widgets\Schema;

/**
 * Unit tests for the fluent widget Schema builder
 */
class SchemaTest extends TestCase
{
    /**
     * Test fields, modifiers and nested lists produce JSON Schema 2020-12
     */
    public function test_builds_json_schema(): void
    {
        $schema = Schema::make()
            ->string('title')->required()->maxLength(120)->label('Title')->help('Shown on top')
            ->integer('count')->min(1)->max(5)->default(3)
            ->enum('align', ['left', 'center'])
            ->array('buttons', fn (Schema $b) => $b->string('label')->required())->max(3)
            ->boolean('visible')
            ->toArray();

        $this->assertSame(Schema::DIALECT, $schema['$schema']);
        $this->assertSame('object', $schema['type']);
        $this->assertFalse($schema['additionalProperties']);
        $this->assertSame(['title'], $schema['required']);
        $this->assertSame(['type' => 'string', 'maxLength' => 120, 'title' => 'Title', 'description' => 'Shown on top'], $schema['properties']['title']);
        $this->assertSame(['type' => 'integer', 'minimum' => 1, 'maximum' => 5, 'default' => 3], $schema['properties']['count']);
        $this->assertSame(['enum' => ['left', 'center']], $schema['properties']['align']);
        $this->assertSame(3, $schema['properties']['buttons']['maxItems']);
        $this->assertSame(['label'], $schema['properties']['buttons']['items']['required']);
        $this->assertFalse($schema['properties']['buttons']['items']['additionalProperties']);
    }

    /**
     * Test min and max map to string lengths for strings
     */
    public function test_string_bounds_are_lengths(): void
    {
        $schema = Schema::make()->string('code')->min(2)->max(4)->toArray();

        $this->assertSame(['type' => 'string', 'minLength' => 2, 'maxLength' => 4], $schema['properties']['code']);
    }

    /**
     * Test colour fields accept CSS colours and $var tokens, and refuse values that escape a declaration
     */
    public function test_color_field(): void
    {
        $schema = Schema::make()->color('bg')->toArray();
        $validator = new \Andmarruda\Lpb\Validation\ConfigValidator();

        $this->assertSame('color', $schema['properties']['bg']['x-lpb-type']);
        foreach (['#0f172a', 'rgb(0 0 0 / 50%)', 'transparent', ['$var' => 'color-primary']] as $valid) {
            $this->assertSame([], $validator->validate(['bg' => $valid], $schema), json_encode($valid));
        }
        foreach (['red; position: fixed', 'red}', '<b>', 'a\\b', 'red /* x */', "red\nblue", '', str_repeat('a', 41), ['$var' => 'Bad Token'], ['$var' => 'a', 'x' => 1], 12] as $invalid) {
            $this->assertNotSame([], $validator->validate(['bg' => $invalid], $schema), json_encode($invalid));
        }
    }

    /**
     * Test media, link and rich text fields carry their editor annotation
     */
    public function test_special_fields(): void
    {
        $properties = Schema::make()->media('image')->link('cta')->richText('body')->toArray()['properties'];

        $this->assertSame('media', $properties['image']['x-lpb-type']);
        $this->assertSame(['$media'], $properties['image']['required']);
        $this->assertSame('link', $properties['cta']['x-lpb-type']);
        $this->assertSame(['url'], $properties['cta']['required']);
        $this->assertSame(['type' => 'string', 'x-lpb-type' => 'richText', 'x-lpb-translatable' => true], $properties['body']);
    }

    /**
     * Test an empty schema is an object without properties and a raw schema is kept
     */
    public function test_empty_and_raw_schemas(): void
    {
        $empty = Schema::make()->toArray();
        $this->assertInstanceOf(\stdClass::class, $empty['properties']);

        $raw = Schema::raw(['type' => 'object', 'properties' => ['a' => ['type' => 'string']]])->toArray();
        $this->assertSame(['a' => ['type' => 'string']], $raw['properties']);
        $this->assertSame(Schema::DIALECT, $raw['$schema']);
    }

    /**
     * Test a modifier without a field and reserved field names are rejected
     */
    public function test_rejects_misuse(): void
    {
        try {
            Schema::make()->required();
            $this->fail('A modifier without a field was accepted');
        } catch (InvalidValueException) {
        }

        $this->expectException(InvalidValueException::class);
        Schema::make()->string('$media');
    }

    /**
     * Test translatable() marks strings, lists and media, a link's label only, and false marks non-text (ADR 22)
     */
    public function test_translatable_marks(): void
    {
        $properties = Schema::make()
            ->string('title')->translatable()->maxLength(40)
            ->strings('tags')->translatable()
            ->media('banner')->translatable()
            ->link('cta')->translatable()
            ->string('icon')->translatable(false)
            ->string('code')
            ->toArray()['properties'];

        $this->assertTrue($properties['title']['x-lpb-translatable']);
        $this->assertSame(40, $properties['title']['maxLength']);
        $this->assertTrue($properties['tags']['x-lpb-translatable']);
        $this->assertTrue($properties['banner']['x-lpb-translatable']);
        $this->assertTrue($properties['banner']['x-lpb-media']);
        $this->assertArrayNotHasKey('x-lpb-translatable', $properties['cta']);
        $this->assertTrue($properties['cta']['properties']['label']['x-lpb-translatable']);
        $this->assertArrayNotHasKey('x-lpb-translatable', $properties['cta']['properties']['url']);
        $this->assertFalse($properties['icon']['x-lpb-translatable']);
        $this->assertArrayNotHasKey('x-lpb-translatable', $properties['code']);

        $this->expectException(InvalidValueException::class);
        Schema::make()->translatable();
    }
}
