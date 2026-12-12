<?php

namespace Andmarruda\Lpb\Tests\Unit\Media;

use Andmarruda\Lpb\Exceptions\InvalidValueException;
use Andmarruda\Lpb\Media\SceneSvg;
use Andmarruda\Lpb\Validation\ConfigValidator;
use Andmarruda\Lpb\Widgets\Library\Scene;
use Andmarruda\Lpb\Widgets\WidgetRegistry;
use Illuminate\Container\Container;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the layered SVG import (ADR 18)
 */
class SceneSvgTest extends TestCase
{
    private static function svg(string $body, string $root = 'viewBox="0 0 1600 900"'): string
    {
        return '<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" ' . $root . '>' . $body . '</svg>';
    }

    /**
     * @return array<string, string> Part SVGs by name
     */
    private static function parts(array $import): array
    {
        return array_map(fn (string $svg) => preg_replace('/>\s+</', '><', $svg), array_column($import['parts'], 'svg', 'name'));
    }

    private function rejects(string $svg, string $message): void
    {
        try {
            SceneSvg::import($svg);
            $this->fail("Accepted: {$message}");
        } catch (InvalidValueException $e) {
            $this->assertStringContainsString($message, $e->getMessage());
        }
    }

    /**
     * Test scripts, event handlers, foreign objects and href animations are removed
     */
    public function test_removes_active_content(): void
    {
        $import = SceneSvg::import(self::svg(
            '<script>alert(1)</script>'
            . '<g id="tree" onclick="alert(2)"><rect width="10" height="10" onload="alert(3)" onmouseover="x()"/>'
            . '<foreignObject><div xmlns="http://www.w3.org/1999/xhtml" onclick="y()">x</div></foreignObject>'
            . '<a href="#x"><animate attributeName="href" to="javascript:alert(4)"/><set attributeName="xlink:href" to="javascript:alert(5)"/><animate attributeName="opacity" from="0" to="1" dur="1s"/></a></g>',
            'viewBox="0 0 100 100" onload="alert(6)"'
        ));

        foreach ([$import['svg'], ...array_values(self::parts($import))] as $svg) {
            $this->assertStringNotContainsStringIgnoringCase('script', $svg);
            $this->assertStringNotContainsStringIgnoringCase('alert', $svg);
            $this->assertStringNotContainsStringIgnoringCase('onclick', $svg);
            $this->assertStringNotContainsStringIgnoringCase('onload', $svg);
            $this->assertStringNotContainsStringIgnoringCase('foreignObject', $svg);
        }
        $this->assertStringContainsString('<a href="#x"', self::parts($import)['tree']);
    }

    /**
     * Test links stay only to fragments and data: PNG, JPEG, WebP or AVIF images
     */
    public function test_keeps_only_safe_links(): void
    {
        $tree = self::parts(SceneSvg::import(self::svg(
            '<defs><linearGradient id="g"/></defs><g id="tree">'
            . '<use href="#g"/><use xlink:href="#g"/>'
            . '<image href="https://evil.example/x.png"/><image xlink:href="//evil.example/y.png"/><image href="javascript:alert(1)"/>'
            . '<image href="data:image/svg+xml;base64,PHN2Zz4="/><image href="data:text/html,hi"/>'
            . '<image href="data:image/png;base64,AAAA"/><image href="data:image/webp;base64,BBBB"/></g>'
        )))['tree'];

        $this->assertStringNotContainsString('evil', $tree);
        $this->assertStringNotContainsString('javascript', $tree);
        $this->assertStringNotContainsString('svg+xml', $tree);
        $this->assertStringNotContainsString('text/html', $tree);
        $this->assertStringContainsString('data:image/png;base64,AAAA', $tree);
        $this->assertStringContainsString('data:image/webp;base64,BBBB', $tree);
        $this->assertSame(2, substr_count($tree, 'href="#g"'));
    }

