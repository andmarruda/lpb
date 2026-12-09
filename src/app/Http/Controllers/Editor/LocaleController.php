<?php
namespace Andmarruda\Lpb\Http\Controllers\Editor;

use Andmarruda\Lpb\Http\Controllers\Controller;
use Andmarruda\Lpb\Locales\PageLocales;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Editor API for the language versions of a page (ADR 22): their fields,
 * translations, report and publication. The page's own language is edited
 * through the page and its tree.
 */
class LocaleController extends Controller
{
    public function __construct(private PageLocales $locales)
    {
    }

    public function index(string $page): JsonResponse
    {
        $this->authorizeEdit();
        return new JsonResponse(['data' => $this->locales->all($page)]);
    }

    public function show(string $page, string $locale): JsonResponse
    {
        $this->authorizeEdit();
        $found = $this->locales->find($page, $locale);
        return $found === null ? $this->notFound("The page has no '{$locale}' version.") : new JsonResponse($found);
    }

    /**
     * Create the language version or update its slug, title, SEO and
     * missing-translation policy; 201 when created.
     */
    public function save(Request $request, string $page, string $locale): JsonResponse
    {
        $this->authorizeEdit();
        $data = $request->validate([
            'slug' => ['sometimes', 'string', 'max:255'],
            'title' => ['sometimes', 'nullable', 'string', 'max:255'],
            'seo' => ['sometimes', 'nullable', 'array'],
            'missing_policy' => ['sometimes', Rule::in(PageLocales::POLICIES)],
        ]);

        $created = $this->locales->find($page, $locale) === null;
        return new JsonResponse($this->locales->save($page, $locale, $data), $created ? 201 : 200);
    }

    public function destroy(Request $request, string $page, string $locale): JsonResponse
    {
        $this->authorizeEdit();
        return $this->locales->delete($page, $locale, $this->actor($request))
            ? new JsonResponse(null, 204)
            : $this->notFound("The page has no '{$locale}' version.");
    }

    public function translations(string $page, string $locale): JsonResponse
    {
        $this->authorizeEdit();
        return new JsonResponse($this->locales->translations($page, $locale));
    }

    /**
     * Set and remove translations against translations_version; 409 with
     * current_version on a conflict, 422 with the paths of refused keys.
     */
    public function patchTranslations(Request $request, string $page, string $locale): JsonResponse
    {
        $this->authorizeEdit();
        $data = $request->validate([
            'expected_version' => ['required', 'integer', 'min:0'],
            'set' => ['sometimes', 'array'],
            'unset' => ['sometimes', 'array'],
            'unset.*' => ['string'],
        ]);

        return new JsonResponse($this->locales->patchTranslations(
            $page,
            $locale,
            (int) $data['expected_version'],
            (array) $request->input('set', []),
            $data['unset'] ?? [],
        ));
    }

    public function report(string $page, string $locale): JsonResponse
    {
        $this->authorizeEdit();
        return new JsonResponse($this->locales->report($page, $locale));
    }

    public function publish(Request $request, string $page, string $locale): JsonResponse
    {
        $this->authorizePublish();
        $revision = $this->locales->publish($page, $locale, $this->actor($request));
        return new JsonResponse($this->locales->find($page, $locale) + ['revision_id' => (string) $revision['id']]);
    }

    public function unpublish(Request $request, string $page, string $locale): JsonResponse
    {
        $this->authorizePublish();
        $this->locales->unpublish($page, $locale, $this->actor($request));
        return new JsonResponse($this->locales->find($page, $locale));
    }
}
