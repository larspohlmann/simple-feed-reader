<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Entity\User;
use App\Http\ForYouCountJson;
use App\Repository\RecommendationItemRepository;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

#[Route('/api/recommendations/count')]
final readonly class ForYouCountController
{
    public function __construct(private RecommendationItemRepository $recommendationItems)
    {
    }

    #[Route('', name: 'api_recommendations_count', methods: ['GET'])]
    public function count(#[CurrentUser] User $user): JsonResponse
    {
        return new JsonResponse(ForYouCountJson::from($this->recommendationItems->countForYou($user->requireId())));
    }
}