    /**
     * Test CSS loses @import and url() other than fragments, in <style> and style=""
     */
    public function test_cleans_css(): void
    {
        $import = SceneSvg::import(self::svg(
            '<style>@import url(https://evil.example/a.css); @import "b.css"; .a { fill: url(#sky) } .b { background: url("https://evil.example/c.png") }</style>'
            . '<defs><linearGradient id="sky"/></defs>'
            . '<g id="tree" style="fill: url(#sky); background-image: url(https://evil.example/e.png)" filter="url(https://evil.example/f.svg#x)"><rect class="a" width="1" height="1"/></g>'
        ));

        foreach ([$import['svg'], self::parts($import)['tree']] as $svg) {
            $this->assertStringNotContainsString('evil', $svg);
            $this->assertStringNotContainsString('@import', $svg);
            $this->assertStringContainsString('url(#sky)', $svg);
        }
        // A definition used by the styles comes with every part
        $this->assertStringContainsString('<linearGradient id="sky"', self::parts($import)['tree']);
    }

    /**
     * Test CSS that could still load a file once cleaned is refused: escapes, comments joining a URL, quoted url() tricks, image-set()
     */
    public function test_refuses_css_that_could_load_files(): void
    {
        $message = 'only url(#id) is allowed';
        // An escaped url( is already emptied by the sanitizer
        $this->assertStringNotContainsString('evil', SceneSvg::import(self::svg('<style>.c { background: u\\72l(https://evil.example/d.png) }</style><g id="a"/>'))['svg']);
        // Quoted url() values that would split into a remote url() once cleaned become none
        foreach ([
            '<style>@font-face{src:url("#a) , url(ht/**/tps://evil.example/f.woff")}</style><g id="a"/>',
            '<g id="a" style="fill:url(&quot;#a) , url(ht/**/tps://evil.example/f&quot;)"/>',
        ] as $body) {
            $import = SceneSvg::import(self::svg($body));
            foreach ([$import['svg'], ...array_column($import['parts'], 'svg')] as $svg) {
                $this->assertStringNotContainsString('evil', $svg);
            }
        }
        $this->rejects(self::svg('<style>rect{mask-image:image-set("ht/**/tps://evil.example/m.png" 1x)}</style><g id="a"/>'), $message);
    }

    /**
     * Test a viewBox or box with huge or infinite numbers is refused, not a server error
     */
    public function test_refuses_huge_coordinates(): void
    {
        $this->rejects(self::svg('<g id="a"/>', 'viewBox="0 0 1e20 1e20"'), 'viewBox');
        $this->rejects(self::svg('<g id="a"/>', 'viewBox="0 0 1e400 10"'), 'viewBox');
        $this->rejects(self::svg('<g id="a" data-lpb-box="0 0 1e9 10"/>'), 'data-lpb-box');
    }

    /**
     * Test a DOCTYPE, entities and documents that are not SVG are refused
     */
    public function test_refuses_dtds_and_other_documents(): void
    {
        $this->rejects('<?xml version="1.0"?><!DOCTYPE svg [<!ENTITY x "boom">]>' . self::svg('<g id="a"><text>&x;</text></g>'), 'DOCTYPE');
        $this->rejects('<!DOCTYPE svg PUBLIC "-//W3C//DTD SVG 1.1//EN" "http://www.w3.org/Graphics/SVG/1.1/DTD/svg11.dtd">' . self::svg('<g id="a"/>'), 'DOCTYPE');
        $this->rejects('<!ENTITY x SYSTEM "file:///etc/passwd">' . self::svg('<g id="a"/>'), 'DOCTYPE');
        $this->rejects(self::svg('<g id="a"><text>&xxe;</text></g>'), 'not well formed at line 1');
        $this->rejects('<html><body/></html>', 'root element must be <svg>');
        $this->rejects('<svg viewBox="0 0 1 1"><g id="a"/></svg>', 'root element must be <svg> in the SVG namespace');
        $this->rejects('not xml', 'not well formed');
    }

    /**
     * Test the element and depth limits
     */
    public function test_limits(): void
    {
        $this->rejects(self::svg('<g id="a">' . str_repeat('<rect/>', SceneSvg::MAX_ELEMENTS) . '</g>'), 'more than 20000 elements');
        $this->rejects(self::svg('<g id="a">' . str_repeat('<g>', 70) . str_repeat('</g>', 70) . '</g>'), 'deeper than 64');

        $groups = implode('', array_map(fn ($i) => "<g id=\"g{$i}\"><rect/></g>", range(1, 25)));
        $this->rejects(self::svg($groups), 'at most 24 layers; remove or merge these groups: g25.');
        $this->rejects(self::svg('<rect/>' . $groups), 'g24, g25.');
        $this->assertCount(24, SceneSvg::import(self::svg(implode('', array_map(fn ($i) => "<g id=\"g{$i}\"/>", range(1, 24)))))['parts']);
    }

