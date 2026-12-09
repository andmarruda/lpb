<?php
namespace Andmarruda\Lpb\Http\Controllers\Editor;

use Andmarruda\Lpb\Contracts\PageRepositoryInterface;
use Andmarruda\Lpb\Contracts\PageTreeRepositoryInterface;
use Andmarruda\Lpb\Contracts\PublishingServiceInterface;
use Andmarruda\Lpb\Contracts\TemplateRepositoryInterface;
use Andmarruda\Lpb\Exceptions\TreeValidationException;
use Andmarruda\Lpb\Exceptions\TreeVersionConflictException;
use Andmarruda\Lpb\Http\Controllers\Controller;
use Andmarruda\Lpb\Live\LiveSessions;
use Andmarruda\Lpb\Packages\ExportOptions;
use Andmarruda\Lpb\Packages\ImportOptions;
use Andmarruda\Lpb\Packages\PackageFile;
use Andmarruda\Lpb\Packages\PackageLayout;
use Andmarruda\Lpb\Packages\PackageReader;
use Andmarruda\Lpb\Packages\PagePackages;
use Andmarruda\Lpb\Tree\TreePatch;
use Andmarruda\Lpb\ValueObjects\SEO;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\ValidationException;

/**
 * Editor API for pages: fields, the working tree, publishing and revisions.
 */
class PageController extends Controller
{
    public function __construct(
        private PageRepositoryInterface $pages,
        private PageTreeRepositoryInterface $trees,
        private PublishingServiceInterface $publishing,
    ) {
    }

    public function index(): JsonResponse
    {
        $this->authorizeEdit();

        return new JsonResponse(['data' => array_map(fn (array $page) => $this->summary($page), $this->pages->all())]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorizeEdit();
        $data = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'slug' => ['required', 'string', 'max:255'],
        ]);

