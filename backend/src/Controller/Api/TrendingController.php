<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Controller\Attribute\ListCacheEffect;
use App\Dto\Trending\HideTrendingStoryRequest;
use App\Entity\User;
use App\Enum\TrendingWindow;
use App\Http\TrendingCountJson;
use App\Http\TrendingJson;
use App\Http\TrendingUnreadJson;
use App\Service\Curation\Trending\TrendingStories;
use App\Service\Curation\Trending\TrendingStoryHiding;
use App\Service\Curation\Trending\TrendingStoryUnread;
use App\Service\Library\ListCache\Model\ListCacheWriteEffect;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

#[Route('/api/trending')]
final readonly class TrendingController
{
    public function __construct(
        private TrendingStories $trendingStories,
        private TrendingJson $trendingJson,
        private TrendingStoryHiding $storyHiding,
        private TrendingStoryUnread $storyUnread,
    ) {
    }

    #[Route('', name: 'api_trending', methods: ['GET'])]
    public function list(#[CurrentUser] User $user, #[MapQueryParameter] ?string $window = null): JsonResponse
    {
        $page = $this->trendingStories->forReader($user->requireId(), TrendingWindow::fromRequestValue($window));

        return new JsonResponse($this->trendingJson->page($page));
    }

    #[Route('/count', name: 'api_trending_count', methods: ['GET'])]
    public function count(#[CurrentUser] User $user): JsonResponse
    {
        return new JsonResponse(TrendingCountJson::from($this->trendingStories->countDayStories($user)));
    }

    #[Route('/unread', name: 'api_trending_unread', methods: ['GET'])]
    public function unread(#[CurrentUser] User $user, #[MapQueryParameter] ?string $window = null): JsonResponse
    {
        $unreadByStory = $this->storyUnread->forReader($user->requireId(), TrendingWindow::fromRequestValue($window));

        return new JsonResponse(TrendingUnreadJson::from($unreadByStory));
    }

    #[ListCacheEffect(ListCacheWriteEffect::None)]
    #[Route('/hidden', name: 'api_trending_hide', methods: ['POST'])]
    public function hide(
        #[CurrentUser] User $user,
        #[MapRequestPayload] HideTrendingStoryRequest $request,
    ): JsonResponse {
        $this->storyHiding->hide($user->requireId(), $request->storyId);

        return new JsonResponse(null, Response::HTTP_NO_CONTENT);
    }

    #[ListCacheEffect(ListCacheWriteEffect::None)]
    #[Route('/hidden/{id}', name: 'api_trending_unhide', methods: ['DELETE'], requirements: ['id' => '\d+'])]
    public function unhide(#[CurrentUser] User $user, int $id): JsonResponse
    {
        $this->storyHiding->unhide($user->requireId(), $id);

        return new JsonResponse(null, Response::HTTP_NO_CONTENT);
    }
}
