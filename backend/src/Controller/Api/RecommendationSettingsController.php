<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Controller\Attribute\ListCacheEffect;
use App\Dto\Recommendation\SaveRecommendationSettingsRequest;
use App\Entity\User;
use App\Http\RecommendationSettingsJson;
use App\Service\Curation\Recommendation\Settings\RecommendationSettingsStateReader;
use App\Service\Curation\Recommendation\Settings\RecommendationSettingsWriter;
use App\Service\Library\ListCache\Model\ListCacheWriteEffect;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

#[Route('/api/me/ai/recommendations')]
final readonly class RecommendationSettingsController
{
    public function __construct(
        private RecommendationSettingsStateReader $stateReader,
        private RecommendationSettingsWriter $writer,
    ) {
    }

    #[Route('', name: 'api_me_ai_recommendations_show', methods: ['GET'])]
    public function show(#[CurrentUser] User $user): JsonResponse
    {
        return new JsonResponse(RecommendationSettingsJson::state($this->stateReader->readState($user)));
    }

    #[ListCacheEffect(ListCacheWriteEffect::None)]
    #[Route('', name: 'api_me_ai_recommendations_save', methods: ['PUT'])]
    public function save(
        #[CurrentUser] User $user,
        #[MapRequestPayload] SaveRecommendationSettingsRequest $request,
    ): JsonResponse {
        $this->writer->save($user, $request->values());

        return new JsonResponse(RecommendationSettingsJson::state($this->stateReader->readState($user)));
    }
}
