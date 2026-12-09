<?php
namespace Andmarruda\Lpb\Packages;

use Closure;

/**
 * How a page package is imported (ADR 21).
 *
 *     new ImportOptions(slug: 'bella-copy', draft: true)
 *     (new ImportOptions())->beforeStore(fn (array $page, array $media) => Site::attach($page['id']))
 */
final class ImportOptions
{
    /**
     * @param string|null $slug New slug; without it a taken slug fails the import
     * @param bool $keepIds Keep the page, node and revision ids; fails if any exists
     * @param bool $draft Import unpublished, even when the package has a published revision
     * @param bool $reuseMedia Use a media record already on the target disk with the same sha256
     * @param Closure(array $page, array $media): void|null $beforeStoreHook Runs inside the import, see beforeStore()
     * @param array<string, string> $localeSlugs New slugs of language versions by locale (ADR 22); without one, a taken slug fails the import
     */
    public function __construct(
        public readonly ?string $slug = null,
        public readonly bool $keepIds = false,
        public readonly bool $draft = false,
        public readonly bool $reuseMedia = false,
        public readonly ?Closure $beforeStoreHook = null,
        public readonly array $localeSlugs = [],
    ) {
    }

    /**
     * Run $hook after the page is stored and before the import ends, with
     * the new page and its media records by package key. An exception from
     * it undoes the import (a transaction on SQL, cleanup on MongoDB).
     *
     * @param callable(array $page, array $media): void $hook
     */
    public function beforeStore(callable $hook): self
    {
        return new self($this->slug, $this->keepIds, $this->draft, $this->reuseMedia, Closure::fromCallable($hook), $this->localeSlugs);
    }
}
