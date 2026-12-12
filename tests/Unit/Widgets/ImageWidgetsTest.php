<?php

namespace Andmarruda\Lpb\Tests\Unit\Widgets;

use Andmarruda\Lpb\Validation\ConfigValidator;
use Andmarruda\Lpb\Widgets\Library\Library;
use Andmarruda\Lpb\Widgets\WidgetRegistry;
use Illuminate\Container\Container;
use PHPUnit\Framework\TestCase;

/**
 * Image loading settings (ADR 27) and widget variables (ADR 26)
 */
class ImageWidgetsTest extends TestCase
{
    private function registry(): WidgetRegistry
    {
        $registry = new WidgetRegistry(new Container(), new ConfigValidator());
        foreach (Library::DEFINITIONS as $definition) {
            $registry->register($definition);
        }
        return $registry;
    }

    /**
     * Test image widgets take priority and a sizes value that follows the grammar
     */
    public function test_priority_and_sizes(): void
    {
        $registry = $this->registry();
        $image = ['image' => ['$media' => 1]];
        foreach (['image', 'image-box', 'gallery', 'image-carousel', 'call-to-action', 'testimonial'] as $widget) {
            $this->assertArrayHasKey('priority', $registry->schema($widget)['properties'], $widget);
            $this->assertArrayHasKey('sizes', $registry->schema($widget)['properties'], $widget);
        }

        foreach (['100vw', '(max-width: 767px) 100vw, 50vw', '(min-width: 768px) and (max-width: 1200px) 33.3vw, 400px', 'calc(100vw - 2rem)', 'not (min-width: 40em) 100vw, 0'] as $sizes) {
            $this->assertSame([], $registry->check('image', $image + ['sizes' => $sizes, 'priority' => 'high'], null)[2], $sizes);
        }
        foreach (['50%', 'large', '100vw,', '(max-width: 767px)', '100vw; color: red'] as $sizes) {
            $this->assertNotSame([], $registry->check('image', $image + ['sizes' => $sizes], null)[2], $sizes);
        }
        $this->assertNotSame([], $registry->check('image', $image + ['priority' => 'urgent'], null)[2]);
    }

    /**
     * Test describe() lists the custom properties a widget reads
     */
    public function test_variables_in_describe(): void
    {
        $described = array_column($this->registry()->describe(), null, 'name');
        $this->assertContains(['name' => '--lpb-color-primary', 'label' => 'Button background (solid); text and border (outline, link)'], $described['button']['variables']);
        $this->assertContains('--lpb-link-color', array_column($described['text']['variables'], 'name'));
        $this->assertContains('--lpb-color-surface', array_column($described['price-table']['variables'], 'name'));
        $this->assertSame([], $described['spacer']['variables']);
        foreach ($described as $name => $widget) {
            foreach ($widget['variables'] as $variable) {
                $this->assertMatchesRegularExpression('/^--lpb-[a-z0-9-]+$/', $variable['name'], $name);
            }
        }
    }
}
