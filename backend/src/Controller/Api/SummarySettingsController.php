<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Controller\Attribute\ListCacheEffect;
use App\Dto\Summary\SaveSummarySettingsRequest;
use App\Entity\User;
use App\Http\SummarySettingsJson;
use App\Service\Curation\Summary\SummarySettingsEditor;
use App\Service\Curation\Summary\SummarySettingsProvider;
use App\Service\Library\ListCache\Model\ListCacheWriteEffect;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/** The article-summary settings: the on/off switch and which connection writes summaries. */
#[Route('/api/me/ai/summaries')]
final readonly class SummarySettingsController
{
    public function __construct(
        private SummarySettingsProvider $settings,
        private SummarySettingsEditor $editor,
    ) {
    }

    #[Route('', name: 'api_me_ai_summaries_show', methods: ['GET'])]
    public function show(#[CurrentUser] User $user): JsonResponse
    {
        return new JsonResponse(SummarySettingsJson::state($this->settings->forUser($user)));
    }

    #[ListCacheEffect(ListCacheWriteEffect::None)]
    #[Route('', name: 'api_me_ai_summaries_save', methods: ['PUT'])]
    public function save(
        #[CurrentUser] User $user,
        #[MapRequestPayload] SaveSummarySettingsRequest $request,
    ): JsonResponse {
        $this->editor->save($user, $request->toChange());

        return new JsonResponse(SummarySettingsJson::state($this->settings->forUser($user)));
    }
}
