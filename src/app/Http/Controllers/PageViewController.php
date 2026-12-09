<?php
namespace Andmarruda\Lpb\Http\Controllers;

use Andmarruda\Lpb\Lpb;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The optional page route of the view flow (laravel-page-builder.routes.pages).
 * A {locale} parameter in the route (e.g. '/{locale}/{slug}') looks the slug
 * up in that language (ADR 22).
 */
class PageViewController extends Controller
{
    public function __invoke(Request $request, Lpb $lpb): Response
    {
        $locale = $request->route('locale');
        return $lpb->view((string) $request->route('slug'), is_string($locale) ? $locale : null);
    }
}
