<?php
namespace Andmarruda\Lpb\Media;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Makes the variants of an uploaded or replaced image (ADR 27), on the
 * queue so the upload does not wait.
 */
class GenerateMediaVariants implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 2;

    /**
     * @param string $path The file the variants are made from; a replaced file is skipped
     */
    public function __construct(public string|int $mediaId, public string $path)
    {
        if ($queue = config('laravel-page-builder.media.variant_queue')) {
            $this->onQueue($queue);
        }
    }

    public function handle(MediaStorage $storage): void
    {
        $storage->makeVariants($this->mediaId, $this->path);
    }
}
