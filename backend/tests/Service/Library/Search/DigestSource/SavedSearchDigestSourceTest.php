<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\Search\DigestSource;

use App\Entity\Entry;
use App\Entity\EntryState;
use App\Entity\Feed;
use App\Entity\SavedSearch;
use App\Entity\SavedSearchEntry;
use App\Entity\Subscription;
use App\Entity\User;
use App\Service\Library\Search\DigestSource\SavedSearchDigestSource;
use App\Service\Outbound\Mail\Digest\Model\DigestSectionModel;
use App\Tests\DbTestCase;
use App\Tests\Support\SavedSearchMatchFixture;

/** The newest-first order comes straight from the membership table. */
final class SavedSearchDigestSourceTest extends DbTestCase
{
    private User $user;
    private Feed $feed;
    private SavedSearch $search;
    private \DateTimeImmutable $since;
    private SavedSearchDigestSource $source;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = new User('digest@example.com', new \DateTimeImmutable('2026-07-01T00:00:00Z'));
        $this->entityManager->persist($this->user);
        $this->feed = $this->followedFeed('https://example.com/feed.xml');
        $this->search = $this->includedSearch('klima', false);

        $this->since = new \DateTimeImmutable('2026-07-15T00:00:00Z');
        $this->source = self::getContainer()->get(SavedSearchDigestSource::class);
    }

    public function testFindsEveryUnreadMatchSinceTheLastMailNewestFirst(): void
    {
        $newestFirst = [];
        for ($index = 12; $index >= 1; --$index) {
            $newestFirst[] = $this->member(\sprintf('2026-07-%02dT00:00:00Z', 15 + $index))->requireId();
        }
        $this->member('2026-07-10T00:00:00Z');
        $this->hide($this->member('2026-07-16T00:00:00Z'));

        self::assertEquals(
            [
                new DigestSectionModel(
                    'digest.part_saved_searches',
                    'klima',
                    '?q=klima',
                    $newestFirst,
                    '?view=saved-searches',
                ),
            ],
            $this->source->findSections($this->user->requireId(), $this->since),
        );
    }

    public function testASearchWithoutMatchesGivesNoSection(): void
    {
        self::assertSame([], $this->source->findSections($this->user->requireId(), $this->since));
    }

    public function testASearchLeftOutOfTheDigestGivesNoSection(): void
    {
        $this->member('2026-07-20T00:00:00Z');
        $this->search->setIncludeInDigest(false);
        $this->entityManager->flush();

        self::assertSame([], $this->source->findSections($this->user->requireId(), $this->since));
    }

    public function testACopyInAnotherFeedCountsOnce(): void
    {
        $urlHash = hash('sha256', 'https://example.com/shared');
        $original = $this->member('2026-07-20T00:00:00Z', $urlHash);
        $this->feed = $this->followedFeed('https://example.org/feed.xml');
        $this->member('2026-07-21T00:00:00Z', $urlHash);

        $sections = $this->source->findSections($this->user->requireId(), $this->since);

        self::assertCount(1, $sections);
        self::assertSame([$original->requireId()], $sections[0]->entryIds);
    }

    public function testTheDigestWindowHoldsWhenTheUserAndSearchIdsDiffer(): void
    {
        $searches = new SavedSearchMatchFixture($this->entityManager);
        $stranger = new User('stranger@example.com', new \DateTimeImmutable('2026-07-01T00:00:00Z'));
        $this->entityManager->persist($stranger);
        $reader = new User('reader@example.com', new \DateTimeImmutable('2026-07-01T00:00:00Z'));
        $this->entityManager->persist($reader);
        $this->entityManager->flush();
        $searches->search($stranger, 'throwaway-one');
        $searches->search($stranger, 'throwaway-two');
        $readersSearch = $searches->search($reader, 'klima');
        $readersEntry = $searches->member($reader, $readersSearch, new \DateTimeImmutable('2026-07-20T00:00:00Z'));
        self::assertNotSame($reader->requireId(), $readersSearch->requireId(), 'Equal ids would hide a swap.');

        $sections = $this->source->findSections($reader->requireId(), $this->since);

        self::assertCount(1, $sections);
        self::assertSame([$readersEntry->requireId()], $sections[0]->entryIds);
    }

    public function testThePathEncodesTheTermAndTheWholeWordSpace(): void
    {
        $this->search = $this->includedSearch('c++ & rust', false);
        $this->member('2026-07-20T00:00:00Z');
        $this->search = $this->includedSearch('rust', true);
        $this->member('2026-07-20T00:00:00Z');

        $sections = $this->source->findSections($this->user->requireId(), $this->since);

        self::assertSame(
            ['c++ & rust' => '?q=c%2B%2B%20%26%20rust', 'rust' => '?q=rust%20'],
            array_column($sections, 'morePath', 'title'),
        );
    }

    public function testEverySectionNamesTheSavedSearchesListForTheWholeMail(): void
    {
        $this->member('2026-07-20T00:00:00Z');
        $this->search = $this->includedSearch('rust', false);
        $this->member('2026-07-20T00:00:00Z');

        self::assertSame(
            ['klima' => '?view=saved-searches', 'rust' => '?view=saved-searches'],
            array_column(
                $this->source->findSections($this->user->requireId(), $this->since),
                'overviewPath',
                'title',
            ),
        );
    }

    private function followedFeed(string $url): Feed
    {
        $feed = new Feed($url);
        $feed->setTitle('Example');
        $this->entityManager->persist($feed);
        $this->entityManager->persist(
            new Subscription($this->user, $feed, new \DateTimeImmutable('2026-07-01T00:00:00Z')),
        );
        $this->entityManager->flush();

        return $feed;
    }

    private function includedSearch(string $term, bool $wholeWord): SavedSearch
    {
        $search = new SavedSearch($this->user, $term, $wholeWord);
        $search->setIncludeInDigest(true);
        $this->entityManager->persist($search);
        $this->entityManager->flush();

        return $search;
    }

    private function member(string $effectiveDate, ?string $urlHash = null): Entry
    {
        $entry = new Entry(
            $this->feed,
            'guid-' . uniqid('', true),
            'https://example.com/' . uniqid('', true),
            'Title ' . $effectiveDate,
            new \DateTimeImmutable('2026-07-01T00:00:00Z'),
            new \DateTimeImmutable($effectiveDate),
            $urlHash,
        );
        $this->entityManager->persist($entry);
        $this->entityManager->persist(
            new SavedSearchEntry($this->search, $entry, new \DateTimeImmutable('2026-09-22T10:00:00Z')),
        );
        $this->entityManager->flush();

        return $entry;
    }

    private function hide(Entry $entry): void
    {
        $state = new EntryState($this->user, $entry);
        $state->hide(new \DateTimeImmutable('2026-07-17T00:00:00Z'));
        $this->entityManager->persist($state);
        $this->entityManager->flush();
    }
}
