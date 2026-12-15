<?php

declare(strict_types=1);

namespace App\Service\Library\Search\Membership;

use App\Entity\SavedSearch;
use App\Entity\User;
use App\Repository\EntryListRow;
use App\Repository\EntryQuery;
use App\Repository\EntrySearchQuery;
use App\Repository\FeedRepository;
use App\Service\Library\Search\EntrySearch\EntrySearchInterface;
use App\Service\Library\Search\Exception\SearchEngineUnavailableException;
use App\Service\Library\Search\Membership\SavedSearchMatcher\SavedSearchMatcherInterface;
use App\Service\Library\Search\Membership\SavedSearchMembershipWriter\SavedSearchMembershipWriterInterface;
use App\Service\Library\Search\Model\SearchTermsModel;
use App\Service\Library\Search\Support\SavedSearchTerms;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Gives a new saved search its newest matches at once: the membership sweep walks oldest first and may run out of
 * budget before it reaches them. The matcher has the last word, because the search may fall back to the database.
 */
final readonly class SavedSearchResultFill
{
    public function __construct(
        private FeedRepository $feeds,
        private EntrySearchInterface $search,
        private SavedSearchMatcherInterface $matcher,
        private SavedSearchMembershipWriterInterface $memberships,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    public function fillFromSearchResult(SavedSearch $savedSearch): void
    {
        $termModel = SavedSearchTerms::buildTermModel($savedSearch);
        $candidateIds = $this->findNewestResultIds($savedSearch->getUser(), $termModel->terms);

        try {
            $this->memberships->insertMissing(
                $this->matcher->matchingIds([$termModel], $candidateIds),
                $this->clock->now(),
            );
        } catch (SearchEngineUnavailableException $exception) {
            $this->logger->warning('Search engine unavailable; the new saved search waits for the membership sweep.', [
                'exception' => $exception,
            ]);
        }
    }

    /** @return list<int> */
    private function findNewestResultIds(User $owner, SearchTermsModel $terms): array
    {
        $feedIds = $this->feeds->idsInSavedSearchesForUser($owner->requireId());
        if ($feedIds === []) {
            return [];
        }
        $result = $this->search->search(
            new EntrySearchQuery($owner->requireId(), $terms, limit: EntryQuery::MAX_LIMIT, feedIds: $feedIds),
        );

        return EntryListRow::collectEntryIds($result->rows);
    }
}
