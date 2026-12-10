<?php
namespace Andmarruda\Lpb\Discovery;

use Andmarruda\Lpb\Delivery\PageDeliveryService;
use Andmarruda\Lpb\Events\PagePublished;
use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * Takes the share image of a page lpb serves when it is published (ADR 23),
 * with laravel-page-builder.share_image.generate on. Hosts that serve pages
 * elsewhere (a static export, for instance) call
 * Lpb::discovery()->shareImages()->generate() once the page is reachable.
 */
class GenerateShareImage implements ShouldQueue
{
    public function __construct(private PageDeliveryService $delivery, private Discovery $discovery)
    {
    }

    public function handle(PagePublished $event): void
    {
        $payload = $this->delivery->published($event->slug, $event->locale ?? \Andmarruda\Lpb\ValueObjects\CacheKey::DEFAULT);
        if ($payload === null) {
            return;
        }
        $head = $this->discovery->head($payload);
        $this->discovery->shareImages()->generate($payload, $head['canonical'], $head['title']);
    }
}