    /**
     * Test top-level groups become parts with the drawing's viewBox, loose content becomes base
     */
    public function test_splits_groups_into_parts(): void
    {
        $import = SceneSvg::import(self::svg(
            '<title>Drawing</title><g id="Sky"><rect width="1600" height="900"/></g><circle r="5"/><g><path d="M0 0"/></g>'
            . '<g id="guides" data-lpb-skip=""><line/></g><g id="tree-1"><title>  A   tall tree </title><rect/></g>',
            'viewBox="0 0 1600 900" fill="none" width="800" height="450"'
        ));

        $this->assertSame(['base', 'sky', 'tree-1'], array_column($import['parts'], 'name'));
        $parts = self::parts($import);
        $this->assertStringContainsString('<circle r="5"/><g><path d="M0 0"/></g>', $parts['base']);
        $this->assertStringNotContainsString('rect', $parts['base']);
        foreach ($parts as $svg) {
            $this->assertMatchesRegularExpression('#^<svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 1600 900" width="1600" height="900">#', $svg);
            $this->assertStringNotContainsString('guides', $svg);
            $this->assertStringNotContainsString('Drawing', $svg);
        }
        $this->assertSame([1600.0, 900.0, '16:9'], [$import['width'], $import['height'], $import['aspect']]);
        $this->assertSame(['', '', 'A tall tree'], array_column($import['layers'], 'alt'));
    }

    /**
     * Test each part keeps only the definitions it refers to, followed transitively
     */
    public function test_prunes_definitions(): void
    {
        $parts = self::parts(SceneSvg::import(self::svg(
            '<defs><linearGradient id="base-paint"><stop/></linearGradient><linearGradient id="bark" xlink:href="#base-paint"/>'
            . '<clipPath id="clip"><rect/></clipPath><filter id="blur"><feGaussianBlur/></filter><symbol id="leaf"><path fill="url(#leaf-paint)"/></symbol>'
            . '<radialGradient id="leaf-paint"/></defs>'
            . '<g id="tree"><rect fill="url(#bark)" clip-path="url(\'#clip\')"/><use href="#leaf"/></g>'
            . '<g id="sun" style="filter: url(#blur)"><circle/></g><g id="cloud"><circle/></g>'
        )));

        foreach (['bark', 'base-paint', 'clip', 'leaf', 'leaf-paint'] as $id) {
            $this->assertStringContainsString("id=\"{$id}\"", $parts['tree'], $id);
        }
        $this->assertStringNotContainsString('id="blur"', $parts['tree']);
        $this->assertStringContainsString('id="blur"', $parts['sun']);
        $this->assertStringNotContainsString('<linearGradient', $parts['sun']);
        $this->assertStringNotContainsString('<defs', $parts['cloud']);
    }

    /**
     * Test a frames group gives one part per child group and a frames layer
     */
    public function test_frames(): void
    {
        $import = SceneSvg::import(self::svg('<g id="walk" data-lpb-frames="" transform="translate(10 0)"><title>Walking</title><g><circle r="1"/></g><g><circle r="2"/></g><g><circle r="3"/></g></g>'));

        $this->assertSame(['walk-1', 'walk-2', 'walk-3'], array_column($import['parts'], 'name'));
        $this->assertStringContainsString('<g id="walk" transform="translate(10 0)"><g><circle r="2"/></g></g>', self::parts($import)['walk-2']);
        $this->assertSame(['type' => 'frames', 'parts' => ['walk-1', 'walk-2', 'walk-3'], 'alt' => 'Walking'], array_intersect_key($import['layers'][0], array_flip(['type', 'parts', 'alt'])));

        $this->rejects(self::svg('<g id="walk" data-lpb-frames=""><g/></g>'), 'between 2 and 60');
        $this->rejects(self::svg('<g id="' . str_repeat('w', 40) . '" data-lpb-frames=""><g/><g/></g>'), 'longer than 40');
    }

