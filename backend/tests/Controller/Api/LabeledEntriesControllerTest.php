<?php

declare(strict_types=1);

namespace App\Tests\Controller\Api;

use App\Entity\Entry;
use App\Entity\EntryState;
use App\Entity\Feed;
use App\Entity\Label;
use App\Entity\Subscription;
use App\Entity\User;
use App\Enum\RuleConditionKind;
use App\Repository\EntryStateRepository;
use App\Tests\Support\ApiTestCase;
use App\Tests\Support\MutesEntries;
use App\Tests\Support\NamesLabels;
use App\Tests\Support\PersistsEntryCopies;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\Response;

/** The unread posts of the lists under Labels, and marking them read. */
final class LabeledEntriesControllerTest extends ApiTestCase
{
    use MutesEntries;
    use NamesLabels;
    use PersistsEntryCopies;

    private const string UNTIL = '2026-12-24T12:00:00+00:00';

    private KernelBrowser $client;
    private EntityManagerInterface $entityManager;
    private User $user;
    private Subscription $subscription;
    private Feed $feed;
    private Label $work;
    private Label $later;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->entityManager = $this->entityManager();
        $this->user = $this->factory()->create('labeled-entries@example.com');
        $this->feed = $this->persistFeed('https://labeled-entries.example/feed.xml');
        $this->subscription = $this->subscribe($this->user, $this->feed);
        $this->work = $this->labelNamed($this->user, 'Work');
        $this->later = $this->labelNamed($this->user, 'Later');
    }

    public function testUnreadLeavesTheReadPostsOutOfEveryLabelledList(): void
    {
        $read = $this->persistEntry($this->feed, 'read');
        $this->persistState($read, true);
        $unread = $this->persistEntry($this->feed, 'unread');
        $feedMarkedRead = $this->persistFeed('https://labeled-entries.example/marked-read.xml');
        $this->subscribe($this->user, $feedMarkedRead)->setMarkedReadUntil(new \DateTimeImmutable('2026-12-01'));
        $markedRead = $this->persistEntry($feedMarkedRead, 'read with its feed');
        $markedUnread = $this->persistEntry($feedMarkedRead, 'marked unread again');
        $this->persistState($markedUnread, false);
        $onlyLater = $this->persistEntry($this->feed, 'for later');
        $this->attachLabels($this->work, $read, $unread, $markedRead, $markedUnread);
        $this->attachLabels($this->later, $onlyLater);

        self::assertEqualsCanonicalizing(
            self::collectIds($read, $unread, $markedRead, $markedUnread, $onlyLater),
            $this->listIds('view=labeled'),
        );
        self::assertEqualsCanonicalizing(
            self::collectIds($unread, $markedUnread, $onlyLater),
            $this->listIds('view=labeled&unread=1'),
        );
        self::assertEqualsCanonicalizing(
            self::collectIds($unread, $markedUnread),
            $this->listIds('view=labeled&unread=1&label=' . $this->work->requireId()),
        );
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testAPostReadBetweenTwoPagesNeitherSkipsNorRepeatsAnother(bool $isOneLabel): void
    {
        $posts = [];
        foreach (range(1, 6) as $hour) {
            $post = $this->persistEntry($this->feed, 'post ' . $hour);
            $labeledAt = new \DateTimeImmutable(\sprintf('2026-12-24T%02d:00:00Z', 10 - $hour));
            $this->attachLabel($this->work, $post, $labeledAt);
            $this->attachLabel($this->later, $post, $labeledAt->modify('-1 day'));
            $posts[] = $post->requireId();
        }
        $this->patchState($posts[0], ['isHidden' => true]);
        $list = 'view=labeled&unread=1&limit=2' . ($isOneLabel ? '&label=' . $this->work->requireId() : '');
        $firstPage = $this->fetch($list);
        self::assertIsString($firstPage['nextCursor']);
        $this->patchState($posts[2], ['isHidden' => true]);

        $secondPage = $this->fetch($list . '&cursor=' . rawurlencode($firstPage['nextCursor']));
        self::assertIsString($secondPage['nextCursor']);
        $lastPage = $this->fetch($list . '&cursor=' . rawurlencode($secondPage['nextCursor']));

        self::assertSame([$posts[1], $posts[2]], self::collectListedIds($firstPage));
        self::assertSame([$posts[3], $posts[4]], self::collectListedIds($secondPage));
        self::assertSame([$posts[5]], self::collectListedIds($lastPage));
    }

    #[DataProvider('provideListsWithoutTheUnreadFilter')]
    public function testUnreadHasNoEffectOnTheOtherViews(string $view): void
    {
        $entry = $this->persistEntry($this->feed, 'read');
        $this->subscription->setMarkedReadUntil(new \DateTimeImmutable('2026-12-01'));
        $this->attachLabel($this->work, $entry);
        $this->entityManager->flush();
        $this->patchState($entry->requireId(), ['isFavorite' => true, 'isKept' => true, 'isViewed' => true]);

        self::assertSame([$entry->requireId()], $this->listIds($view . '&unread=1'));
    }

    /** @return iterable<string, array{string}> */
    public static function provideListsWithoutTheUnreadFilter(): iterable
    {
        foreach (['all', 'favorites', 'kept', 'viewed'] as $view) {
            yield $view => ['view=' . $view];
        }
    }

    /** @param \Closure(self): array{Entry, Entry} $persistCopies */
    #[DataProvider('provideCopiesOfOneArticle')]
    public function testReadingOneCopyTakesTheArticleOutOfTheUnreadLists(\Closure $persistCopies): void
    {
        [$copy, $otherCopy] = $persistCopies($this);
        $this->attachLabels($this->work, $copy, $otherCopy);
        self::assertSame([$copy->requireId()], $this->listIds('view=labeled&unread=1'));

        $this->patchState($copy->requireId(), ['isHidden' => true]);

        self::assertSame([], $this->listIds('view=labeled&unread=1'));
        self::assertSame([], $this->listIds('view=unread'));
        self::assertSame([$copy->requireId()], $this->listIds('view=labeled'));
    }

    /** @return iterable<string, array{\Closure(self): array{Entry, Entry}}> */
    public static function provideCopiesOfOneArticle(): iterable
    {
        yield 'one item' => [static fn (self $test): array => $test->persistItemCopies($test->user)];
        yield 'one address' => [static fn (self $test): array => $test->persistAddressCopies($test->user)];
    }

    public function testAReadCrossPostDoesNotLiftAnotherOneIntoTheUnreadLists(): void
    {
        [$first, $second] = $this->persistCrossPosts($this->user);
        $this->attachLabels($this->work, $first, $second);
        self::assertSame([$first->requireId()], $this->listIds('view=labeled&unread=1'));

        $this->patchState($first->requireId(), ['isHidden' => true]);

        self::assertSame([], $this->listIds('view=unread'));
        self::assertSame([], $this->listIds('view=labeled&unread=1'));
        self::assertSame([], $this->listIds('view=labeled&unread=1&label=' . $this->work->requireId()));
    }

    public function testMarkingEveryLabelMarksThePostsOfEachAndNoOther(): void
    {
        $forWork = $this->persistEntry($this->feed, 'work');
        $forLater = $this->persistEntry($this->feed, 'later');
        $markedUnread = $this->persistEntry($this->feed, 'marked unread again');
        $this->persistState($markedUnread, false);
        $unlabelled = $this->persistEntry($this->feed, 'no label');
        $this->attachLabels($this->work, $forWork, $markedUnread);
        $this->attachLabels($this->later, $forLater);

        $this->markRead('/api/entries/labeled/mark-read');

        self::assertSame([], $this->listIds('view=labeled&unread=1'));
        self::assertSame([$unlabelled->requireId()], $this->listIds('view=unread'));
        self::assertCount(3, $this->listIds('view=labeled'), 'the labels stay on');
    }

    public function testMarkingOneLabelLeavesTheOtherLabelsUnread(): void
    {
        $forWork = $this->persistEntry($this->feed, 'work');
        $forLater = $this->persistEntry($this->feed, 'later');
        $forBoth = $this->persistEntry($this->feed, 'both');
        $rule = $this->persistLabelingRule($this->work);
        $this->attachLabelByRule($this->work, $forWork, $rule);
        $this->attachLabelByRule($this->work, $forBoth, $rule);
        $this->attachLabels($this->later, $forLater, $forBoth);

        $this->markRead($this->buildMarkUri($this->work));

        self::assertSame([], $this->listIds('view=labeled&unread=1&label=' . $this->work->requireId()));
        self::assertSame([$forLater->requireId()], $this->listIds('view=labeled&unread=1'));
        self::assertSame([$forLater->requireId()], $this->listIds('view=unread'));
        self::assertSame(
            [
                [$forWork->requireId(), $rule->requireId()],
                [$forBoth->requireId(), $rule->requireId()],
            ],
            $this->findLabelRows($this->work),
        );
    }

    /** @param \Closure(self): array{Entry, Entry} $persistCopies */
    #[DataProvider('provideCopiesOfOneArticle')]
    #[DataProvider('provideCrossPosts')]
    public function testMarkingEmptiesAFolderThatHoldsCopies(\Closure $persistCopies): void
    {
        $copies = $persistCopies($this);
        $this->attachLabels($this->work, ...$copies);

        $this->markRead($this->buildMarkUri($this->work));

        self::assertSame([], $this->listIds('view=labeled&unread=1&label=' . $this->work->requireId()));
        self::assertSame(self::collectIds(...$copies), $this->findReadIds($this->user));
    }

    /** @return iterable<string, array{\Closure(self): array{Entry, Entry}}> */
    public static function provideCrossPosts(): iterable
    {
        yield 'one cross-post' => [static fn (self $test): array => $test->persistCrossPosts($test->user)];
    }

    public function testMarkingReachesACopyOfTheItemWithoutTheLabel(): void
    {
        [$labelled, $withoutLabel] = $this->persistItemCopies($this->user);
        $this->attachLabel($this->work, $labelled);

        $this->markRead($this->buildMarkUri($this->work));

        self::assertSame(self::collectIds($labelled, $withoutLabel), $this->findReadIds($this->user));
    }

    public function testAPostDatedAfterUntilStaysUnread(): void
    {
        $listed = $this->persistEntry($this->feed, 'listed');
        $datedAhead = $this->persistInNewFeed($this->user, 'https://labeled-entries.example/ahead.xml', null);
        $this->recordFetchedAt($datedAhead, '2026-11-28 10:00:00');
        $this->attachLabels($this->work, $listed, $datedAhead);

        $this->markRead('/api/entries/labeled/mark-read', $listed->getEffectiveDate()->format(\DATE_ATOM));

        self::assertSame([$datedAhead->requireId()], $this->listIds('view=labeled&unread=1'));
        self::assertSame([$listed->requireId()], $this->findReadIds($this->user));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testALatePostStaysUnreadThoughItsFeedDatesItBack(bool $isOneLabel): void
    {
        $listed = $this->persistEntry($this->feed, 'listed');
        $late = $this->persistEntry($this->feed, 'late');
        $this->attachLabels($this->work, $listed, $late);
        $this->recordFetchedAt($late, '2026-12-24 12:05:00');

        $this->markRead($isOneLabel ? $this->buildMarkUri($this->work) : '/api/entries/labeled/mark-read');

        self::assertSame([$late->requireId()], $this->listIds('view=labeled&unread=1'));
        self::assertSame([$listed->requireId()], $this->findReadIds($this->user));
    }

    public function testALateCopyIsReadWithTheListedOneOfItsItem(): void
    {
        [$listed, $late] = $this->persistItemCopies($this->user);
        $this->attachLabels($this->work, $listed, $late);
        $this->recordFetchedAt($late, '2026-12-24 12:05:00');

        $this->markRead($this->buildMarkUri($this->work));

        self::assertSame(self::collectIds($listed, $late), $this->findReadIds($this->user));
    }

    /** @param \Closure(self): array{Entry, Entry} $persistCopies */
    #[DataProvider('provideCopiesWithoutASharedItem')]
    public function testALateCopyWithoutTheListedOnesItemStaysUnread(\Closure $persistCopies): void
    {
        [$listed, $late] = $persistCopies($this);
        $this->attachLabels($this->work, $listed, $late);
        $this->recordFetchedAt($late, '2026-12-24 12:05:00');

        $this->markRead($this->buildMarkUri($this->work));

        self::assertSame([$listed->requireId()], $this->findReadIds($this->user));
    }

    /** @return iterable<string, array{\Closure(self): array{Entry, Entry}}> */
    public static function provideCopiesWithoutASharedItem(): iterable
    {
        yield 'one address' => [static fn (self $test): array => $test->persistAddressCopies($test->user)];
        yield from self::provideCrossPosts();
    }

    public function testMarkingLeavesThePostsNoFolderListsAlone(): void
    {
        $rule = $this->persistLabelingRule($this->work);
        $muted = $this->persistEntry($this->feed, 'muted');
        $this->muteEntry($this->user, $muted, $this->persistRule($this->user, RuleConditionKind::Words, 'muted'));
        $root = $this->persistEntry($this->feed, 'root');
        $followUp = $this->persistEntry($this->feed, 'follow-up');
        $followUp->setParent($root);
        $unfollowed = $this->persistEntry($this->persistFeed('https://labeled-entries.example/gone.xml'), 'gone');
        foreach ([$muted, $root, $followUp, $unfollowed] as $entry) {
            $this->attachLabelByRule($this->work, $entry, $rule);
        }

        $this->markRead('/api/entries/labeled/mark-read');
        $this->markRead($this->buildMarkUri($this->work));

        self::assertSame([$root->requireId()], $this->findReadIds($this->user));
    }

    public function testMarkingTouchesNoOtherReader(): void
    {
        $entry = $this->persistEntry($this->feed, 'shared feed');
        $this->attachLabel($this->work, $entry);
        [$stranger, $theirs] = $this->persistStrangerWithLabel($entry);
        $onlyTheirs = $this->persistEntry($this->feed, 'only theirs');
        $this->attachLabel($theirs, $onlyTheirs);

        $this->markRead('/api/entries/labeled/mark-read');

        self::assertSame([$entry->requireId()], $this->findReadIds($this->user));
        self::assertSame([], $this->findReadIds($stranger));
    }

    public function testAnotherReadersLabelIsNotFound(): void
    {
        $entry = $this->persistEntry($this->feed, 'shared feed');
        $this->attachLabel($this->work, $entry);
        [$stranger, $theirs] = $this->persistStrangerWithLabel($entry);

        $this->postUntil($this->buildMarkUri($theirs), self::UNTIL);

        $this->assertRejected($this->client, Response::HTTP_NOT_FOUND);
        self::assertSame([], $this->findReadIds($this->user));
        self::assertSame([], $this->findReadIds($stranger));
    }

    public function testMarkingWithoutAnInstantIsAValidationError(): void
    {
        $this->postJsonBody($this->client, '/api/entries/labeled/mark-read', [], $this->bearerFor($this->user));

        $this->assertRejected($this->client, Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    private function attachLabels(Label $label, Entry ...$entries): void
    {
        foreach ($entries as $entry) {
            $this->attachLabel($label, $entry);
        }
    }

    private function recordFetchedAt(Entry $entry, string $fetchedAt): void
    {
        $this->entityManager->createQuery(
            'UPDATE ' . Entry::class . ' entry SET entry.dates.createdAt = :fetchedAt WHERE entry = :entry',
        )->execute(['fetchedAt' => new \DateTimeImmutable($fetchedAt), 'entry' => $entry]);
    }

    private function persistState(Entry $entry, bool $isHidden): void
    {
        $state = new EntryState($this->user, $entry);
        if ($isHidden) {
            $state->hide(new \DateTimeImmutable('2026-12-20 10:00:00'));
        }
        $this->entityManager->persist($state);
        $this->entityManager->flush();
    }

    /** @return array{User, Label} a reader of the same feed whose label is on the entry too */
    private function persistStrangerWithLabel(Entry $entry): array
    {
        $stranger = $this->factory()->create('labeled-entries-stranger@example.com');
        $this->subscribe($stranger, $this->feed);
        $label = $this->labelNamed($stranger, 'Theirs');
        $this->attachLabel($label, $entry);

        return [$stranger, $label];
    }

    private function buildMarkUri(Label $label): string
    {
        return '/api/entries/labeled/' . $label->requireId() . '/mark-read';
    }

    private function markRead(string $uri, string $until = self::UNTIL): void
    {
        $this->postUntil($uri, $until);
        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
    }

    private function postUntil(string $uri, string $until): void
    {
        $this->postJsonBody($this->client, $uri, ['until' => $until], $this->bearerFor($this->user));
    }

    /** @param array<string, bool> $change */
    private function patchState(int $entryId, array $change): void
    {
        $this->client->request(
            'PATCH',
            '/api/entries/' . $entryId . '/state',
            server: $this->jsonBearerFor($this->user),
            content: json_encode($change, \JSON_THROW_ON_ERROR),
        );
        self::assertResponseIsSuccessful();
    }

    /** @return list<int> */
    private function listIds(string $list): array
    {
        return self::collectListedIds($this->fetch($list));
    }

    /** @return array<string, mixed> */
    private function fetch(string $list): array
    {
        $this->client->request('GET', '/api/entries?' . $list, server: $this->bearerFor($this->user));
        self::assertResponseIsSuccessful();

        return $this->payload($this->client);
    }

    /**
     * @param array<string, mixed> $page
     *
     * @return list<int>
     */
    private static function collectListedIds(array $page): array
    {
        self::assertIsArray($page['entries']);
        $ids = array_column($page['entries'], 'id');
        self::assertContainsOnlyInt($ids);

        return $ids;
    }

    /** @return list<int> */
    private static function collectIds(Entry ...$entries): array
    {
        return array_values(array_map(static fn (Entry $entry): int => $entry->requireId(), $entries));
    }

    /** @return list<int> */
    private function findReadIds(User $user): array
    {
        $states = self::getContainer()->get(EntryStateRepository::class);
        self::assertInstanceOf(EntryStateRepository::class, $states);

        return array_map(
            static fn (EntryState $state): int => $state->getEntry()->requireId(),
            $states->findBy(['user' => $user->requireId(), 'isHidden' => true], ['entry' => 'ASC']),
        );
    }
}
