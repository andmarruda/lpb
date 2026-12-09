<?php
namespace Andmarruda\Lpb\Packages;

use Closure;

/**
 * What a page package holds (ADR 21).
 *
 *     new ExportOptions(withRevisions: true)
 *     (new ExportOptions())->filterMedia(fn (array $media) => $media['collection'] === $tenant)
 */
final class ExportOptions
{
    /**
     * @param bool $withRevisions Add the retained revision history (moving a page)
     * @param bool $workingOnly Leave the published revision out (a draft template)
     * @param Closure(array $media): bool|null $mediaFilter Media the package may hold; a reference to a rejected one fails the export
     */
    public function __construct(
        public readonly bool $withRevisions = false,
        public readonly bool $workingOnly = false,
        public readonly ?Closure $mediaFilter = null,
    ) {
    }

    /**
     * Only media for which $filter returns true may be exported. A page
     * that refers to other media fails with the node and path, so media of
     * another tenant never leave in a package.
     *
     * @param callable(array $media): bool $filter Receives the media record
     */
    public function filterMedia(callable $filter): self
    {
        return new self($this->withRevisions, $this->workingOnly, Closure::fromCallable($filter));
    }
}