    /**
     * Test data-lpb-box crops the part and places the layer, data-lpb-origin and data-lpb-depth
     */
    public function test_box_origin_and_depth(): void
    {
        $import = SceneSvg::import(self::svg(
            '<g id="tree" data-lpb-box="400 100 200 400" data-lpb-origin="500 500" data-lpb-depth="0.5"><rect/></g>'
            . '<g id="arm" data-lpb-origin="160 810" data-lpb-depth="-1"><rect/></g>'
            . '<g id="sign" data-lpb-box="-100,90.5 533.333 300"><rect/></g>'
        ));
        [$tree, $arm, $sign] = $import['layers'];

        $this->assertStringContainsString('viewBox="400 100 200 400" width="200" height="400"', self::parts($import)['tree']);
        $this->assertSame(['anchor' => 'top-left', 'offset_x' => '25%', 'offset_y' => '11.11%', 'width' => '12.5%', 'fit' => 'contain'], $tree['placement']);
        $this->assertSame(['x' => 50.0, 'y' => 100.0], $tree['origin']);
        $this->assertSame(0.5, $tree['depth']);

        $this->assertSame(['anchor' => 'top-left', 'width' => '100%', 'fit' => 'contain'], $arm['placement']);
        $this->assertSame(['x' => 10.0, 'y' => 90.0], $arm['origin']);
        $this->assertSame(-1.0, $arm['depth']);

        $this->assertSame(['anchor' => 'top-left', 'offset_x' => '-6.25%', 'offset_y' => '10.06%', 'width' => '33.33%', 'fit' => 'contain'], $sign['placement']);
        $this->assertStringNotContainsString('data-lpb', self::parts($import)['tree']);

        // A viewBox that does not start at 0 0
        $shifted = SceneSvg::import(self::svg('<g id="a" data-lpb-box="150 50 50 50" data-lpb-origin="175 100"/>', 'viewBox="100 0 200 100"'))['layers'][0];
        $this->assertSame(['25%', '50%', '25%'], [$shifted['placement']['offset_x'], $shifted['placement']['offset_y'], $shifted['placement']['width']]);
        $this->assertSame(['x' => 50.0, 'y' => 100.0], $shifted['origin']);

        $this->rejects(self::svg('<g id="a" data-lpb-box="1 2 3"/>'), 'data-lpb-box of \'a\'');
        $this->rejects(self::svg('<g id="a" data-lpb-box="1 2 0 3"/>'), 'positive width');
        $this->rejects(self::svg('<g id="a" data-lpb-origin="x y"/>'), 'data-lpb-origin of \'a\'');
        $this->rejects(self::svg('<g id="a" data-lpb-origin="5000 0"/>'), 'too far outside');
        $this->rejects(self::svg('<g id="a" data-lpb-depth="2"/>'), 'from -1 to 1');
    }

    /**
     * Test the aspect is the reduced viewBox ratio, or none
     */
    public function test_aspect_and_view_box(): void
    {
        $aspect = fn (string $root) => SceneSvg::import(self::svg('<g id="a"/>', $root))['aspect'];

        $this->assertSame('16:9', $aspect('viewBox="0 0 1920 1080"'));
        $this->assertSame('8:5', $aspect('viewBox="0,0,1600,1000"'));
        $this->assertSame('12:5', $aspect('viewBox="0 0 2400 1000"'));
        $this->assertSame('4:5', $aspect('viewBox="0 0 800 1000"'));
        $this->assertSame('none', $aspect('viewBox="0 0 1000 562"'));
        $this->assertSame('none', $aspect('viewBox="0 0 100.5 50"'));
        $this->assertSame('2:1', $aspect('width="200px" height="100"'));

        $this->rejects(self::svg('<g id="a"/>', 'width="10cm" height="5cm"'), 'needs a viewBox');
        $this->rejects(self::svg('<g id="a"/>', ''), 'needs a viewBox');
        $this->rejects(self::svg('<g id="a"/>', 'viewBox="0 0 0 10"'), 'needs a viewBox');
    }

