<?php
namespace Andmarruda\Lpb\Discovery;

use Andmarruda\Lpb\Locales\TranslatableFields;
use Andmarruda\Lpb\Widgets\WidgetRegistry;

/**
 * A delivered page as markdown (ADR 23): what llms-full.txt and the page's
 * .md version are made of. Widgets render in the order frontends render
 * them (a block's widgets, then its child blocks).
 */
class PageMarkdown
{
    public function __construct(private WidgetRegistry $widgets)
    {
    }

    /**
     * @param array $payload A delivered payload (published or preview)
     * @param string|null $url The page's URL: anchored sections (ADR 28) then
     *     get their fragment URL under their heading, so a section can be cited
     */
    public function render(array $payload, ?string $url = null): string
    {
        $parts = [];
        $this->blocks($payload['blocks'] ?? [], $parts, $url);
        $body = trim(implode("\n\n", array_filter($parts, fn (string $part) => trim($part) !== '')));

        $title = trim((string) ($payload['page']['seo']['title'] ?? $payload['page']['title'] ?? ''));
        if ($title !== '' && !str_starts_with($body, '# ')) {
            $body = "# {$title}\n\n{$body}";
        }
        return rtrim($body) . "\n";
    }

    /**
     * The first paragraph of text on the page, for a derived description.
     */
    public function firstParagraph(array $payload): ?string
    {
        foreach ($this->texts($payload['blocks'] ?? []) as $text) {
            if (mb_strlen($text) >= 40) {
                return $text;
            }
        }
        return null;
    }

    /**
     * @param list<string> $parts
     */
    private function blocks(array $blocks, array &$parts, ?string $url): void
    {
        foreach ($blocks as $block) {
            $first = count($parts);
            foreach ($block['widgets'] ?? [] as $instance) {
                $parts[] = $this->widget($instance);
            }
            $this->blocks($block['children'] ?? [], $parts, $url);

            $anchor = $block['anchor'] ?? null;
            if ($url !== null && is_string($anchor) && $anchor !== '') {
                $this->linkSection($parts, $first, strtok($url, '#') . '#' . rawurlencode($anchor));
            }
        }
    }

    /**
     * Puts a section's fragment URL under its first heading, or before its
     * content when it has no heading.
     *
     * @param list<string> $parts
     */
    private function linkSection(array &$parts, int $first, string $link): void
    {
        $line = "<{$link}>";
        for ($i = $first; $i < count($parts); $i++) {
            if (preg_match('/^(#{1,6} [^\n]*)(\n|$)/', $parts[$i], $match)) {
                $parts[$i] = $match[1] . "\n" . $line . substr($parts[$i], strlen($match[1]));
                return;
            }
        }
        if ($first < count($parts)) {
            array_splice($parts, $first, 0, [$line]);
        }
    }

    private function widget(array $instance): string
    {
        $name = (string) ($instance['widget'] ?? '');
        $config = is_array($instance['config'] ?? null) ? $instance['config'] : [];
        $definition = $this->widgets->get($name);
        if ($definition === null) {
            return '';
        }
        if ($definition instanceof ProvidesMarkdown && ($markdown = $definition->toMarkdown($config)) !== null) {
            return $markdown;
        }

        $lines = [];
        foreach (TranslatableFields::paths($this->widgets->schema($name), $config) as $value) {
            if (is_string($value)) {
                $lines[] = str_contains($value, '<') ? Html::toMarkdown($value) : trim($value);
            }
        }
        return implode("\n\n", array_filter($lines));
    }

    /**
     * Plain texts of rich text fields (paragraphs), in page order.
     *
     * @return \Generator<string>
     */
    private function texts(array $blocks): \Generator
    {
        foreach ($blocks as $block) {
            foreach ($block['widgets'] ?? [] as $instance) {
                $name = (string) ($instance['widget'] ?? '');
                if (!$this->widgets->has($name)) {
                    continue;
                }
                foreach (TranslatableFields::paths($this->widgets->schema($name), $instance['config'] ?? []) as $value) {
                    if (is_string($value) && str_contains($value, '<')) {
                        yield Html::toText($value);
                    }
                }
            }
            yield from $this->texts($block['children'] ?? []);
        }
    }
}
