<?php

namespace Andmarruda\Lpb\Tests\Unit\Validation;

use Andmarruda\Lpb\Validation\ConfigValidator;
use Andmarruda\Lpb\Validation\TreeWarnings;
use Andmarruda\Lpb\Widgets\Library\Library;
use Andmarruda\Lpb\Widgets\WidgetRegistry;
use Illuminate\Container\Container;
use PHPUnit\Framework\TestCase;

/**
 * Save warnings (ADR 25, ADR 28): widget warnings and in-page links
 */
class TreeWarningsTest extends TestCase
{
    private function warnings(array $blocks): array
    {
        $registry = new WidgetRegistry(new Container(), new ConfigValidator());
        foreach (Library::DEFINITIONS as $definition) {
            $registry->register($definition);
        }
        return (new TreeWarnings($registry))->of($blocks);
    }

    private static function button(string $url): array
    {
        return ['widget' => 'button', 'config' => ['text' => 'Go', 'link' => ['url' => $url]]];
    }

    /**
     * Test links to ids on the page pass, a missing id warns and lists the ids, # and #top are not checked
     */
    public function test_in_page_links(): void
    {
        $blocks = [
            ['anchor' => 'prices', 'widgets' => [self::button('#prices'), self::button('#'), self::button('#top'), self::button('/about#team')], 'children' => [
                ['widgets' => [['widget' => 'anchor', 'config' => ['id' => 'faq']], ['widget' => 'text', 'config' => ['content' => '<p><a href="#faq">FAQ</a> <a href=\'#contato\'>Fale</a></p>']]], 'children' => []],
            ]],
            ['widgets' => [self::button('#precos')], 'children' => []],
        ];

        $warnings = $this->warnings($blocks);
        $this->assertSame(['/blocks/0/children/0/widgets/1/config/content', '/blocks/1/widgets/0/config/link/url'], array_column($warnings, 'path'));
        $this->assertSame('This link points to #contato, which is not on the page. The ids on the page are: faq, prices.', $warnings[0]['message']);
        $this->assertStringContainsString('#precos', $warnings[1]['message']);

        $this->assertStringContainsString('The page has no ids yet', $this->warnings([['widgets' => [self::button('#x')], 'children' => []]])[0]['message']);
    }

    /**
     * Test widget warnings carry the config path
     */
    public function test_widget_warnings(): void
    {
        $scene = ['widget' => 'scene', 'config' => ['layers' => [], 'camera' => [['at' => 0, 'zoom' => 2], ['at' => 1, 'x' => 40]]]];
        $warnings = $this->warnings([['widgets' => [$scene], 'children' => []]]);
        $this->assertSame(['/blocks/0/widgets/0/config/camera/1'], array_column($warnings, 'path'));
    }

    /**
     * Test the anchors list says where each id is
     */
    public function test_anchors(): void
    {
        $this->assertSame([
            ['id' => 'top-band', 'path' => '/blocks/0/anchor', 'kind' => 'block'],
            ['id' => 'faq', 'path' => '/blocks/0/children/0/widgets/0/config/id', 'kind' => 'widget'],
        ], TreeWarnings::anchors([['anchor' => 'top-band', 'widgets' => [], 'children' => [['widgets' => [['widget' => 'anchor', 'config' => ['id' => 'faq']]], 'children' => []]]]]));
    }
}
