<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Controller\Attribute\ListCacheEffect;
use App\Dto\Subscription\BulkUnsubscribeRequest;
use App\Dto\Subscription\BulkUpdateSubscriptionsRequest;
use App\Dto\Subscription\MoveFeedToTagRequest;
use App\Dto\Subscription\ReorderSubscriptionsRequest;
use App\Dto\Subscription\SubscribeRequest;
use App\Dto\Subscription\UpdateSubscriptionRequest;
use App\Entity\Subscription;
use App\Entity\User;
use App\Enum\SubscriptionSet;
use App\Enum\TrendingWindow;
use App\Http\SubscriptionCountsJson;
use App\Http\SubscriptionJson;
use App\Repository\SocialAccountRepository;
use App\Repository\SubscriptionRepository;
use App\Repository\TagRepository;
use App\Service\Curation\Trending\SurfaceTallies;
use App\Service\Library\ListCache\Model\ListCacheWriteEffect;
use App\Service\Library\Subscription\BulkSubscriptionUpdater;
use App\Service\Library\Subscription\OwnedSubscriptions;
use App\Service\Library\Subscription\SubscriptionEditor;
use App\Service\Library\Subscription\SubscriptionService;
use App\Service\Social\Lemmy\LemmyHosts;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

#[Route('/api/subscriptions')]
final readonly class SubscriptionController
{
    public function __construct(
        private SubscriptionService $subscriber,
        private SubscriptionRepository $subscriptions,
        private SocialAccountRepository $socialAccounts,
        private TagRepository $tags,
        private SurfaceTallies $tallies,
        private OwnedSubscriptions $ownedSubscriptions,
        private BulkSubscriptionUpdater $bulkUpdater,
        private SubscriptionEditor $editor,
        private LemmyHosts $lemmyHosts,
    ) {
    }

    #[Route('', name: 'api_subscriptions_list', methods: ['GET'])]
    public function list(
        #[CurrentUser] User $user,
        #[MapQueryParameter] ?string $trendingWindow = null,
    ): JsonResponse {
        $window = TrendingWindow::fromRequestValue($trendingWindow, 'trendingWindow');
        $userId = $user->requireId();
        $subscriptions = $this->subscriptions->findForUserWithTags($userId, SubscriptionSet::All);
        $socialAccounts = $this->socialAccounts->findAllForUserIdInActingOrder($userId);

        return new JsonResponse(SubscriptionJson::list(
            $subscriptions,
            $this->tallies->buildTallies($user, $window),
            $socialAccounts,
            $this->lemmyHosts->collectFor($userId, $socialAccounts, $subscriptions),
        ));
    }

    #[Route('/counts', name: 'api_subscriptions_counts', methods: ['GET'])]
    public function counts(
        #[CurrentUser] User $user,
        #[MapQueryParameter] ?string $trendingWindow = null,
    ): JsonResponse {
        $window = TrendingWindow::fromRequestValue($trendingWindow, 'trendingWindow');

        return new JsonResponse(SubscriptionCountsJson::from($this->tallies->buildTallies($user, $window)));
    }

    #[ListCacheEffect(ListCacheWriteEffect::ReaderWide)]
    #[Route('', name: 'api_subscriptions_create', methods: ['POST'])]
    public function create(#[CurrentUser] User $user, #[MapRequestPayload] SubscribeRequest $request): JsonResponse
    {
        $tags = $this->tags->findAllByIdsForUser($user->requireId(), $request->tagIds);
        $outcome = $this->subscriber->subscribe($user, $request->url, $request->format, $tags, $request->title);

        return new JsonResponse(
            ['subscription' => SubscriptionJson::one($outcome->subscription, $outcome->unreadCount)],
            Response::HTTP_CREATED,
        );
    }

    #[ListCacheEffect(ListCacheWriteEffect::ReaderWide)]
    #[Route('/{id}', name: 'api_subscriptions_update', methods: ['PATCH'], requirements: ['id' => '\d+'])]
    public function update(
        int $id,
        #[CurrentUser] User $user,
        #[MapRequestPayload] UpdateSubscriptionRequest $request,
    ): JsonResponse {
        $subscription = $this->subscriptions->getOneForUser($user->requireId(), $id);

        $this->editor->update($subscription, $request->toChange());

        return new JsonResponse(['subscription' => SubscriptionJson::one($subscription)]);
    }

    #[ListCacheEffect(ListCacheWriteEffect::ReaderWide)]
    #[Route('/{id}/move-to-tag', name: 'api_subscriptions_move', methods: ['PATCH'], requirements: ['id' => '\d+'])]
    public function moveToTag(
        int $id,
        #[CurrentUser] User $user,
        #[MapRequestPayload] MoveFeedToTagRequest $request,
    ): JsonResponse {
        $subscription = $this->subscriptions->getOneForUser($user->requireId(), $id);

        $this->editor->moveToTag($subscription, $request->toMove());

        return new JsonResponse(['subscription' => SubscriptionJson::one($subscription)]);
    }

    /**
     * Persist the order of the untagged "Feeds" list. The body lists the feeds
     * in their new order; each feed's position becomes its index. Ids must be
     * owned by the user.
     */
    #[ListCacheEffect(ListCacheWriteEffect::None)]
    #[Route('/reorder', name: 'api_subscriptions_reorder', methods: ['PATCH'])]
    public function reorder(
        #[CurrentUser] User $user,
        #[MapRequestPayload] ReorderSubscriptionsRequest $request,
    ): JsonResponse {
        $this->editor->reorder($user, $request->subscriptionIds);

        return new JsonResponse(null, Response::HTTP_NO_CONTENT);
    }

    /**
     * Change tags and inclusion flags across many feeds in one request. Every
     * id must be the caller's; one that is not answers 422 and writes nothing.
     */
    #[ListCacheEffect(ListCacheWriteEffect::ReaderWide)]
    #[Route('/bulk', name: 'api_subscriptions_bulk_update', methods: ['PATCH'])]
    public function bulkUpdate(
        #[CurrentUser] User $user,
        #[MapRequestPayload] BulkUpdateSubscriptionsRequest $request,
    ): JsonResponse {
        $changed = $this->bulkUpdater->apply($request->toChange(), $user->requireId());

        return new JsonResponse([
            'subscriptions' => array_map(
                static fn (Subscription $subscription): array => SubscriptionJson::one($subscription),
                $changed,
            ),
        ]);
    }

    /**
     * Unsubscribe from many feeds in one request. No undo: the entries go with
     * the subscription, so the client's confirmation is the only guard.
     */
    #[ListCacheEffect(ListCacheWriteEffect::ReaderWide)]
    #[Route('/bulk-unsubscribe', name: 'api_subscriptions_bulk_unsubscribe', methods: ['POST'])]
    public function bulkUnsubscribe(
        #[CurrentUser] User $user,
        #[MapRequestPayload] BulkUnsubscribeRequest $request,
    ): JsonResponse {
        $byId = $this->ownedSubscriptions->resolve($user->requireId(), $request->subscriptionIds);

        return new JsonResponse(['removed' => $this->subscriber->unsubscribeAll(array_values($byId))]);
    }

    #[ListCacheEffect(ListCacheWriteEffect::ReaderWide)]
    #[Route('/{id}', name: 'api_subscriptions_delete', methods: ['DELETE'], requirements: ['id' => '\d+'])]
    public function delete(int $id, #[CurrentUser] User $user): JsonResponse
    {
        $subscription = $this->subscriptions->getOneForUser($user->requireId(), $id);

        $this->subscriber->unsubscribe($subscription);

        return new JsonResponse(null, Response::HTTP_NO_CONTENT);
    }
}
