<?php
namespace Andmarruda\Lpb\Providers;

use Illuminate\Support\ServiceProvider;
use Andmarruda\Lpb\Console\DesignBumpCommand;
use Andmarruda\Lpb\Console\InstallMongoCommand;
use Andmarruda\Lpb\Console\LivePruneCommand;
use Andmarruda\Lpb\Console\MakeWidgetCommand;
use Andmarruda\Lpb\Console\MediaVariantsCommand;
use Andmarruda\Lpb\Console\PageExportCommand;
use Andmarruda\Lpb\Console\PageImportCommand;
use Andmarruda\Lpb\Console\TypesCommand;
use Andmarruda\Lpb\Console\UpgradeContentCommand;
use Andmarruda\Lpb\Console\WidgetsSchemaCommand;
use Andmarruda\Lpb\Lpb;
use Andmarruda\Lpb\Widgets\WidgetRegistry;
use Andmarruda\Lpb\Contracts\PageRepositoryInterface;
use Andmarruda\Lpb\Contracts\PageTreeRepositoryInterface;
use Andmarruda\Lpb\Contracts\PageLocaleRepositoryInterface;
use Andmarruda\Lpb\Delivery\LocaleUrls;
use Andmarruda\Lpb\Delivery\DeliveryCache;
use Andmarruda\Lpb\Contracts\PrerendererInterface;
use Andmarruda\Lpb\Contracts\ShareImageCapturerInterface;
use Andmarruda\Lpb\Discovery\Discovery;
use Andmarruda\Lpb\Events\PagePublished;
use Andmarruda\Lpb\Discovery\GenerateShareImage;
use Andmarruda\Lpb\Discovery\HttpPrerenderer;
use Andmarruda\Lpb\Discovery\HttpShareImageCapturer;
use Andmarruda\Lpb\Discovery\NullPrerenderer;
use Andmarruda\Lpb\Discovery\ShareImages;
use Andmarruda\Lpb\Media\MediaStorage;
use Illuminate\Http\Client\Factory as HttpClient;
use Andmarruda\Lpb\Contracts\PublishingServiceInterface;
use Andmarruda\Lpb\Publishing\PublishingService;
use Andmarruda\Lpb\Contracts\BlockRepositoryInterface;
use Andmarruda\Lpb\Contracts\MenuRepositoryInterface;
use Andmarruda\Lpb\Contracts\MediaRepositoryInterface;
use Andmarruda\Lpb\Contracts\LiveRepositoryInterface;
use Andmarruda\Lpb\Contracts\RevisionRepositoryInterface;
use Andmarruda\Lpb\Events\PageTreeSaved;
use Andmarruda\Lpb\Live\LiveSessions;
use Andmarruda\Lpb\Contracts\SettingsRepositoryInterface;
use Andmarruda\Lpb\Contracts\MediaContentsRepositoryInterface;
use Andmarruda\Lpb\Contracts\MediaPartRepositoryInterface;
use Andmarruda\Lpb\Delivery\BumpDesignVersion;
use Andmarruda\Lpb\Events\MediaChanged;
use Andmarruda\Lpb\Delivery\UpdatePointers;
use Andmarruda\Lpb\Events\TemplateChanged;
use Andmarruda\Lpb\Webhooks\NotifyWebhooks;
use Andmarruda\Lpb\Http\Shell;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Andmarruda\Lpb\Contracts\TemplateRepositoryInterface;
use Andmarruda\Lpb\Repositories\Sql;
use Andmarruda\Lpb\Repositories\Mongo;

class DatabaseAbstractionServiceProvider extends ServiceProvider
{
    /**
     * Repository contracts mapped to their [SQL, MongoDB] implementations.
     *
     * @var array<class-string, array{class-string, class-string}>
     */
    protected array $repositories = [
        PageRepositoryInterface::class        => [Sql\PageRepository::class, Mongo\PageRepository::class],
        PageTreeRepositoryInterface::class    => [Sql\PageTreeRepository::class, Mongo\PageTreeRepository::class],
        PageLocaleRepositoryInterface::class  => [Sql\PageLocaleRepository::class, Mongo\PageLocaleRepository::class],
        TemplateRepositoryInterface::class    => [Sql\TemplateRepository::class, Mongo\TemplateRepository::class],
        BlockRepositoryInterface::class       => [Sql\BlockRepository::class, Mongo\BlockRepository::class],
        MenuRepositoryInterface::class        => [Sql\MenuRepository::class, Mongo\MenuRepository::class],
        MediaRepositoryInterface::class       => [Sql\MediaRepository::class, Mongo\MediaRepository::class],
        MediaContentsRepositoryInterface::class => [Sql\MediaContentsRepository::class, Mongo\MediaContentsRepository::class],
        MediaPartRepositoryInterface::class   => [Sql\MediaPartRepository::class, Mongo\MediaPartRepository::class],
        RevisionRepositoryInterface::class    => [Sql\RevisionRepository::class, Mongo\RevisionRepository::class],
        SettingsRepositoryInterface::class    => [Sql\SettingsRepository::class, Mongo\SettingsRepository::class],
        LiveRepositoryInterface::class        => [Sql\LiveRepository::class, Mongo\LiveRepository::class],
    ];

