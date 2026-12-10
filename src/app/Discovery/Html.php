<?php
namespace Andmarruda\Lpb\Discovery;

/**
 * Rich text (the sanitized HTML of richText fields) as plain text or as
 * markdown, for descriptions, structured data and llms files (ADR 23).
 */
final class Html
{
    public static function toText(string $html): string
    {
        $html = preg_replace('#<(br|/p|/div|/li|/h[1-6])\b[^>]*>#i', ' ', $html) ?? $html;
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
    }

    public static function toMarkdown(string $html): string
    {
        $replacements = [
            '#<h([1-6])\b[^>]*>(.*?)</h\1>#is' => fn (array $m) => "\n\n" . str_repeat('#', (int) $m[1]) . ' ' . self::inline($m[2]) . "\n\n",
            '#<li\b[^>]*>(.*?)</li>#is' => fn (array $m) => "\n- " . self::inline($m[1]),
            '#<(p|div|blockquote)\b[^>]*>(.*?)</\1>#is' => fn (array $m) => "\n\n" . ($m[1] === 'blockquote' ? '> ' : '') . self::inline($m[2]) . "\n\n",
        ];
        foreach ($replacements as $pattern => $callback) {
            $html = preg_replace_callback($pattern, $callback, $html) ?? $html;
        }
        $markdown = str_replace("\x01", "\n", self::inline($html, keepBreaks: true));
        $markdown = preg_replace("/[ \t]*\n[ \t]*/", "\n", $markdown) ?? $markdown;
        return trim(preg_replace("/\n{3,}/", "\n\n", $markdown) ?? $markdown);
    }

    /**
     * Cut at a word, with an ellipsis, to at most $max characters.
     */
    public static function excerpt(string $text, int $max): string
    {
        if (mb_strlen($text) <= $max) {
            return $text;
        }
        $cut = mb_substr($text, 0, $max - 1);
        $space = mb_strrpos($cut, ' ');
        return rtrim($space !== false && $space > $max / 2 ? mb_substr($cut, 0, $space) : $cut, " ,.;:-") . '…';
    }

    private static function inline(string $html, bool $keepBreaks = false): string
    {
        // Line breaks survive the whitespace folding as \x01 until the end
        $html = preg_replace('#<br\s*/?>#i', "\x01", $html) ?? $html;
        $html = preg_replace_callback('#<a\b[^>]*href=("|\')(.*?)\1[^>]*>(.*?)</a>#is', fn (array $m) => '[' . trim(strip_tags($m[3])) . '](' . $m[2] . ')', $html) ?? $html;
        $html = preg_replace('#<(strong|b)\b[^>]*>(.*?)</\1>#is', '**$2**', $html) ?? $html;
        $html = preg_replace('#<(em|i)\b[^>]*>(.*?)</\1>#is', '*$2*', $html) ?? $html;
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if ($keepBreaks) {
            return $text;
        }
        return trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
    }
}
