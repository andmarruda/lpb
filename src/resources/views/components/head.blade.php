{{--
    Server-rendered <head> metadata of a page payload (ADR 23): title,
    description, canonical, robots, hreflang links to the page's published
    languages (ADR 22), Open Graph and Twitter cards, the share image, the
    schema.org graph, the markdown version and the page's metatags.
    Values the editor or the host set in seo win over derived ones.

    Usage: <x-lpb::head :page="$lpb" /> (add :preview="true" for a draft preview)
--}}
@props(['page', 'preview' => false])
@php
    $head = app(\Andmarruda\Lpb\Discovery\Discovery::class)->head($page, (bool) $preview);
@endphp
<title>{{ $head['title'] }}</title>
@if ($head['description'])
<meta name="description" content="{{ $head['description'] }}">
@endif
@if ($head['robots'])
<meta name="robots" content="{{ $head['robots'] }}">
@endif
<link rel="canonical" href="{{ $head['canonical'] }}">
@foreach ($head['alternates'] as $alternate)
<link rel="alternate" hreflang="{{ $alternate['locale'] }}" href="{{ $alternate['url'] }}">
@endforeach
@if ($head['markdown'])
<link rel="alternate" type="text/markdown" href="{{ $head['markdown'] }}">
@endif
<meta property="og:type" content="website">
<meta property="og:url" content="{{ $head['canonical'] }}">
@if ($head['site_name'])
<meta property="og:site_name" content="{{ $head['site_name'] }}">
@endif
@if ($head['locale'])
<meta property="og:locale" content="{{ str_replace('-', '_', $head['locale']) }}">
@endif
<meta property="og:title" content="{{ $head['og_title'] }}">
@if ($head['og_description'])
<meta property="og:description" content="{{ $head['og_description'] }}">
@endif
@if ($head['image'])
<meta property="og:image" content="{{ $head['image']['url'] }}">
@if ($head['image']['width'])
<meta property="og:image:width" content="{{ $head['image']['width'] }}">
<meta property="og:image:height" content="{{ $head['image']['height'] }}">
@endif
@if ($head['image']['alt'])
<meta property="og:image:alt" content="{{ $head['image']['alt'] }}">
@endif
<meta name="twitter:card" content="summary_large_image">
<meta name="twitter:image" content="{{ $head['image']['url'] }}">
@else
<meta name="twitter:card" content="summary">
@endif
<meta name="twitter:title" content="{{ $head['og_title'] }}">
@if ($head['og_description'])
<meta name="twitter:description" content="{{ $head['og_description'] }}">
@endif
{!! $head['json_ld'] !!}
@foreach ($page['page']['metatags'] ?? [] as $tag)
@if (isset($tag['property']))
<meta property="{{ $tag['property'] }}" content="{{ $tag['content'] }}">
@else
<meta name="{{ $tag['name'] }}" content="{{ $tag['content'] }}">
@endif
@endforeach