    public function register(): void
    {
        $this->mergeConfigFrom(
            __DIR__ . '/../../config/laravel-page-builder.php',
            'laravel-page-builder'
        );

        $useMongo = $this->usesMongo();

        foreach ($this->repositories as $contract => [$sqlImplementation, $mongoImplementation]) {
            $this->app->bind($contract, $useMongo ? $mongoImplementation : $sqlImplementation);
        }

        $this->app->singleton(WidgetRegistry::class);
        $this->app->bind(PublishingServiceInterface::class, PublishingService::class);
        $this->app->singleton(Lpb::class);
        $this->app->singleton(LiveSessions::class);
        $this->app->singleton(LocaleUrls::class);

        // Search and AI discovery (ADR 23)
        $this->app->singleton(Discovery::class);
        $this->app->singleton(ShareImages::class, fn ($app) => new ShareImages(
            $app->make(SettingsRepositoryInterface::class),
            $app->make(MediaStorage::class),
            $app->bound(ShareImageCapturerInterface::class) ? $app->make(ShareImageCapturerInterface::class) : null,
            (int) config('laravel-page-builder.share_image.width', 1200),
            (int) config('laravel-page-builder.share_image.height', 630),
        ));
        if (!$this->app->bound(ShareImageCapturerInterface::class) && ($capture = config('laravel-page-builder.share_image.capture_url'))) {
            $this->app->singleton(ShareImageCapturerInterface::class, fn ($app) => new HttpShareImageCapturer($app->make(HttpClient::class), (string) $capture));
        }
        // Image variants (ADR 27)
        $this->app->singletonIf(\Andmarruda\Lpb\Contracts\ImageVariantGeneratorInterface::class, function () {
            $quality = max(1, min(100, (int) config('laravel-page-builder.media.variant_quality', 80)));
            return match (true) {
                \Andmarruda\Lpb\Media\Variants\GdVariantGenerator::available() => new \Andmarruda\Lpb\Media\Variants\GdVariantGenerator($quality),
                \Andmarruda\Lpb\Media\Variants\ImagickVariantGenerator::available() => new \Andmarruda\Lpb\Media\Variants\ImagickVariantGenerator($quality),
                default => new \Andmarruda\Lpb\Media\Variants\NullVariantGenerator(),
            };
        });
        $this->app->singletonIf(PrerendererInterface::class, function ($app) {
            $url = config('laravel-page-builder.prerender.url');
            return $url
                ? new HttpPrerenderer($app->make(HttpClient::class), $app->make(DeliveryCache::class), (string) $url, (float) config('laravel-page-builder.prerender.timeout', 3))
                : new NullPrerenderer();
        });
    }

    public function boot(): void
    {
        // Delivery pointers, design version and webhooks follow the publishing
        // events; listeners are resolved when an event fires, not at boot
        foreach ([UpdatePointers::class, NotifyWebhooks::class] as $listener) {
            foreach ($listener::listens() as $event => $method) {
                Event::listen($event, [$listener, $method]);
            }
        }
        Event::listen(TemplateChanged::class, BumpDesignVersion::class);
        Event::listen(MediaChanged::class, BumpDesignVersion::class);
        Event::listen(PageTreeSaved::class, [LiveSessions::class, 'treeSaved']);
        if (config('laravel-page-builder.share_image.generate', false)) {
            Event::listen(PagePublished::class, GenerateShareImage::class);
        }

        // Shell views: <x-lpb::head :page="$lpb" />, @lpbPayload and lpb::shell
        $views = __DIR__ . '/../../resources/views';
        $this->loadViewsFrom($views, 'lpb');
        Blade::anonymousComponentPath("{$views}/components", 'lpb');
        Blade::directive('lpbBody', fn (string $expression) => '<?php echo \\' . Shell::class . '::body(' . ($expression !== '' ? $expression : '$lpb') . '); ?>');
        Blade::directive('lpbPayload', fn (string $expression) => '<?php echo \\' . Shell::class . '::payloadScript(' . ($expression !== '' ? $expression : '$lpb') . '); ?>');

        if (config('laravel-page-builder.routes.enabled', true)) {
            $this->loadRoutesFrom(__DIR__ . '/../../routes/lpb.php');
        }

        // The host application grants editing and publishing; until it does, both are denied
        foreach (['lpb.edit', 'lpb.publish'] as $ability) {
            if (!Gate::has($ability)) {
                Gate::define($ability, fn ($user = null) => false);
            }
        }

        if ($this->app->runningInConsole()) {
            // Publish config
            $this->publishes([
                __DIR__ . '/../../config/laravel-page-builder.php' => config_path('laravel-page-builder.php'),
            ], 'lpb-config');

            // Publish the shell views
            $this->publishes([
                __DIR__ . '/../../resources/views' => resource_path('views/vendor/lpb'),
            ], 'lpb-views');

            // Publish SQL migrations
            $this->publishes([
                __DIR__ . '/../../database/migrations/sql' => database_path('migrations'),
            ], 'lpb-migrations-sql');

            // MongoDB collections, validators and indexes are created by a command instead of migrations
            $this->commands([
                DesignBumpCommand::class,
                InstallMongoCommand::class,
                LivePruneCommand::class,
                MakeWidgetCommand::class,
                MediaVariantsCommand::class,
                PageExportCommand::class,
                PageImportCommand::class,
                TypesCommand::class,
                UpgradeContentCommand::class,
                WidgetsSchemaCommand::class,
            ]);
        }
    }

    /**
     * Whether the configured driver is MongoDB ('mongodb', or the 'mongo' alias).
     *
     * @return bool
     */
    protected function usesMongo(): bool
    {
        return in_array(config('laravel-page-builder.database_driver', 'sql'), ['mongodb', 'mongo'], true);
    }
}
