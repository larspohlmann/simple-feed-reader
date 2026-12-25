<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Controller\Attribute\ListCacheEffect;
use App\Dto\Export\EpubExportRequest;
use App\Entity\EpubExport;
use App\Entity\User;
use App\Http\EpubExportJson;
use App\Http\Factory\EpubFileResponseFactory;
use App\Http\FullReplacePayload;
use App\Repository\EpubExportArticleRepository;
use App\Repository\EpubExportRepository;
use App\Service\Library\EpubExport\EpubExportFiles;
use App\Service\Library\EpubExport\EpubExportQueue;
use App\Service\Library\ListCache\Model\ListCacheWriteEffect;
use App\Service\Library\SavedListExport\SavedListScopeResolver;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

#[Route('/api/exports/epub')]
final readonly class EpubExportController
{
    public function __construct(
        private EpubExportRepository $exports,
        private EpubExportArticleRepository $articles,
        private EpubExportQueue $queue,
        private EpubExportFiles $files,
        private SavedListScopeResolver $scopeResolver,
        private EpubFileResponseFactory $epubFileResponseFactory,
    ) {
    }

    #[ListCacheEffect(ListCacheWriteEffect::None)]
    #[Route('', name: 'api_exports_epub_create', methods: ['POST'])]
    public function create(
        #[CurrentUser] User $user,
        #[MapRequestPayload(serializationContext: FullReplacePayload::CONTEXT)] EpubExportRequest $request,
    ): JsonResponse {
        $scope = $this->scopeResolver->requireScope($user->requireId(), $request->view, $request->label, null);
        $export = $this->queue->queue($user, $scope, $request->toLimits());

        return new JsonResponse(['export' => EpubExportJson::one($export, [])], Response::HTTP_CREATED);
    }

    #[Route('', name: 'api_exports_epub_list', methods: ['GET'])]
    public function list(#[CurrentUser] User $user): JsonResponse
    {
        $exports = $this->exports->findAllForUser($user->requireId());
        $exportIds = array_map(static fn (EpubExport $export): int => $export->requireId(), $exports);

        return new JsonResponse(EpubExportJson::list($exports, $this->articles->countPreparedByExport($exportIds)));
    }

    #[Route('/{id}/file', name: 'api_exports_epub_file', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function file(int $id, #[CurrentUser] User $user): BinaryFileResponse
    {
        $export = $this->exports->requireOneForUser($user->requireId(), $id);

        return $this->epubFileResponseFactory->download($this->files->requireBook($export), $export->getFilename());
    }

    #[ListCacheEffect(ListCacheWriteEffect::None)]
    #[Route('/{id}/retry', name: 'api_exports_epub_retry', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function retry(int $id, #[CurrentUser] User $user): JsonResponse
    {
        $export = $this->exports->requireOneForUser($user->requireId(), $id);
        $this->queue->retry($export);
        $preparedCounts = $this->articles->countPreparedByExport([$export->requireId()]);

        return new JsonResponse(['export' => EpubExportJson::one($export, $preparedCounts)]);
    }

    #[ListCacheEffect(ListCacheWriteEffect::None)]
    #[Route('/{id}', name: 'api_exports_epub_delete', methods: ['DELETE'], requirements: ['id' => '\d+'])]
    public function delete(int $id, #[CurrentUser] User $user): JsonResponse
    {
        $this->queue->delete($this->exports->requireOneForUser($user->requireId(), $id));

        return new JsonResponse(null, Response::HTTP_NO_CONTENT);
    }
}
