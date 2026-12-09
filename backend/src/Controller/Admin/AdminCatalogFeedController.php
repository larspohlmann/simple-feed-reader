<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Controller\Attribute\ListCacheEffect;
use App\Dto\Admin\CatalogFeedRequest;
use App\Dto\Admin\ReorderRequest;
use App\Http\AdminCatalogJson;
use App\Repository\CatalogFeedRepository;
use App\Service\Library\ListCache\Model\ListCacheWriteEffect;
use App\Service\Sourcing\Catalog\CatalogFeedEditor;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/api/admin/catalog/feeds')]
final readonly class AdminCatalogFeedController
{
    public function __construct(
        private CatalogFeedRepository $feeds,
        private CatalogFeedEditor $editor,
    ) {
    }

    #[ListCacheEffect(ListCacheWriteEffect::None)]
    #[Route('', name: 'api_admin_catalog_feed_create', methods: ['POST'])]
    public function create(#[MapRequestPayload] CatalogFeedRequest $request): JsonResponse
    {
        return new JsonResponse(
            ['feed' => AdminCatalogJson::feed($this->editor->create($request->toDetails()))],
            Response::HTTP_CREATED,
        );
    }

    #[ListCacheEffect(ListCacheWriteEffect::None)]
    #[Route('/reorder', name: 'api_admin_catalog_feed_reorder', methods: ['PATCH'])]
    public function reorder(#[MapRequestPayload] ReorderRequest $request): JsonResponse
    {
        $this->editor->reorder($request->ids);

        return new JsonResponse(null, Response::HTTP_NO_CONTENT);
    }

    #[ListCacheEffect(ListCacheWriteEffect::None)]
    #[Route('/{id}', name: 'api_admin_catalog_feed_update', methods: ['PATCH'], requirements: ['id' => '\d+'])]
    public function update(int $id, #[MapRequestPayload] CatalogFeedRequest $request): JsonResponse
    {
        $feed = $this->feeds->getById($id);
        $this->editor->update($feed, $request->toDetails());

        return new JsonResponse(['feed' => AdminCatalogJson::feed($feed)]);
    }

    #[ListCacheEffect(ListCacheWriteEffect::None)]
    #[Route('/{id}', name: 'api_admin_catalog_feed_delete', methods: ['DELETE'], requirements: ['id' => '\d+'])]
    public function delete(int $id): JsonResponse
    {
        $this->editor->delete($this->feeds->getById($id));

        return new JsonResponse(null, Response::HTTP_NO_CONTENT);
    }
}
