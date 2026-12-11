<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Entity\User;
use App\Http\ProxiedImageResponse;
use App\Service\Foundation\RateLimit\RateLimitGuard;
use App\Service\Outbound\Image\ImageProxy\ImageProxyInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

final readonly class ImageProxyController
{
    public function __construct(
        private ImageProxyInterface $imageProxy,
        private RateLimitGuard $rateLimitGuard,
        #[Target]
        private RateLimiterFactoryInterface $imageProxyLimiter,
        #[Target]
        private RateLimiterFactoryInterface $offlineImageProxyLimiter,
    ) {
    }

    #[Route('/api/image-proxy', name: 'api_image_proxy', methods: ['GET'])]
    public function image(
        #[MapQueryParameter] string $url,
        #[CurrentUser] User $user,
        #[MapQueryParameter(
            filter: \FILTER_VALIDATE_REGEXP,
            options: ['regexp' => '/^offline$/'],
            validationFailedStatusCode: Response::HTTP_BAD_REQUEST,
        )]
        ?string $for = null,
    ): Response {
        $this->rateLimitGuard->enforceForUser(
            $for === null ? $this->imageProxyLimiter : $this->offlineImageProxyLimiter,
            $user,
        );

        return ProxiedImageResponse::from($this->imageProxy->fetch($url));
    }
}
