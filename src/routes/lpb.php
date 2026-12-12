<?php

use Andmarruda\Lpb\Http\Controllers\DeliveryController;
use Andmarruda\Lpb\Http\Controllers\Editor\LocaleController;
use Andmarruda\Lpb\Http\Controllers\Editor\MediaController;
use Andmarruda\Lpb\Http\Controllers\Editor\MenuController;
use Andmarruda\Lpb\Http\Controllers\Editor\PageController;
use Andmarruda\Lpb\Http\Controllers\Editor\TemplateController;
use Andmarruda\Lpb\Http\Controllers\Editor\WidgetController;
use Andmarruda\Lpb\Http\Controllers\LiveController;
use Andmarruda\Lpb\Http\Controllers\MediaFileController;
use Andmarruda\Lpb\Http\Controllers\DiscoveryController;
use Andmarruda\Lpb\Http\Controllers\PageViewController;
use Andmarruda\Lpb\Http\Controllers\ScenePreviewController;
use Illuminate\Support\Facades\Route;

/*
| JSON APIs of the page builder (docs/openapi.yaml). Loaded by the service
| provider unless laravel-page-builder.routes.enabled is false.
*/

Route::prefix(config('laravel-page-builder.routes.prefix', 'lpb/api'))->name('lpb.')->group(function () {
    // Delivery (public)
    Route::middleware(config('laravel-page-builder.routes.middleware', ['api']))->group(function () {
        Route::get('pages/{slug}', [DeliveryController::class, 'page'])->name('pages.show');
        Route::get('menus/{location}', [DeliveryController::class, 'menu'])->name('menus.show');
        Route::get('preview/{token}', [DeliveryController::class, 'preview'])->middleware('signed')->name('preview');
        // Signed too: the controller checks the signature ignoring the ?after= cursor
        Route::get('live/{token}', [LiveController::class, 'show'])->name('live');
        Route::get('media/{id}/scene-preview', ScenePreviewController::class)->middleware('signed')->name('media.scene-preview');
        Route::get('media/{media}/{file}', MediaFileController::class)->where('file', '[a-z0-9]+\\.[a-z0-9]+')->name('media.file');
        Route::get('media/{media}/{part}/{file}', [MediaFileController::class, 'part'])->where(['part' => '[a-z0-9-]{1,40}', 'file' => '[a-z0-9-]+\\.[a-z0-9]+'])->name('media.part');
    });

    // Editor (protected by middleware and the lpb.edit / lpb.publish Gates)
    Route::prefix('editor')->name('editor.')->middleware(config('laravel-page-builder.editor.middleware', ['web', 'auth']))->group(function () {
        Route::get('widgets', [WidgetController::class, 'index'])->name('widgets.index');

        Route::get('pages', [PageController::class, 'index'])->name('pages.index');
        Route::post('pages', [PageController::class, 'store'])->name('pages.store');
        Route::post('pages/import', [PageController::class, 'import'])->name('pages.import');
        Route::get('pages/{page}', [PageController::class, 'show'])->name('pages.show');
        Route::patch('pages/{page}', [PageController::class, 'update'])->name('pages.update');
        Route::delete('pages/{page}', [PageController::class, 'destroy'])->name('pages.destroy');
        Route::put('pages/{page}/tree', [PageController::class, 'saveTree'])->name('pages.tree');
        Route::patch('pages/{page}/tree', [PageController::class, 'patchTree'])->name('pages.tree.patch');
        Route::get('pages/{page}/anchors', [PageController::class, 'anchors'])->name('pages.anchors');
        Route::post('pages/{page}/publish', [PageController::class, 'publish'])->name('pages.publish');
        Route::post('pages/{page}/unpublish', [PageController::class, 'unpublish'])->name('pages.unpublish');
        Route::post('pages/{page}/archive', [PageController::class, 'archive'])->name('pages.archive');
        Route::post('pages/{page}/unarchive', [PageController::class, 'unarchive'])->name('pages.unarchive');
        Route::get('pages/{page}/revisions', [PageController::class, 'revisions'])->name('pages.revisions');
        Route::post('pages/{page}/rollback/{revision}', [PageController::class, 'rollback'])->name('pages.rollback');
        Route::post('pages/{page}/restore/{revision}', [PageController::class, 'restore'])->name('pages.restore');
        Route::post('pages/{page}/export', [PageController::class, 'export'])->name('pages.export');
        Route::get('pages/{page}/locales', [LocaleController::class, 'index'])->name('pages.locales.index');
        Route::get('pages/{page}/locales/{locale}', [LocaleController::class, 'show'])->name('pages.locales.show');
        Route::put('pages/{page}/locales/{locale}', [LocaleController::class, 'save'])->name('pages.locales.save');
        Route::delete('pages/{page}/locales/{locale}', [LocaleController::class, 'destroy'])->name('pages.locales.destroy');
        Route::get('pages/{page}/locales/{locale}/translations', [LocaleController::class, 'translations'])->name('pages.locales.translations');
        Route::patch('pages/{page}/locales/{locale}/translations', [LocaleController::class, 'patchTranslations'])->name('pages.locales.translations.patch');
        Route::get('pages/{page}/locales/{locale}/report', [LocaleController::class, 'report'])->name('pages.locales.report');
        Route::post('pages/{page}/locales/{locale}/publish', [LocaleController::class, 'publish'])->name('pages.locales.publish');
        Route::post('pages/{page}/locales/{locale}/unpublish', [LocaleController::class, 'unpublish'])->name('pages.locales.unpublish');
        Route::post('pages/{page}/preview-token', [PageController::class, 'previewToken'])->name('pages.preview-token');
        Route::post('pages/{page}/live', [LiveController::class, 'start'])->name('pages.live.start');
        Route::delete('pages/{page}/live', [LiveController::class, 'end'])->name('pages.live.end');
        Route::post('pages/{page}/live/say', [LiveController::class, 'say'])->name('pages.live.say');

        Route::get('templates', [TemplateController::class, 'index'])->name('templates.index');
        Route::post('templates', [TemplateController::class, 'store'])->name('templates.store');
        Route::get('templates/{template}', [TemplateController::class, 'show'])->name('templates.show');
        Route::patch('templates/{template}', [TemplateController::class, 'update'])->name('templates.update');
        Route::delete('templates/{template}', [TemplateController::class, 'destroy'])->name('templates.destroy');
        Route::post('templates/{template}/default', [TemplateController::class, 'setDefault'])->name('templates.default');

        Route::get('menus', [MenuController::class, 'index'])->name('menus.index');
        Route::post('menus', [MenuController::class, 'store'])->name('menus.store');
        Route::get('menus/{menu}', [MenuController::class, 'show'])->name('menus.show');
        Route::patch('menus/{menu}', [MenuController::class, 'update'])->name('menus.update');
        Route::delete('menus/{menu}', [MenuController::class, 'destroy'])->name('menus.destroy');
        Route::post('menus/{menu}/items', [MenuController::class, 'storeItem'])->name('menus.items.store');
        Route::put('menus/{menu}/items/order', [MenuController::class, 'reorderItems'])->name('menus.items.order');
        Route::patch('menus/{menu}/items/{item}', [MenuController::class, 'updateItem'])->name('menus.items.update');
        Route::delete('menus/{menu}/items/{item}', [MenuController::class, 'destroyItem'])->name('menus.items.destroy');

        Route::get('media', [MediaController::class, 'index'])->name('media.index');
        Route::post('media', [MediaController::class, 'store'])->name('media.store');
        Route::post('media/upload', [MediaController::class, 'upload'])->name('media.upload');
        Route::post('media/scene-svg', [MediaController::class, 'sceneSvg'])->name('media.scene-svg');
        Route::post('media/{media}/replace', [MediaController::class, 'replace'])->name('media.replace');
        Route::get('media/{media}', [MediaController::class, 'show'])->name('media.show');
        Route::patch('media/{media}', [MediaController::class, 'update'])->name('media.update');
        Route::delete('media/{media}', [MediaController::class, 'destroy'])->name('media.destroy');
    });
});

