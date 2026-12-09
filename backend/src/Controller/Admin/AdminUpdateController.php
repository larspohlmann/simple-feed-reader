<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Controller\Attribute\ListCacheEffect;
use App\Dto\Admin\SelfUpdateRequest;
use App\Entity\User;
use App\Http\Admin\SelfUpdateStatusJson;
use App\Service\Library\ListCache\Model\ListCacheWriteEffect;
use App\Service\Operations\SelfUpdate\SelfUpdater;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

#[Route('/api/admin/update')]
final readonly class AdminUpdateController
{
    public function __construct(private SelfUpdater $updater)
    {
    }

    #[Route('', name: 'api_admin_update_status', methods: ['GET'])]
    public function status(): JsonResponse
    {
        return new JsonResponse(SelfUpdateStatusJson::from($this->updater->status()));
    }

    #[ListCacheEffect(ListCacheWriteEffect::None)]
    #[Route('', name: 'api_admin_update_request', methods: ['POST'])]
    public function request(
        #[CurrentUser] User $admin,
        #[MapRequestPayload] ?SelfUpdateRequest $request = null,
    ): JsonResponse {
        $this->updater->request($admin->getEmail(), $request?->redis);

        return new JsonResponse(SelfUpdateStatusJson::from($this->updater->status()), Response::HTTP_ACCEPTED);
    }

    #[ListCacheEffect(ListCacheWriteEffect::None)]
    #[Route('/configuration', name: 'api_admin_update_configuration', methods: ['POST'])]
    public function configure(
        #[CurrentUser] User $admin,
        #[MapRequestPayload] SelfUpdateRequest $request,
    ): JsonResponse {
        $this->updater->requestConfiguration(
            $admin->getEmail(),
            $request->redis ?? throw new UnprocessableEntityHttpException('A Redis decision is required.'),
        );

        return new JsonResponse(SelfUpdateStatusJson::from($this->updater->status()), Response::HTTP_ACCEPTED);
    }
}
