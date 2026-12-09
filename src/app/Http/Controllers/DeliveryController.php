<?php
namespace Andmarruda\Lpb\Http\Controllers;

use Andmarruda\Lpb\Contracts\MenuRepositoryInterface;
use Andmarruda\Lpb\Delivery\PageDeliveryService;
use Andmarruda\Lpb\Tree\MenuTree;
use Andmarruda\Lpb\ValueObjects\CacheKey;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Public delivery API: published pages, menus and signed previews.
 */
class DeliveryController extends Controller
{
    public function __construct(private PageDeliveryService $delivery)
    {
    }

    /**
     * The published payload of a page, in the language of ?locale= when
     * given (ADR 22); 304 when the client has it already.
     */
    public function page(Request $request, string $slug): Response
    {
        $locale = $request->query('locale');
        $payload = $this->delivery->published($slug, is_string($locale) && $locale !== '' ? $locale : CacheKey::DEFAULT);
        if ($payload === null) {
            return $this->notFound("Page '{$slug}' is not published.");
        }

        $response = new JsonResponse($payload);
        $response->setEtag(sha1($payload['revision_id'] . ':' . $payload['design_version'] . ':' . json_encode($payload['alternates'] ?? [])));
        $response->isNotModified($request);
        return $response;
    }

    public function menu(MenuRepositoryInterface $menus, string $location): JsonResponse
    {
        $menu = $menus->findByLocation($location);
        $menu = $menu ? $menus->withItems($menu['id']) : null;
        if ($menu === null) {
            return $this->notFound("No menu at '{$location}'.");
        }

        return new JsonResponse([
            'id' => $menu['id'],
            'name' => $menu['name'],
            'slug' => $menu['slug'],
            'location' => $menu['location'],
            'items' => MenuTree::nest($menu['items'] ?? []),
        ]);
    }

    /**
     * The working tree of a page, in one of its languages when the token
     * names one (ADR 22); reached through a signed, expiring URL.
     */
    public function preview(Encrypter $encrypter, string $token): JsonResponse
    {
        try {
            $subject = $encrypter->decryptString($token);
        } catch (DecryptException) {
            return $this->notFound('Invalid preview token.');
        }

        // "{pageId}" or "{pageId}|{locale}"
        [$pageId, $locale] = array_pad(explode('|', $subject, 2), 2, null);
        $payload = $this->delivery->preview($pageId, $locale);
        if ($payload === null) {
            return $this->notFound('Page not found.');
        }

        return (new JsonResponse($payload))->header('Cache-Control', 'no-store, private');
    }
}