// Optional page route of the view flow, e.g. LPB_PAGES_ROUTE=/{slug}, or
// /{locale}/{slug} to look the slug up in a language (ADR 22)
if ($pages = config('laravel-page-builder.routes.pages')) {
    // Crawl files and markdown versions (ADR 23), off by default
    if (config('laravel-page-builder.discovery.routes', false)) {
        Route::middleware(config('laravel-page-builder.routes.pages_middleware', ['web']))->group(function () use ($pages) {
            Route::get('robots.txt', [DiscoveryController::class, 'robots'])->name('lpb.robots');
            Route::get('sitemap.xml', [DiscoveryController::class, 'sitemap'])->name('lpb.sitemap');
            Route::get('llms.txt', [DiscoveryController::class, 'llms'])->name('lpb.llms');
            Route::get('llms-full.txt', [DiscoveryController::class, 'llmsFull'])->name('lpb.llms-full');
            Route::get(rtrim($pages, '/') . '.md', [DiscoveryController::class, 'markdown'])
                ->where('slug', '[a-z0-9]+(?:-[a-z0-9]+)*')
                ->where('locale', '[A-Za-z]{2,3}(?:[-_][A-Za-z0-9]{1,8})*')
                ->name('lpb.page.markdown');
        });
    }

    Route::get($pages, PageViewController::class)
        ->middleware(config('laravel-page-builder.routes.pages_middleware', ['web']))
        ->where('slug', '[a-z0-9]+(?:-[a-z0-9]+)*')
        ->where('locale', '[A-Za-z]{2,3}(?:[-_][A-Za-z0-9]{1,8})*')
        ->name('lpb.page');
}
