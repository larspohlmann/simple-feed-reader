<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Controller\Attribute\ListCacheEffect;
use App\Dto\Admin\InstanceSettingsRequest;
use App\Http\Admin\InstanceSettingsJson;
use App\Http\FullReplacePayload;
use App\Service\Library\ListCache\Model\ListCacheWriteEffect;
use App\Service\Operations\Settings\InstanceSettings;
use App\Service\Operations\Settings\RelyingPartyChangeGuard;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/api/admin/settings')]
final readonly class AdminSettingsController
{
    public function __construct(
        private InstanceSettings $settings,
        private RelyingPartyChangeGuard $relyingPartyChangeGuard,
        private InstanceSettingsJson $settingsJson,
    ) {
    }

    #[Route('', name: 'api_admin_settings_get', methods: ['GET'])]
    public function get(): JsonResponse
    {
        return new JsonResponse($this->settingsJson->current());
    }

    #[ListCacheEffect(ListCacheWriteEffect::None)]
    #[Route('', name: 'api_admin_settings_update', methods: ['PUT'])]
    public function update(
        #[MapRequestPayload(serializationContext: FullReplacePayload::CONTEXT)] InstanceSettingsRequest $request,
    ): JsonResponse {
        $this->relyingPartyChangeGuard->guardAndInvalidatePasskeysIfChanged($request->toRelyingPartyIdChoice());
        $this->settings->update($request->toUpdate());

        return new JsonResponse($this->settingsJson->current());
    }
}
