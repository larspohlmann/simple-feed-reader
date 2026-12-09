<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Controller\Attribute\ListCacheEffect;
use App\Dto\Admin\MailSettingsRequest;
use App\Http\Admin\MailSettingsJson;
use App\Http\Admin\MailTestResultJson;
use App\Http\FullReplacePayload;
use App\Http\MailDeliveryHealthJson;
use App\Service\Library\ListCache\Model\ListCacheWriteEffect;
use App\Service\Outbound\Mail\MailFailureRecorder\MailDeliveryHealth;
use App\Service\Outbound\Mail\Settings\MailConnectionTester;
use App\Service\Outbound\Mail\Settings\MailSettings;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/api/admin/mail')]
final readonly class AdminMailController
{
    public function __construct(private MailSettings $settings)
    {
    }

    #[Route('', name: 'api_admin_mail_get', methods: ['GET'])]
    public function get(): JsonResponse
    {
        return new JsonResponse(MailSettingsJson::from($this->settings->overview()));
    }

    #[ListCacheEffect(ListCacheWriteEffect::None)]
    #[Route('', name: 'api_admin_mail_update', methods: ['PUT'])]
    public function update(
        #[MapRequestPayload(serializationContext: FullReplacePayload::CONTEXT)] MailSettingsRequest $request,
    ): JsonResponse {
        $this->settings->update($request->toUpdate());

        return new JsonResponse(MailSettingsJson::from($this->settings->overview()));
    }

    #[ListCacheEffect(ListCacheWriteEffect::None)]
    #[Route('/test', name: 'api_admin_mail_test', methods: ['POST'])]
    public function test(MailConnectionTester $tester): JsonResponse
    {
        return new JsonResponse(MailTestResultJson::from($tester->test()));
    }

    #[ListCacheEffect(ListCacheWriteEffect::None)]
    #[Route('/reset', name: 'api_admin_mail_reset', methods: ['POST'])]
    public function reset(): JsonResponse
    {
        $this->settings->resetToEnvironment();

        return new JsonResponse(MailSettingsJson::from($this->settings->overview()));
    }

    #[Route('/errors', name: 'api_admin_mail_errors', methods: ['GET'])]
    public function errors(MailDeliveryHealth $health): JsonResponse
    {
        return new JsonResponse(MailDeliveryHealthJson::view($health->recentFailures()));
    }
}
