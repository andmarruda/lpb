{{--
    An imported scene drawing shown as a scene (ADR 24), for a headless
    browser to photograph. Loads the same frontend assets as lpb::shell
    (laravel-page-builder.shell.assets). With outline, each layer is
    outlined and numbered, and the legend below names it.
--}}
<!DOCTYPE html>
<html lang="{{ $lpb['locale'] ?? str_replace('_', '-', app()->getLocale()) }}" dir="{{ $lpb['dir'] ?? 'ltr' }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <x-lpb::head :page="$lpb" :preview="true" />
    @if (file_exists(public_path('hot')) || file_exists(public_path('build/manifest.json')))
        @vite(config('laravel-page-builder.shell.assets', ['resources/js/app.js']))
    @endif
    <style>
        body { margin: 0; }
        .lpb-scene-preview__legend { margin: 0; padding: 12px 16px; font: 14px/1.5 system-ui, sans-serif; color: #111827; background: #fff; columns: 2; }
        .lpb-scene-preview__legend li { break-inside: avoid; }
        @if ($outline)
        #lpb-app { counter-reset: lpb-layer; }
        #lpb-app .lpb-scene__layer { outline: 2px dashed rgb(220 38 38 / .85); outline-offset: -2px; counter-increment: lpb-layer; }
        #lpb-app .lpb-scene__layer::before { content: counter(lpb-layer); position: absolute; top: 0; left: 0; z-index: 1000; padding: 1px 6px; font: 700 12px/1.4 system-ui, sans-serif; color: #fff; background: rgb(220 38 38); }
        @endif
    </style>
</head>
<body>
    @lpbBody
    @if ($outline)
        <ol class="lpb-scene-preview__legend">
            @foreach ($layers as $layer)
                <li>{{ $layer['name'] }}@if ($layer['title'] !== '') — {{ $layer['title'] }}@endif</li>
            @endforeach
        </ol>
    @endif
</body>
</html>
