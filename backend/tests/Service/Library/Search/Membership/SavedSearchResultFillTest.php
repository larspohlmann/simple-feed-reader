<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\Search\Membership;

use App\Entity\Entry;
use App\Entity\EntryState;
use App\Entity\Feed;
use App\Entity\InclusionChange;
use App\Entity\SavedSearch;
use App\Entity\SavedSearchNetworkInclusion;
use App\Entity\Subscription;
use App\Entity\User;
use App\Enum\SocialNetwork;
use App\Pagination\EntryCursor;
use App\Repository\DatabaseSavedSearchMatcher;
use App\Repository\EntryListRepository;
use App\Repository\FeedRepository;
use App\Repository\SavedSearchEntryMembershipRepository;
use App\Service\Library\Search\EntrySearch\EntrySearchInterface;
use App\Service\Library\Search\EntrySearch\IndexedEntrySearch;
use App\Service\Library\Search\EntrySearch\LikeEntrySearch;
use App\Service\Library\Search\Exception\SearchEngineUnavailableException;
use App\Service\Library\Search\Membership\SavedSearchMatcher\SavedSearchMatcherInterface;
use App\Service\Library\Search\Membership\SavedSearchResultFill;
use App\Service\Library\Search\Model\SavedSearchDefinitionModel;
use App\Tests\DbTestCase;
use App\Tests\Service\Library\Search\FakePagedSearchIndex;
use App\Tests\Support\HidesShorts;
use App\Tests\Support\NetworkFeedSubscriptions;
use App\Tests\Support\RecordingLogger;
use App\Tests\Support\RecordingSavedSearchMatcher;
use App\Tests\Support\RequiresServices;
use App\Tests\Support\TranscriptSearchFixtures;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Clock\MockClock;

final class SavedSearchResultFillTest extends DbTestCase
{
    use HidesShorts;
    use RequiresServices;

    private User $user;
    private Feed $feed;
    private RecordingLogger $logger;

    protected function setUp(): void
    {
        parent::setUp();

        $subscribedAt = new \DateTimeImmutable('2026-07-01T00:00:00Z');
        $this->logger = new RecordingLogger();
        $this->user = new User('result-fill@example.com', $subscribedAt);
        $this->feed = new Feed('https://example.com/result-fill.xml');
        $this->entityManager->persist($this->user);
        $this->entityManager->persist($this->feed);
        $this->entityManager->persist(new Subscription($this->user, $this->feed, $subscribedAt));
        $this->entityManager->flush();
    }

    public function testTheSearchResultBecomesMembers(): void
    {
        $hit = $this->entry('Climate report');
        $this->entry('Football results');
        $search = $this->search('climate');

        $this->fill()->fillFromSearchResult($search);

        self::assertSame([$hit->requireId()], $this->memberEntryIds($search));
    }

    public function testReadEntriesAreStoredToo(): void
    {
        $hit = $this->entry('Climate report');
        $state = new EntryState($this->user, $hit);
        $state->hide(new \DateTimeImmutable('2026-07-11T00:00:00Z'));
        $this->entityManager->persist($state);
        $search = $this->search('climate');

        $this->fill()->fillFromSearchResult($search);

        self::assertSame([$hit->requireId()], $this->memberEntryIds($search));
    }

    #[DataProvider('provideModes')]
    public function testTheSavedModeDecidesWhatMatches(
        SavedSearchDefinitionModel $definition,
        string $matchingTitle,
        string $otherTitle,
    ): void {
        $hit = $this->entry($matchingTitle);
        $this->entry($otherTitle);
        $search = $this->search($definition->term, $definition->wholeWord, $definition->phrase);

        $matcher = new RecordingSavedSearchMatcher();

        $this->fill($matcher)->fillFromSearchResult($search);
        self::assertSame([$hit->requireId()], $matcher->calls[0]['candidates']);

        $this->fill()->fillFromSearchResult($search);
        self::assertSame([$hit->requireId()], $this->memberEntryIds($search));
    }

    /** @return iterable<string, array{SavedSearchDefinitionModel, string, string}> */
    public static function provideModes(): iterable
    {
        yield 'whole word' => [new SavedSearchDefinitionModel('art', wholeWord: true), 'An art fair', 'A party'];
        yield 'phrase' => [
            new SavedSearchDefinitionModel('climate change', phrase: true),
            'Why climate change matters',
            'A change of climate',
        ];
    }

    public function testTheNewestHundredAreTaken(): void
    {
        $oldest = $this->entry('Climate report 0', 0);
        for ($minute = 1; $minute <= 100; $minute++) {
            $this->entry('Climate report ' . $minute, $minute);
        }
        $matcher = new RecordingSavedSearchMatcher();

        $this->fill($matcher)->fillFromSearchResult($this->search('climate'));

        self::assertCount(1, $matcher->calls);
        self::assertCount(100, $matcher->calls[0]['candidates']);
        self::assertNotContains($oldest->requireId(), $matcher->calls[0]['candidates']);
    }

    public function testPostsOfANetworkLeftOutOfSavedSearchesTakeNoPlace(): void
    {
        $article = $this->entry('Climate report');
        $posts = $this->subscribe(NetworkFeedSubscriptions::BLUESKY_PROFILE)->getFeed();
        for ($minute = 1; $minute <= 100; $minute++) {
            $this->entry('Climate post ' . $minute, $minute, $posts);
        }
        $search = $this->search('climate');

        $this->fill()->fillFromSearchResult($search);

        self::assertSame([$article->requireId()], $this->memberEntryIds($search));
    }

