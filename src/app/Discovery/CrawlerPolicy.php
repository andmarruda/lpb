<?php
namespace Andmarruda\Lpb\Discovery;

use Andmarruda\Lpb\Exceptions\InvalidValueException;

/**
 * How crawlers may read the pages (ADR 23). The host decides; lpb writes
 * robots.txt, the robots meta and the llms files from it.
 *
 * The default allows every crawler and writes every file.
 */
final readonly class CrawlerPolicy
{
    /**
     * User agents of the main AI crawlers and assistants, for hosts that
     * want rules for them. lpb only lists them and never applies them.
     */
    public const KNOWN_AI_AGENTS = [
        'GPTBot', 'OAI-SearchBot', 'ChatGPT-User',
        'ClaudeBot', 'Claude-SearchBot', 'Claude-User',
        'PerplexityBot', 'Perplexity-User',
        'Google-Extended', 'Applebot-Extended',
        'CCBot', 'Bytespider', 'Meta-ExternalAgent', 'Amazonbot', 'DuckAssistBot', 'cohere-ai', 'MistralAI-User',
    ];

    /**
     * @param list<array{user_agent: string, allow: list<string>, disallow: list<string>}> $rules
     * @param bool $index false writes noindex on every page and leaves them out of the sitemap
     * @param bool $llms false skips llms.txt, llms-full.txt and the markdown versions
     */
    public function __construct(
        public array $rules = [['user_agent' => '*', 'allow' => ['/'], 'disallow' => []]],
        public bool $index = true,
        public bool $llms = true,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     * @throws InvalidValueException
     */
    public static function fromArray(array $data): self
    {
        $unknown = array_diff(array_keys($data), ['rules', 'index', 'llms']);
        if ($unknown !== []) {
            throw new InvalidValueException('Unknown crawler policy keys: ' . implode(', ', $unknown) . '.');
        }

        $rules = [];
        foreach ((array) ($data['rules'] ?? []) as $i => $rule) {
            $agent = trim((string) ($rule['user_agent'] ?? ''));
            if ($agent === '' || preg_match('/[\r\n:]/', $agent)) {
                throw new InvalidValueException("rules/{$i} needs a user_agent.");
            }
            $rules[] = [
                'user_agent' => $agent,
                'allow' => self::paths($rule['allow'] ?? [], "rules/{$i}/allow"),
                'disallow' => self::paths($rule['disallow'] ?? [], "rules/{$i}/disallow"),
            ];
        }

        return new self(
            rules: $rules === [] ? (new self())->rules : $rules,
            index: (bool) ($data['index'] ?? true),
            llms: (bool) ($data['llms'] ?? true),
        );
    }

    /**
     * robots.txt text.
     *
     * @param list<string> $sitemaps Absolute sitemap URLs
     */
    public function robots(array $sitemaps = []): string
    {
        $groups = [];
        foreach ($this->rules as $rule) {
            $lines = ["User-agent: {$rule['user_agent']}"];
            foreach ($rule['allow'] as $path) {
                $lines[] = "Allow: {$path}";
            }
            foreach ($rule['disallow'] as $path) {
                $lines[] = "Disallow: {$path}";
            }
            if ($rule['allow'] === [] && $rule['disallow'] === []) {
                $lines[] = 'Allow: /';
            }
            $groups[] = implode("\n", $lines);
        }
        if (!$this->index) {
            $groups = ["User-agent: *\nDisallow: /"];
        }
        $text = implode("\n\n", $groups) . "\n";
        foreach ($sitemaps as $url) {
            $text .= "\nSitemap: {$url}";
        }
        return rtrim($text, "\n") . "\n";
    }

    /**
     * @return list<string>
     */
    private static function paths(mixed $paths, string $where): array
    {
        $clean = [];
        foreach ((array) $paths as $path) {
            $path = trim((string) $path);
            if ($path === '' || $path[0] !== '/' || preg_match('/[\r\n\s]/', $path)) {
                throw new InvalidValueException("{$where}: paths start with / and have no spaces.");
            }
            $clean[] = $path;
        }
        return $clean;
    }
}
