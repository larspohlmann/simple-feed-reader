<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Controller\Attribute\ListCacheEffect;
use App\Dto\Admin\ProxySettingsRequest;
use App\Http\Admin\ProxySettingsJson;
use App\Http\Admin\ProxyTestResultJson;
use App\Http\FullReplacePayload;
use App\Service\Library\ListCache\Model\ListCacheWriteEffect;
use App\Service\Outbound\Proxy\ProxyConnectionTester;
use App\Service\Outbound\Proxy\ProxySettings;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/api/admin/proxy')]
final readonly class AdminProxyController
{
    public function __construct(private ProxySettings $settings)
    {
    }

    #[Route('', name: 'api_admin_proxy_get', methods: ['GET'])]
    public function get(): JsonResponse
    {
        return new JsonResponse(ProxySettingsJson::from($this->settings->current()));
    }

    #[ListCacheEffect(ListCacheWriteEffect::None)]
    #[Route('', name: 'api_admin_proxy_update', methods: ['PUT'])]
    public function update(
        #[MapRequestPayload(serializationContext: FullReplacePayload::CONTEXT)] ProxySettingsRequest $request,
    ): JsonResponse {
        $this->settings->update($request->toUpdate());

        return new JsonResponse(ProxySettingsJson::from($this->settings->current()));
    }

    #[ListCacheEffect(ListCacheWriteEffect::None)]
    #[Route('/test', name: 'api_admin_proxy_test', methods: ['POST'])]
    public function test(ProxyConnectionTester $tester): JsonResponse
    {
        return new JsonResponse(ProxyTestResultJson::from($tester->test()));
    }
}
