<?php
namespace Andmarruda\Lpb\Packages;

/**
 * What one export collects while walking the trees: media keys by id, the
 * records by key and the widget versions used.
 *
 * @internal
 */
final class ExportState
{
    /** @var array<string, string> Package key by media id */
    public array $keys = [];

    /** @var array<string, array> Media record by package key */
    public array $records = [];

    /** @var array<string, int> Definition version by widget name */
    public array $widgets = [];

    public function __construct(public readonly ExportOptions $options)
    {
    }
}
