<?php

namespace Andmarruda\Lpb\Tests\Unit\Locales;

use Andmarruda\Lpb\Exceptions\InvalidValueException;
use Andmarruda\Lpb\Locales\TranslatableFields;
use Andmarruda\Lpb\Locales\Translations;
use Andmarruda\Lpb\Tests\Fixtures\Widgets\Promo;
use Andmarruda\Lpb\Validation\ConfigValidator;
use Andmarruda\Lpb\Widgets\Schema;
use Andmarruda\Lpb\Widgets\WidgetRegistry;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for translatable fields and applying translations (ADR 22)
 */
class TranslationsTest extends TestCase
{
    private const NODE = '01JC0000000000000000000000';

    private WidgetRegistry $widgets;

    protected function setUp(): void
    {
        $container = new Container();
        Container::setInstance($container);
        $container->instance('config', new Repository(['laravel-page-builder' => ['widgets' => ['library' => false]]]));
        $this->widgets = (new WidgetRegistry($container, new ConfigValidator()))->register(new Promo());
    }

    protected function tearDown(): void
    {
        Container::setInstance(null);
    }

    private function config(): array
    {
        // Keys out of schema order, as a JSON column may return them
        return [
            'size' => 'lg',
            'items' => [['label' => 'Um'], ['label' => ' ']],
            'code' => 'PROMO10',
            'icon' => 'bolt',
            'banner' => ['$media' => 5],
            'cta' => ['url' => '/contato', 'label' => 'Fale'],
            'tags' => ['a', '', 'b'],
            'body' => '<p>Oi</p>',
            'title' => 'Olá',
        ];
    }

    private function blocks(array $config): array
    {
        return [['id' => '01JA0000000000000000000000', 'type' => 'flex', 'styles' => [], 'children' => [], 'widgets' => [
            ['id' => strtolower(self::NODE), 'widget' => 'promo', 'schema_version' => 1, 'config' => $config, 'styles' => []],
        ]]];
    }

    /**
     * Test the translatable values are found in schema order, empty strings left out
     */
    public function test_paths(): void
    {
        $this->assertSame([
            '/title' => 'Olá',
            '/body' => '<p>Oi</p>',
            '/tags/0' => 'a',
            '/tags/2' => 'b',
            '/cta/label' => 'Fale',
            '/banner' => ['$media' => 5],
            '/items/0/label' => 'Um',
        ], TranslatableFields::paths($this->widgets->schema('promo'), $this->config()));

        $this->assertSame(['/code'], TranslatableFields::unmarked($this->widgets->schema('promo'), $this->config()));
        $this->assertSame([], TranslatableFields::paths(Schema::make()->string('a')->toArray(), ['a' => 'x']));

        // Raw schemas: rich text unless marked false, anyOf branches
        $raw = ['type' => 'object', 'properties' => [
            'html' => ['type' => 'string', 'x-lpb-type' => 'richText'],
            'plain' => ['type' => 'string', 'x-lpb-type' => 'richText', 'x-lpb-translatable' => false],
            'either' => ['anyOf' => [['type' => 'string', 'x-lpb-translatable' => true], ['type' => 'integer']]],
        ]];
        $this->assertSame(['/html' => 'h', '/either' => 'e'], TranslatableFields::paths($raw, ['html' => 'h', 'plain' => 'p', 'either' => 'e']));
    }

    /**
     * Test translations replace the default text, and missing ones are reported
     */
    public function test_apply(): void
    {
        $result = Translations::apply($this->blocks($this->config()), [
            self::NODE . ':/title' => ['value' => 'Hello', 'source' => Translations::hash('Olá')],
            self::NODE . ':/tags/2' => ['value' => 'B', 'source' => Translations::hash('b')],
            self::NODE . ':/banner' => ['value' => ['$media' => 9], 'source' => Translations::hash(['$media' => 5])],
            '01JZ0000000000000000000000:/title' => ['value' => 'Orphan', 'source' => ''],
        ], $this->widgets);

        $config = $result['blocks'][0]['widgets'][0]['config'];
        $this->assertSame(['Hello', ['a', '', 'B'], ['$media' => 9], '<p>Oi</p>', 'PROMO10'], [$config['title'], $config['tags'], $config['banner'], $config['body'], $config['code']]);
        $this->assertSame([self::NODE . ':/body', self::NODE . ':/tags/0', self::NODE . ':/cta/label', self::NODE . ':/items/0/label'], $result['missing']);
        $this->assertSame([], $result['stale']);
    }

    /**
     * Test stale translations are reported; inside list items they are not applied, since the index may now be another item
     */
    public function test_apply_stale(): void
    {
        $result = Translations::apply($this->blocks($this->config()), [
            self::NODE . ':/title' => ['value' => 'Hello', 'source' => Translations::hash('Old title')],
            self::NODE . ':/items/0/label' => ['value' => 'One', 'source' => Translations::hash('Another item')],
        ], $this->widgets);

        $config = $result['blocks'][0]['widgets'][0]['config'];
        $this->assertSame(['Hello', 'Um'], [$config['title'], $config['items'][0]['label']]);
        $this->assertSame([self::NODE . ':/title', self::NODE . ':/items/0/label'], $result['stale']);
    }

    /**
     * Test keys, pointers, hashes and renumbering
     */
    public function test_keys_and_hashes(): void
    {
        $this->assertSame([self::NODE, '/a~1b/0'], Translations::parse(strtolower(self::NODE) . ':/a~1b/0'));
        $this->assertNull(Translations::parse('no-pointer'));
        $this->assertNull(Translations::parse(':/title'));
        $this->assertNull(Translations::parse('node:title'));
        $this->assertSame(self::NODE . ':/x', Translations::normalizeKey(strtolower(self::NODE) . ':/x'));

        $this->assertSame(Translations::hash(['$media' => 5, 'part' => 'sky']), Translations::hash(['part' => 'sky', '$media' => 5]));
        $this->assertNotSame(Translations::hash('a'), Translations::hash('b'));

        $this->assertSame(['x' => ['a/b' => [1, 'new']]], Translations::set(['x' => ['a/b' => [1, 2]]], '/x/a~1b/1', 'new'));
        $this->assertSame(['01JN0000000000000000000000:/t' => 'v'], Translations::renumber([
            strtolower(self::NODE) . ':/t' => 'v',
            '01JZ0000000000000000000000:/t' => 'gone',
        ], [self::NODE => '01JN0000000000000000000000']));

        $this->expectException(InvalidValueException::class);
        Translations::set(['x' => []], '/x/0', 'v');
    }
}
