<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\Search\Membership;

use App\Entity\Entry;
use App\Entity\EntryState;
use App\Entity\Feed;
use App\Entity\SavedSearch;
use App\Entity\Subscription;
use App\Entity\User;
use App\Repository\DatabaseSavedSearchMatcher;
use App\Repository\EntryListRepository;
use App\Repository\SavedSearchEntryMembershipRepository;
use App\Service\Library\Search\EntrySearch\LikeEntrySearch;
use App\Service\Library\Search\Exception\SearchEngineUnavailableException;
use App\Service\Library\Search\Membership\SavedSearchMatcher\SavedSearchMatcherInterface;
use App\Service\Library\Search\Membership\SavedSearchResultFill;
use App\Service\Library\Search\Model\SavedSearchDefinitionModel;
use App\Tests\DbTestCase;
use App\Tests\Support\RecordingLogger;
use App\Tests\Support\RecordingSavedSearchMatcher;
use App\Tests\Support\TranscriptSearchFixtures;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Clock\MockClock;

final class SavedSearchResultFillTest extends DbTestCase
{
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

    private function fill(?SavedSearchMatcherInterface $matcher = null): SavedSearchResultFill
    {
        $entries = self::getContainer()->get(EntryListRepository::class);
        $databaseMatcher = self::getContainer()->get(DatabaseSavedSearchMatcher::class);
        $memberships = self::getContainer()->get(SavedSearchEntryMembershipRepository::class);
        self::assertInstanceOf(EntryListRepository::class, $entries);
        self::assertInstanceOf(DatabaseSavedSearchMatcher::class, $databaseMatcher);
        self::assertInstanceOf(SavedSearchEntryMembershipRepository::class, $memberships);

        return new SavedSearchResultFill(
            new LikeEntrySearch($entries),
            $matcher ?? $databaseMatcher,
            $memberships,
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

    private function entry(string $title, int $minute = 0): Entry
    {
        $publishedAt = new \DateTimeImmutable('2026-07-10T00:00:00Z')->modify(\sprintf('+%d minutes', $minute));
        $guid = bin2hex(random_bytes(8));
        $entry = new Entry(
            $this->feed,
            $guid,
            'https://example.com/' . $guid,
            $title,
            new \DateTimeImmutable('2026-07-01T00:00:00Z'),
            $publishedAt,
        );
        $this->entityManager->persist($entry);
        $this->entityManager->flush();

        return $entry;
    }

    /**
     * @return list<int>
     *
     * @phpstan-impure
     */
    private function memberEntryIds(SavedSearch $search): array
    {
        return new TranscriptSearchFixtures($this->entityManager)->memberEntryIds($search);
    }
}