    public function testPostsOfANetworkIncludedInSavedSearchesAreStored(): void
    {
        $this->entityManager->persist(new SavedSearchNetworkInclusion($this->user, SocialNetwork::Bluesky));
        $posts = $this->subscribe(NetworkFeedSubscriptions::BLUESKY_PROFILE)->getFeed();
        $post = $this->entry('Climate post', 0, $posts);
        $search = $this->search('climate');

        $this->fill()->fillFromSearchResult($search);

        self::assertSame([$post->requireId()], $this->memberEntryIds($search));
    }

    public function testACopyInASwitchedOffFeedDoesNotHideTheStory(): void
    {
        $switchedOff = $this->subscribe('https://example.com/off.xml');
        $switchedOff->changeInclusions(new InclusionChange(savedSearches: false));
        $this->entry('Climate report', 0, $switchedOff->getFeed(), 'same-story');
        $shown = $this->entry('Climate report', 0, $this->feed, 'same-story');
        $search = $this->search('climate');

        $this->fill()->fillFromSearchResult($search);

        self::assertSame([$shown->requireId()], $this->memberEntryIds($search));
    }

    public function testAReaderWithoutAFeedInSavedSearchesGetsAnEmptyOne(): void
    {
        $subscription = $this->entityManager->getRepository(Subscription::class)->findOneBy(['user' => $this->user]);
        self::assertNotNull($subscription);
        $subscription->changeInclusions(new InclusionChange(savedSearches: false));
        $this->entry('Climate report');
        $search = $this->search('climate');

        $this->fill()->fillFromSearchResult($search);

        self::assertSame([], $this->memberEntryIds($search));
    }

    public function testAFirstEnginePageOfHiddenHitsFillsFromALaterOne(): void
    {
        $shown = $this->entry('Climate report');
        $hits = [new EntryCursor($shown->getEffectiveDate(), $shown->requireId())];
        for ($minute = 1; $minute <= 100; $minute++) {
            $short = $this->entry('Climate short ' . $minute, $minute);
            $short->getLocation()->markShort();
            array_unshift($hits, new EntryCursor($short->getEffectiveDate(), $short->requireId()));
        }
        $this->hideShorts($this->user);
        $search = $this->search('climate');
        $engine = new IndexedEntrySearch(
            new FakePagedSearchIndex($hits),
            $this->requireFromContainer(FeedRepository::class),
            $this->requireFromContainer(EntryListRepository::class),
        );

        $this->fill(entrySearch: $engine)->fillFromSearchResult($search);

        self::assertSame([$shown->requireId()], $this->memberEntryIds($search));
    }

    public function testOnlyWhatTheMatcherConfirmsIsStored(): void
    {
        $confirmed = $this->entry('Climate report');
        $this->entry('Climate summit', 1);
        $search = $this->search('climate');
        $matcher = new RecordingSavedSearchMatcher([$search->requireId() => [$confirmed->requireId()]]);

        $this->fill($matcher)->fillFromSearchResult($search);

        self::assertSame([$confirmed->requireId()], $this->memberEntryIds($search));
    }

    public function testNoResultStoresNothing(): void
    {
        $this->entry('Football results');
        $search = $this->search('climate');

        $this->fill()->fillFromSearchResult($search);

        self::assertSame([], $this->memberEntryIds($search));
        self::assertSame([], $this->logger->records);
    }

    public function testAnUnavailableEngineIsLoggedAndStoresNothing(): void
    {
        $this->entry('Climate report');
        $search = $this->search('climate');
        $failure = new SearchEngineUnavailableException('down');

        $this->fill(new RecordingSavedSearchMatcher([], $failure))->fillFromSearchResult($search);

        self::assertSame([], $this->memberEntryIds($search));
        self::assertCount(1, $this->logger->records);
        self::assertSame('warning', $this->logger->records[0]['level']);
        self::assertSame($failure, $this->logger->records[0]['context']['exception']);
    }

    private function fill(
        ?SavedSearchMatcherInterface $matcher = null,
        ?EntrySearchInterface $entrySearch = null,
    ): SavedSearchResultFill {
        return new SavedSearchResultFill(
            $this->requireFromContainer(FeedRepository::class),
            $entrySearch ?? new LikeEntrySearch($this->requireFromContainer(EntryListRepository::class)),
            $matcher ?? $this->requireFromContainer(DatabaseSavedSearchMatcher::class),
            $this->requireFromContainer(SavedSearchEntryMembershipRepository::class),
            new MockClock('2026-07-12T00:00:00Z'),
            $this->logger,
        );
    }

    private function search(string $term, bool $wholeWord = false, bool $phrase = false): SavedSearch
    {
        $search = new SavedSearch($this->user, $term, $wholeWord, $phrase);
        $this->entityManager->persist($search);
        $this->entityManager->flush();

        return $search;
    }

    private function subscribe(string $url): Subscription
    {
        return new NetworkFeedSubscriptions($this->entityManager)->subscribe($this->user, $url);
    }

    private function entry(string $title, int $minute = 0, ?Feed $feed = null, ?string $urlHash = null): Entry
    {
        $publishedAt = new \DateTimeImmutable('2026-07-10T00:00:00Z')->modify(\sprintf('+%d minutes', $minute));
        $guid = bin2hex(random_bytes(8));
        $entry = new Entry(
            $feed ?? $this->feed,
            $guid,
            'https://example.com/' . $guid,
            $title,
            new \DateTimeImmutable('2026-07-01T00:00:00Z'),
            $publishedAt,
            $urlHash,
        );
        $this->entityManager->persist($entry);
        $this->entityManager->flush();

        return $entry;
    }

    /** @return list<int> */
    private function memberEntryIds(SavedSearch $search): array
    {
        return new TranscriptSearchFixtures($this->entityManager)->memberEntryIds($search);
    }
}
