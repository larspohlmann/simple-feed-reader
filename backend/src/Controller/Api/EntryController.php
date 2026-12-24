<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Controller\Attribute\ListCacheEffect;
use App\Dto\Entry\EntryPageParameters;
use App\Dto\Entry\MutedListParameters;
use App\Dto\Entry\UpdateEntryStateRequest;
use App\Entity\User;
use App\Enum\EntryView;
use App\Enum\FeedGroup;
use App\Enum\ListOrder;
use App\Enum\RuleAction;
use App\Http\EntryPage;
use App\Http\EntryStateJson;
use App\Http\ListSourceHeaders;
use App\Http\RecommendationFeedJson;
use App\Repository\EntryListRepository;
use App\Repository\EntryListRow;
use App\Repository\EntryQuery;
use App\Repository\ForYouFeedQuery;
use App\Repository\LabelScope;
use App\Repository\MutedEntryRepository;
use App\Repository\NetworkScope;
use App\Repository\RuleRepository;
use App\Service\Curation\Recommendation\Feed\ForYouFeed;
use App\Service\Library\EntryList\EntryListRowEnricher;
use App\Service\Library\ListCache\EntryListPages\EntryListPagesInterface;
use App\Service\Library\ListCache\Model\ListCacheWriteEffect;
use App\Service\Library\Reading\EntryStateUpdater;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

#[Route('/api/entries')]
final readonly class EntryController
{
    public function __construct(
        private EntryListRepository $entryList,
        private EntryListRowEnricher $enricher,
        private EntryStateUpdater $entryStateUpdater,
        private ForYouFeed $forYouFeed,
        private EntryPage $entryPage,
        private RecommendationFeedJson $recommendationFeedJson,
        private MutedEntryRepository $mutedEntries,
        private RuleRepository $rules,
        private EntryListPagesInterface $pages,
        private ListSourceHeaders $sourceHeaders,
    ) {
    }

    #[Route('', name: 'api_entries_list', methods: ['GET'])]
    public function list(
        #[CurrentUser] User $user,
        #[MapQueryParameter] ?string $view = null,
        #[MapQueryParameter] ?int $subscription = null,
        #[MapQueryParameter] ?int $tag = null,
        #[MapQueryParameter] ?string $network = null,
        #[MapQueryParameter] ?string $feedKind = null,
        #[MapQueryParameter] ?string $group = null,
        #[MapQueryParameter] ?string $label = null,
        #[MapQueryString(validationFailedStatusCode: Response::HTTP_UNPROCESSABLE_ENTITY)]
        EntryPageParameters $page = new EntryPageParameters(),
        #[MapQueryString(validationFailedStatusCode: Response::HTTP_UNPROCESSABLE_ENTITY)]
        MutedListParameters $mutedList = new MutedListParameters(),
    ): JsonResponse {
        // Parsed here, not by a MapQueryParameter filter, so a bad view is the same
        // `validation_error` as every other invalid field, which the client switches on.
        $entryView = EntryView::fromRequestValue($view);
        $mutedList->ensureRuleNarrowsMutedList();
        if ($mutedList->muted) {
            $entryView->requireMutedListing();
        }
        $listOrder = ListOrder::fromRequestValue($page->order);
        $networkScope = NetworkScope::fromRequestValues($network, $feedKind);
        $labelScope = LabelScope::fromRequestValue($label, $entryView);

        // Score-ranked, with its own cursor.
        if ($entryView === EntryView::ForYou) {
            return $this->sourceHeaders->addUncachedHeaders(
                new JsonResponse($this->recommendationFeedJson->page($this->forYouFeed->page(
                    new ForYouFeedQuery($user, $page->cursor, $page->limit, $page->unread),
                ))),
            );
        }

        $userId = $user->requireId();
        $listPage = $page->toListPage();
        $query = new EntryQuery(
            userId: $userId,
            view: $entryView,
            subscriptionId: $subscription,
            tagId: $tag,
            cursor: $listPage->cursor,
            limit: $listPage->limit,
            order: $listOrder,
            networkScope: $networkScope,
            feedGroup: FeedGroup::fromRequestValue($group),
        );
        if ($labelScope !== null) {
            $query = $query->withLabelScope($labelScope);
        }
        if ($page->unread && $entryView->allowsUnreadFilter()) {
            $query = $query->withUnreadOnly();
        }

        if ($mutedList->muted) {
            $query = $query->requireMutedListing();
            $rule = $mutedList->rule === null
                ? null
                : $this->rules->requireOneForUser($userId, $mutedList->rule, RuleAction::Mute);
            $query = $query->withMutedRule($rule?->requireId());
            $rows = $this->enricher->enrichContent($this->entryList->listMutedForUser($query), $userId);
            $reasons = $this->mutedEntries->findReasonsForUser($userId, EntryListRow::collectEntryIds($rows));
            $mutedPage = $this->entryPage->fromMuted($rows, $reasons, $query->limit, $query->ordering()->sort);

            return $this->sourceHeaders->addUncachedHeaders(
                new JsonResponse($this->entryPage->withMutedRule($mutedPage, $rule)),
            );
        }

        $builtPage = $this->pages->buildPage($query);

        return $this->sourceHeaders->addSourceHeaders(
            JsonResponse::fromJsonString($builtPage->json),
            $builtPage->source,
            $builtPage->times,
        );
    }

    #[ListCacheEffect(ListCacheWriteEffect::RecordedByService)]
    #[Route('/{id}/state', name: 'api_entries_state', methods: ['PATCH'], requirements: ['id' => '\d+'])]
    public function updateState(
        int $id,
        #[CurrentUser] User $user,
        #[MapRequestPayload] UpdateEntryStateRequest $request,
    ): JsonResponse {
        $row = $this->entryList->getRowForUser($user->requireId(), $id);

        $updated = $this->entryStateUpdater->apply($user, $row, $request->toChange());

        return new JsonResponse(['state' => EntryStateJson::one($updated, $id)]);
    }
}