    /**
     * Test invalid, duplicate and missing group names are clear errors
     */
    public function test_name_errors(): void
    {
        $this->rejects(self::svg('<g id="big tree"/><g id="sun_1"/><g id="ok"/>'), 'at most 40 characters: big tree, sun_1.');
        $this->rejects(self::svg('<g id="Tree"/><g id="tree"/>'), "Two parts are named 'tree'");
        $this->rejects(self::svg('<rect/><g id="base"/>'), "Two parts are named 'base'");
        $this->rejects(self::svg('<title>x</title><g id="a" data-lpb-skip=""/>'), 'nothing to import');
    }

    /**
     * Test the suggested scene is a valid scene config with part references
     */
    public function test_suggested_scene(): void
    {
        $import = SceneSvg::import(self::svg('<rect/><g id="tree" data-lpb-box="400 100 200 400" data-lpb-origin="500 500"><title>Tree</title></g><g id="walk" data-lpb-frames="" data-lpb-depth="-0.5"><g/><g/></g>'));
        $scene = SceneSvg::scene($import, 12);

        $this->assertSame('16:9', $scene['aspect']);
        $this->assertSame(['type' => 'image', 'media' => ['$media' => 12, 'part' => 'base'], 'z' => 0, 'placements' => [['anchor' => 'top-left', 'width' => '100%', 'fit' => 'contain']]], $scene['layers'][0]);
        $this->assertSame(['$media' => 12, 'part' => 'tree'], $scene['layers'][1]['media']);
        $this->assertSame(['x' => 50.0, 'y' => 100.0], $scene['layers'][1]['origin']);
        $this->assertSame([['image' => ['$media' => 12, 'part' => 'walk-1']], ['image' => ['$media' => 12, 'part' => 'walk-2']]], $scene['layers'][2]['frames']);
        $this->assertSame([2, -0.5], [$scene['layers'][2]['z'], $scene['layers'][2]['depth']]);

        $registry = (new WidgetRegistry(new Container(), new ConfigValidator()))->register(new Scene(['desktop']));
        $this->assertSame([], $registry->check('scene', $scene, null)[2]);
    }

    /**
     * Test parse errors give the line, the column and a hint (ADR 25)
     */
    public function test_parse_errors_point_at_the_problem(): void
    {
        $this->rejects(self::svg("<g id=\"a\">\n<text>Tom & Jerry</text></g>"), 'line 2, column');
        $this->rejects(self::svg('<g id="a"><text>Tom & Jerry</text></g>'), '&amp;');
        $this->rejects(self::svg('<g id="a"><rect></g>'), 'not well formed at line 1');
    }

    /**
     * Test data-lpb-origin in percent of the group's box (ADR 25)
     */
    public function test_origin_in_percent(): void
    {
        $layer = SceneSvg::import(self::svg('<g id="a" data-lpb-box="400 100 200 400" data-lpb-origin="50% 100%"><rect/></g>'))['layers'][0];
        $this->assertSame(['x' => 50.0, 'y' => 100.0], $layer['origin']);

        $this->rejects(self::svg('<g id="a" data-lpb-origin="50% 100"/>'), 'mixes units');
    }

    /**
     * Test a full-size background rect suggests the scene's background color, and reduced ratios get a note (ADR 25)
     */
    public function test_background_color_and_aspect_note(): void
    {
        $import = SceneSvg::import(self::svg('<rect width="1600" height="900" fill="#fed"/><g id="a"><rect/></g>'));
        $this->assertSame('#ffeedd', $import['background_color']);
        $this->assertSame('#ffeedd', SceneSvg::scene($import, 7)['background_color']);
        $this->assertSame(['aspect_note' => "16:9 is the same ratio as the drawing's 1600:900, written reduced."], SceneSvg::notes($import));
        $this->assertSame([], SceneSvg::notes(SceneSvg::import(self::svg('<g id="a"/>', 'viewBox="0 0 16 9"'))));

        $partial = SceneSvg::import(self::svg('<rect width="800" height="900" fill="#ffeedd"/><g id="a"><rect/></g>'));
        $this->assertArrayNotHasKey('background_color', SceneSvg::scene($partial, 7));

        $wide = SceneSvg::import(self::svg('<g id="a"><rect/></g>', 'viewBox="0 0 1600 1000"'));
        $this->assertSame('8:5', $wide['aspect']);
        $this->assertSame(['aspect_note' => "8:5 is the same ratio as the drawing's 1600:1000, written reduced."], SceneSvg::notes($wide));
    }
}
