<?php

namespace Andmarruda\Lpb\Tests\Unit\Packages;

use Andmarruda\Lpb\Packages\MediaReferences;
use Andmarruda\Lpb\Tests\Fixtures\Widgets\Hero;
use Andmarruda\Lpb\Widgets\Library\Scene;
use Andmarruda\Lpb\Widgets\Schema;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for finding, marking and rewriting media references (ADR 21)
 */
class MediaReferencesTest extends TestCase
{
    /**
     * Test Schema::media() marks the field
     */
    public function test_media_fields_are_marked(): void
    {
        $schema = (new Hero())->schema(Schema::make())->toArray();

        $this->assertTrue($schema['properties']['image']['x-lpb-media']);
        $this->assertArrayNotHasKey('x-lpb-media', $schema['properties']['title']);
    }

    /**
     * Test only the reference shapes count: {"$media": id} with an optional part
     */
    public function test_reference_shapes(): void
    {
        $this->assertTrue(MediaReferences::isReference(['$media' => 1]));
        $this->assertTrue(MediaReferences::isReference(['$media' => 'abc', 'part' => 'tree']));
        $this->assertFalse(MediaReferences::isReference(['$media' => 1, 'alt' => 'x']));
        $this->assertFalse(MediaReferences::isReference(['$media' => null]));
        $this->assertFalse(MediaReferences::isReference(['$var' => 'color']));
        $this->assertFalse(MediaReferences::isReference('m1'));
    }

    /**
     * Test every reference is found with its JSON pointer
     */
    public function test_find(): void
    {
        $config = ['image' => ['$media' => 1], 'slides' => [['bg' => ['$media' => 2, 'part' => 'sky']], ['bg' => null]], 'a/b' => ['$media' => 3]];

        $this->assertSame([
            '/image' => ['$media' => 1],
            '/slides/0/bg' => ['$media' => 2, 'part' => 'sky'],
            '/a~1b' => ['$media' => 3],
        ], MediaReferences::find($config));
    }

    /**
     * Test marked paths follow the schema through objects, lists and nested lists
     */
    public function test_marked_paths_follow_the_schema(): void
    {
        $schema = (new Scene())->schema(Schema::make())->toArray();
        $config = (new Scene())->example();

        $marked = MediaReferences::marked($schema, $config);
        sort($marked);
        $found = array_keys(MediaReferences::find($config));
        sort($found);

        $this->assertNotEmpty($found);
        $this->assertSame($found, $marked);
        $this->assertContains('/layers/1/frames/0/image', $marked);
    }

    /**
     * Test a reference under an unmarked field is not marked, and anyOf branches are followed
     */
    public function test_unmarked_and_any_of(): void
    {
        $schema = [
            'type' => 'object',
            'properties' => [
                'free' => ['type' => 'object'],
                'either' => ['anyOf' => [['type' => 'string'], ['type' => 'object', 'x-lpb-media' => true]]],
                'map' => ['type' => 'object', 'additionalProperties' => ['type' => 'object', 'x-lpb-media' => true]],
            ],
        ];
        $config = ['free' => ['$media' => 1], 'either' => ['$media' => 2], 'map' => ['a' => ['$media' => 3]]];

        $this->assertSame(['/either', '/map/a'], MediaReferences::marked($schema, $config));
    }

    /**
     * Test rewriting keeps parts and other values, and reaches nested references
     */
    public function test_rewrite_both_ways(): void
    {
        $config = ['title' => 'Hi', 'image' => ['$media' => 12], 'layers' => [['media' => ['$media' => 'abc', 'part' => 'tree']]]];
        $keys = ['12' => 'm1', 'abc' => 'm2'];

        $packaged = MediaReferences::rewrite($config, fn (array $ref) => ['$media' => $keys[(string) $ref['$media']]] + array_diff_key($ref, ['$media' => 1]));
        $this->assertSame(['title' => 'Hi', 'image' => ['$media' => 'm1'], 'layers' => [['media' => ['$media' => 'm2', 'part' => 'tree']]]], $packaged);

        $ids = array_flip($keys);
        $back = MediaReferences::rewrite($packaged, fn (array $ref) => ['$media' => $ids[$ref['$media']]] + array_diff_key($ref, ['$media' => 1]));
        $this->assertEquals($config, $back);
    }

    /**
     * Test every widget instance of nested blocks is visited with its pointer
     */
    public function test_each_widget(): void
    {
        $blocks = [['id' => 'A', 'widgets' => [['id' => 'W1']], 'children' => [['id' => 'C', 'widgets' => [['id' => 'W2']], 'children' => []]]]];
        $seen = [];
        MediaReferences::eachWidget($blocks, function (array $instance, string $path) use (&$seen) {
            $seen[$instance['id']] = $path;
            return $instance;
        });

        $this->assertSame(['W1' => '/blocks/0/widgets/0', 'W2' => '/blocks/0/children/0/widgets/0'], $seen);
    }
}
