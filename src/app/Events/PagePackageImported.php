<?php
namespace Andmarruda\Lpb\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * A page package was imported (ADR 21); fired after the import is stored.
 */
final class PagePackageImported
{
    use Dispatchable;

    /**
     * @param array $page The new page
     * @param array $manifest The package manifest
     */
    public function __construct(public readonly array $page, public readonly array $manifest)
    {
    }
}