        $page = $this->pages->create($data);
        return new JsonResponse($this->detail((string) $page['id']), 201);
    }

    public function show(string $page): JsonResponse
    {
        $this->authorizeEdit();
        return $this->pages->find($page) ? new JsonResponse($this->detail($page)) : $this->notFound('Page not found.');
    }

    /**
     * Title, slug, SEO, metatags (set by name) and template.
     */
    public function update(Request $request, TemplateRepositoryInterface $templates, string $page): JsonResponse
    {
        $this->authorizeEdit();
        if (!$this->pages->find($page)) {
            return $this->notFound('Page not found.');
        }

        $data = $request->validate([
            'title' => ['sometimes', 'string', 'max:255'],
            'slug' => ['sometimes', 'string', 'max:255'],
            'seo' => ['sometimes', 'nullable', 'array'],
            'metatags' => ['sometimes', 'array'],
            'metatags.*.name' => ['required', 'string', 'max:255'],
            'metatags.*.content' => ['required', 'string'],
            'template_id' => ['sometimes', 'nullable', 'string'],
        ]);

        $fields = array_intersect_key($data, array_flip(['title', 'slug']));
        if ($fields !== []) {
            $this->pages->update($page, $fields);
        }
        if (array_key_exists('seo', $data)) {
            $this->pages->setSeo($page, $data['seo'] ? SEO::fromArray($data['seo']) : new SEO());
        }
        foreach ($data['metatags'] ?? [] as $tag) {
            $this->pages->setMetatag($page, $tag['name'], $tag['content']);
        }
        if (array_key_exists('template_id', $data)) {
            $attached = $data['template_id'] === null
                ? $templates->detachFromPage($page)
                : $templates->attachToPage($data['template_id'], $page);
            if (!$attached) {
                throw ValidationException::withMessages(['template_id' => 'The template does not exist or is inactive.']);
            }
        }

        return new JsonResponse($this->detail($page));
    }

    public function destroy(string $page): JsonResponse
    {
        $this->authorizeEdit();
        return $this->pages->delete($page) ? new JsonResponse(null, 204) : $this->notFound('Page not found.');
    }

    /**
     * Replace the working tree; 409 with current_version on a conflict.
     * Optional narration is shown with the change in an open live session.
     */
    public function saveTree(Request $request, LiveSessions $live, string $page): JsonResponse
    {
        $this->authorizeEdit();
        $data = $request->validate([
            'tree' => ['required', 'array'],
            'expected_version' => ['required', 'integer', 'min:0'],
            'narration' => ['nullable', 'string', 'max:280'],
        ]);

        // Shown with this save in an open live session (ADR 16)
        $live->narrate($page, $data['narration'] ?? null);
        try {
            return new JsonResponse($this->trees->saveTree($page, $data['tree'], (int) $data['expected_version']));
        } finally {
            $live->narrate($page, null);
        }
    }

    /**
     * Apply node operations to the working tree (ADR 19) and save the result
     * like a full save. Responds with the new tree_version and the ids of
     * the nodes the operations named; errors name the operation.
     */
    public function patchTree(Request $request, LiveSessions $live, string $page): JsonResponse
    {
        $this->authorizeEdit();
        $max = (int) config('laravel-page-builder.limits.max_patch_ops', 200);
        $data = $request->validate([
            'expected_version' => ['required', 'integer', 'min:0'],
            'ops' => ['required', 'array', "max:{$max}"],
            'ops.*' => ['array'],
            'ops.*.narration' => ['nullable', 'string', 'max:280'],
            'narration' => ['nullable', 'string', 'max:280'],
        ]);
        $expected = (int) $data['expected_version'];

        $tree = $this->trees->getWorkingTree($page);
        if ($tree === null) {
            return $this->notFound('Page not found.');
        }
        // Operations name what the client saw: they are not applied to a newer tree
        if ($tree['tree_version'] !== $expected) {
            throw new TreeVersionConflictException($tree['tree_version'], $expected);
        }

        $patch = TreePatch::apply($tree['blocks'], $request->input('ops'));

        $live->narrate($page, $data['narration'] ?? null);
        $live->annotate($page, $patch['notes']);
        try {
            $saved = $this->trees->saveTree($page, ['blocks' => $patch['blocks']], $expected);
        } catch (TreeValidationException $e) {
            throw new TreeValidationException(array_map(function (array $error) use ($patch) {
                $op = TreePatch::opFor($patch['blocks'], $error['path'], $patch['touched']);
                return $op === null ? $error : $error + ['op' => $op];
            }, $e->errors()));
        } finally {
            $live->narrate($page, null);
            $live->annotate($page, []);
        }

        return new JsonResponse(['tree_version' => $saved['tree_version'], 'changed' => $patch['changed']]);
    }

    public function publish(Request $request, string $page): JsonResponse
    {
        $this->authorizePublish();
        $revision = $this->publishing->publish($page, $this->actor($request));
        return new JsonResponse($this->detail($page) + ['revision_id' => (string) $revision['id']]);
    }

    public function unpublish(Request $request, string $page): JsonResponse
    {
        $this->authorizePublish();
        $this->publishing->unpublish($page, $this->actor($request));
        return new JsonResponse($this->detail($page));
    }

    public function archive(Request $request, string $page): JsonResponse
    {
        $this->authorizePublish();
        $this->publishing->archive($page, $this->actor($request));
        return new JsonResponse($this->detail($page));
    }

    public function unarchive(string $page): JsonResponse
    {
        $this->authorizePublish();
        $this->publishing->unarchive($page);
        return new JsonResponse($this->detail($page));
    }

    public function revisions(string $page): JsonResponse
    {
        $this->authorizeEdit();
        return new JsonResponse(['data' => $this->publishing->revisions($page)]);
    }

    public function rollback(Request $request, string $page, string $revision): JsonResponse
    {
        $this->authorizePublish();
        $this->publishing->rollback($page, $revision, $this->actor($request));
        return new JsonResponse($this->detail($page));
    }

    public function restore(Request $request, string $page, string $revision): JsonResponse
    {
        $this->authorizeEdit();
        $data = $request->validate(['expected_version' => ['required', 'integer', 'min:0']]);

        return new JsonResponse($this->publishing->restoreToDraft($page, $revision, (int) $data['expected_version']));
    }

    /**
     * Download the page as a package (ADR 21): a zip with the working tree,
     * the published revision (unless working_only) and the media they use;
     * with_revisions adds the revision history.
     */
    public function export(Request $request, PagePackages $packages, string $page): Response|JsonResponse
    {
        $this->authorizeEdit();
        $found = $this->pages->find($page);
        if (!$found) {
            return $this->notFound('Page not found.');
        }

        $path = sys_get_temp_dir() . '/lpb-' . $found['slug'] . '-' . bin2hex(random_bytes(6)) . '.zip';
        $file = $packages->export($found, new ExportOptions(
            withRevisions: $request->boolean('with_revisions'),
            workingOnly: $request->boolean('working_only'),
        ), $path);

        return response()->download($file->path, "{$found['slug']}.zip", ['Content-Type' => 'application/zip'])->deleteFileAfterSend();
    }

    /**
     * Import a package (multipart "file") as a new page; optional slug,
     * keep_ids, draft and reuse_media. A package with a published revision
     * also needs lpb.publish, unless it is imported as a draft.
     */
    public function import(Request $request, PagePackages $packages): JsonResponse
    {
        $this->authorizeEdit();
        $data = $request->validate([
            'file' => ['required', 'file', 'max:' . intdiv(PagePackages::maxBytes(), 1024)],
            'slug' => ['nullable', 'string', 'max:255'],
            'keep_ids' => ['sometimes', 'boolean'],
            'draft' => ['sometimes', 'boolean'],
            'reuse_media' => ['sometimes', 'boolean'],
        ]);

        $file = PackageFile::at($request->file('file')->getRealPath());
        $draft = $request->boolean('draft');
        if (!$draft && (new PackageReader($file, PagePackages::maxBytes()))->has(PackageLayout::PUBLISHED)) {
            $this->authorizePublish();
        }

        $page = $packages->import($file, new ImportOptions(
            slug: $data['slug'] ?? null,
            keepIds: $request->boolean('keep_ids'),
            draft: $draft,
            reuseMedia: $request->boolean('reuse_media'),
        ));
        return new JsonResponse($this->detail((string) $page['id']), 201);
    }

    /**
     * A signed, expiring URL of the preview payload.
     */
    public function previewToken(Encrypter $encrypter, string $page): JsonResponse
    {
        $this->authorizeEdit();
        if (!$this->pages->find($page)) {
            return $this->notFound('Page not found.');
        }

        $expires = Carbon::now()->addSeconds((int) config('laravel-page-builder.preview.ttl', 3600));
        $url = URL::temporarySignedRoute('lpb.preview', $expires, ['token' => $encrypter->encryptString($page)]);

        return new JsonResponse(['url' => $url, 'expires_at' => $expires->toIso8601String()]);
    }

    private function summary(array $page): array
    {
        return [
            'id' => (string) $page['id'],
            'title' => $page['title'],
            'slug' => $page['slug'],
            'status' => $page['status'],
            'template_id' => $page['template_id'] ?? null,
            'tree_version' => (int) ($page['tree_version'] ?? 0),
            'published_revision_id' => $page['published_revision_id'] ?? null,
            'has_unpublished_changes' => $this->publishing->hasUnpublishedChanges((string) $page['id']),
            'updated_at' => $page['updated_at'] ?? null,
        ];
    }

    /**
     * Page fields, the working tree and its tree_version.
     */
    private function detail(string $pageId): array
    {
        $tree = $this->trees->getWorkingTree($pageId);
        return $this->summary($this->pages->find($pageId)) + ['tree' => $tree];
    }
}
