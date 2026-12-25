<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Entity\Entry;
use App\Entity\EntryState;
use App\Entity\Feed;
use App\Entity\Label;
use App\Entity\User;
use App\Enum\EntryView;
use App\Enum\RuleConditionKind;
use App\Repository\DuplicateCollapseDql;
use App\Repository\EntryProjection;
use App\Repository\EntryQuery;
use App\Repository\EntryScopePredicates;
use App\Repository\EpubSelectionRepository;
use App\Repository\LabelScope;
use App\Tests\DbTestCase;
use App\Tests\Support\MutesEntries;
use App\Tests\Support\NamesLabels;
use App\Tests\Support\SeedsUsers;
use App\Tests\Support\StateMarks;

final class EpubSelectionRepositoryTest extends DbTestCase
{
    use MutesEntries;
    use NamesLabels;
    use SeedsUsers;

    private const string NOW = '2026-12-25 10:00:00';

    private EpubSelectionRepository $selection;
    private User $reader;
    private Feed $feed;
    private Label $label;

    protected function setUp(): void
    {
        parent::setUp();
        $predicates = self::getContainer()->get(EntryScopePredicates::class);
        self::assertInstanceOf(EntryScopePredicates::class, $predicates);
        $collapse = self::getContainer()->get(DuplicateCollapseDql::class);
        self::assertInstanceOf(DuplicateCollapseDql::class, $collapse);
        $projection = self::getContainer()->get(EntryProjection::class);
        self::assertInstanceOf(EntryProjection::class, $projection);
        $this->selection = new EpubSelectionRepository($predicates, $collapse, $projection);
        $this->reader = $this->user('epub-selection@example.com');
        $this->feed = $this->followedFeed($this->reader);
        $this->label = $this->labelNamed($this->reader, 'Reading');
    }

    public function testTheNewestPublishedWin(): void
    {
        $this->labelled('2026-12-01 10:00:00', '2026-12-24 10:00:00');
        $newer = $this->labelled('2026-12-20 10:00:00', '2026-12-02 10:00:00');
        $middle = $this->labelled('2026-12-10 10:00:00', '2026-12-03 10:00:00');

        self::assertSame(
            [$newer->requireId(), $middle->requireId()],
            $this->selection->findNewestIds($this->labelQuery(), null, 2),
        );
    }

    public function testEqualDatesGoByTheHighestId(): void
    {
        $first = $this->labelled('2026-12-20 10:00:00');
        $second = $this->labelled('2026-12-20 10:00:00');

        self::assertSame(
            [$second->requireId(), $first->requireId()],
            $this->selection->findNewestIds($this->labelQuery(), null, 10),
        );
    }

    public function testTheAgeGoesByTheArticlesOwnDate(): void
    {
        $entry = $this->labelled('2026-12-17 10:00:00', self::NOW);

        self::assertSame([], $this->selection->findNewestIds($this->labelQuery(), $this->daysAgo(7), 10));
        self::assertSame([$entry->requireId()], $this->selection->findNewestIds($this->labelQuery(), null, 10));
    }

    public function testAnArticleExactlyAtTheLimitIsIn(): void
    {
        $entry = $this->labelled('2026-12-18 10:00:00');

        self::assertSame(
            [$entry->requireId()],
            $this->selection->findNewestIds($this->labelQuery(), $this->daysAgo(7), 10),
        );
    }

    public function testCopiesCountOnce(): void
    {
        $other = $this->followedFeed($this->reader);
        $original = $this->labelled('2026-12-20 10:00:00', urlHash: str_repeat('a', 64));
        $this->labelled('2026-12-20 10:00:00', urlHash: str_repeat('a', 64), feed: $other);
        $older = $this->labelled('2026-12-19 10:00:00');

        self::assertSame(
            [$original->requireId(), $older->requireId()],
            $this->selection->findNewestIds($this->labelQuery(), null, 2),
        );
    }

