<?php
namespace Andmarruda\Lpb\Http\Controllers;

use Andmarruda\Lpb\Contracts\MediaRepositoryInterface;
use Andmarruda\Lpb\Delivery\PageDeliveryService;
use Andmarruda\Lpb\Exceptions\InvalidValueException;
use Andmarruda\Lpb\Media\MediaStorage;
use Andmarruda\Lpb\Media\SceneSvg;
use Andmarruda\Lpb\Support\Ulid;
use Andmarruda\Lpb\Widgets\WidgetRegistry;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * An imported scene drawing shown the way a scene would show it (ADR 24):
 * its suggested config, with every part where the import placed it. With
 * ?outline=1 each layer is outlined and numbered, and a legend names them.
 * Reached through a signed, expiring URL (MediaStorage::scenePreviewUrl);
 * a headless browser in the host takes the picture when <html> has
 * data-lpb-ready.
 */
class ScenePreviewController extends Controller
{
    public function __invoke(Request $request, MediaRepositoryInterface $media, MediaStorage $storage, PageDeliveryService $delivery, WidgetRegistry $widgets, string $id): Response
    {
        $record = $media->find($id);
        if ($record === null || !$storage->isSceneSvg($record)) {
            abort(404);
        }
        $svg = $storage->contents($record);
        if ($svg === null) {
            abort(404);
        }
        try {
            $import = SceneSvg::import($svg);
        } catch (InvalidValueException) {
            abort(404);
        }

        $config = SceneSvg::scene($import, $record['id']) + [
            'label' => (string) ($record['filename'] ?? 'Scene'),
            'trigger' => 'enter',
            'static_at' => 1,
        ];

        $payload = $delivery->draft([
            'page' => ['id' => 'scene-preview-' . $record['id'], 'slug' => 'scene-preview', 'title' => (string) ($record['filename'] ?? 'Scene'), 'seo' => ['robots' => 'noindex, nofollow'], 'metatags' => []],
            'template' => null,
            'blocks' => [[
                'id' => Ulid::generate(),
                'type' => 'flex',
                'styles' => [],
                'widgets' => [[
                    'id' => Ulid::generate(),
                    'widget' => 'scene',
                    'schema_version' => $widgets->get('scene')?->version ?? 1,
                    'config' => $config,
                    'styles' => [],
                ]],
                'children' => [],
            ]],
        ]);

        return response()->view(config('laravel-page-builder.scene_preview.view', 'lpb::scene-preview'), [
            'lpb' => $payload,
            'outline' => $request->boolean('outline'),
            'layers' => array_map(fn (array $layer, int $i) => ['number' => $i + 1, 'name' => implode(', ', $layer['parts']), 'title' => $layer['alt']], $import['layers'], array_keys($import['layers'])),
        ])->header('X-Robots-Tag', 'noindex, nofollow');
    }
}
