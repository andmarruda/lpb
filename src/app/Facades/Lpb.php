<?php
namespace Andmarruda\Lpb\Facades;

use Illuminate\Support\Facades\Facade;

/**
 * @method static \Andmarruda\Lpb\Widgets\WidgetRegistry widgets()
 * @method static \Andmarruda\Lpb\Packages\PagePackages packages()
 * @method static \Andmarruda\Lpb\Delivery\PageDeliveryService delivery()
 * @method static \Andmarruda\Lpb\Media\MediaStorage media()
 * @method static void resolveLocaleUrlUsing(?callable $resolver)
 * @method static void reusableMediaUsing(?callable $filter)
 * @method static \Andmarruda\Lpb\Discovery\Discovery discovery()
 * @method static void describePublisherUsing(?callable $resolver)
 * @method static void crawlerPolicyUsing(?callable $resolver)
 * @method static void shareImageUsing(?callable $resolver)
 * @method static void extendStructuredDataUsing(callable $extension)
 * @method static \Symfony\Component\HttpFoundation\Response view(string $slug, ?string $locale = null)
 * @method static \Symfony\Component\HttpFoundation\Response inertia(string $slug, ?string $locale = null)
 *
 * @see \Andmarruda\Lpb\Lpb
 */
class Lpb extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return \Andmarruda\Lpb\Lpb::class;
    }
}
