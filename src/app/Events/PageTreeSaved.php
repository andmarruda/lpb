<?php
namespace Andmarruda\Lpb\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * A page's working tree was saved (including restores). Live sessions
 * record the change (ADR 16).
 */
final class PageTreeSaved
{
    use Dispatchable;

    public function __construct(public readonly string $pageId, public readonly int $treeVersion)
    {
    }
}