    public function testAnOldCopyDoesNotHideItsNewerTwin(): void
    {
        $other = $this->followedFeed($this->reader);
        $this->labelled('2026-11-01 10:00:00', urlHash: str_repeat('b', 64));
        $newer = $this->labelled('2026-12-20 10:00:00', urlHash: str_repeat('b', 64), feed: $other);

        self::assertSame(
            [$newer->requireId()],
            $this->selection->findNewestIds($this->labelQuery(), $this->daysAgo(7), 10),
        );
    }

    public function testMutedAndForeignArticlesStayOut(): void
    {
        $stranger = $this->user('epub-selection-stranger@example.com');
        $strangersFeed = $this->followedFeed($stranger);
        $foreign = $this->entry('2026-12-20 10:00:00', $strangersFeed);
        $this->attachLabel($this->labelNamed($stranger, 'Reading'), $foreign);
        $this->attachLabel($this->label, $foreign);
        $muted = $this->entry('2026-12-20 10:00:00', $this->feed);
        $this->attachLabelByRule($this->label, $muted, $this->persistLabelingRule($this->label));
        $this->muteEntry($this->reader, $muted, $this->persistRule($this->reader, RuleConditionKind::Words, 'muted'));
        $mine = $this->labelled('2026-12-19 10:00:00');

        self::assertSame([$mine->requireId()], $this->selection->findNewestIds($this->labelQuery(), null, 10));
    }

    public function testUnlabeledKeptArticles(): void
    {
        $plain = $this->entry('2026-12-19 10:00:00', $this->feed);
        $labelled = $this->labelled('2026-12-20 10:00:00');
        $this->keep($plain);
        $this->keep($labelled);
        $this->entry('2026-12-21 10:00:00', $this->feed);
        $query = new EntryQuery($this->reader->requireId(), EntryView::Kept)->withLabelScope(LabelScope::unlabeled());

        self::assertSame([$plain->requireId()], $this->selection->findNewestIds($query, null, 10));
    }

    public function testFavorites(): void
    {
        $favorite = $this->entry('2026-12-19 10:00:00', $this->feed);
        $this->persistState(
            $this->reader,
            $favorite,
            static fn (EntryState $state): EntryState => StateMarks::markFavorite($state),
        );
        $this->keep($this->entry('2026-12-20 10:00:00', $this->feed));
        $query = new EntryQuery($this->reader->requireId(), EntryView::Favorites);

        self::assertSame([$favorite->requireId()], $this->selection->findNewestIds($query, null, 10));
    }

    private function labelQuery(): EntryQuery
    {
        return new EntryQuery($this->reader->requireId(), EntryView::Labeled)
            ->withLabelScope(LabelScope::forLabel($this->label->requireId()));
    }

    private function daysAgo(int $days): \DateTimeImmutable
    {
        return new \DateTimeImmutable(self::NOW)->modify(\sprintf('-%d days', $days));
    }

    private function followedFeed(User $user): Feed
    {
        $feed = $this->persistFeed('https://epub-selection.example/' . uniqid('', true) . '.xml');
        $this->subscribe($user, $feed);

        return $feed;
    }

    private function entry(string $published, Feed $feed, ?string $urlHash = null): Entry
    {
        $moment = new \DateTimeImmutable($published);
        $entry = new Entry($feed, uniqid('guid-', true), null, 'Article', $moment, $moment, $urlHash);
        $this->entityManager->persist($entry);
        $this->entityManager->flush();

        return $entry;
    }

    private function labelled(
        string $published,
        string $labeledAt = self::NOW,
        ?string $urlHash = null,
        ?Feed $feed = null,
    ): Entry {
        $entry = $this->entry($published, $feed ?? $this->feed, $urlHash);
        $this->attachLabel($this->label, $entry, new \DateTimeImmutable($labeledAt));

        return $entry;
    }

    private function keep(Entry $entry): void
    {
        $this->persistState(
            $this->reader,
            $entry,
            static fn (EntryState $state): EntryState => StateMarks::markKept($state),
        );
    }
}
