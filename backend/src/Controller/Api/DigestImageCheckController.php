<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Controller\Attribute\ListCacheEffect;
use App\Dto\Me\CheckDigestImageAddressRequest;
use App\Entity\User;
use App\Http\FullReplacePayload;
use App\Service\Foundation\RateLimit\RateLimitGuard;
use App\Service\Library\ListCache\Model\ListCacheWriteEffect;
use App\Service\Outbound\Mail\Digest\DigestImageAddressCheck;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

final readonly class DigestImageCheckController
{
    public function __construct(
        private DigestImageAddressCheck $addressCheck,
        private RateLimitGuard $rateLimitGuard,
        #[Target]
        private RateLimiterFactoryInterface $digestImageCheckLimiter,
    ) {
    }

    #[ListCacheEffect(ListCacheWriteEffect::None)]
    #[Route('/api/me/digest/image-check', name: 'api_me_digest_image_check', methods: ['POST'])]
    public function checkImageAddress(
        #[CurrentUser] User $user,
        #[MapRequestPayload(serializationContext: FullReplacePayload::CONTEXT)] CheckDigestImageAddressRequest $request,
    ): JsonResponse {
        $this->rateLimitGuard->enforceForUser($this->digestImageCheckLimiter, $user);
        $verdict = $this->addressCheck->checkAddress($request->toImageBaseUrl());

        return new JsonResponse(['result' => $verdict->value]);
    }
}
