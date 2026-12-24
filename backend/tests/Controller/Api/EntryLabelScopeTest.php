<?php

declare(strict_types=1);

namespace App\Tests\Controller\Api;

use App\Entity\Entry;
use App\Entity\EntryState;
use App\Entity\Feed;
use App\Entity\Label;
use App\Entity\MutedEntry;
use App\Entity\Rule;
use App\Entity\Subscription;
use App\Entity\User;
use App\Enum\RuleAction;
use App\Enum\RuleConditionKind;
use App\Tests\Support\ApiTestCase;
use App\Tests\Support\NamesLabels;
use App\Tests\Support\StateMarks;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\Response;

final class EntryLabelScopeTest extends ApiTestCase
{
    use NamesLabels;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
    }

    public function testALabelNarrowsTheFavorites(): void
    {
        [$headers, $work] = $this->seedThreeEntries('label-scope-favorites@example.com');

        self::assertSame(['a', 'c'], $this->listTitles($headers, 'view=favorites&label=' . $work->requireId()));
    }

    public function testALabelNarrowsTheKept(): void
    {
        [$headers, $work] = $this->seedThreeEntries('label-scope-kept@example.com');

        self::assertSame(['a'], $this->listTitles($headers, 'view=kept&label=' . $work->requireId()));
    }

    public function testUnlabeledListsTheKeptWithoutALabel(): void
    {
        [$headers] = $this->seedThreeEntries('label-scope-kept-unlabeled@example.com');

        self::assertSame(['b'], $this->listTitles($headers, 'view=kept&label=unlabeled'));
    }

    public function testUnlabeledFavoritesAreEmptyWhenEveryFavoriteHasALabel(): void
    {
        [$headers] = $this->seedThreeEntries('label-scope-favorites-unlabeled@example.com');

        self::assertSame([], $this->listTitles($headers, 'view=favorites&label=unlabeled'));
    }

    public function testALabelOnTheAllViewIsAValidationError(): void
    {
        [$headers, $work] = $this->seedThreeEntries('label-scope-all@example.com');

        $this->client->request('GET', '/api/entries?view=all&label=' . $work->requireId(), server: $headers);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        $body = $this->payload($this->client);
        self::assertSame('validation_error', $body['type']);
        self::assertSame(
            ['label' => ['A label needs view=favorites, view=kept or view=labeled.']],
            $body['errors'],
        );
    }

    public function testUnlabeledOnTheLabeledViewIsAValidationError(): void
    {
        [$headers] = $this->bearerAndUser('labeled-unlabeled@example.com');

        $this->client->request('GET', '/api/entries?view=labeled&label=unlabeled', server: $headers);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertResponseHeaderSame('Content-Type', 'application/problem+json');
        self::assertSame(
            ['label' => ['"unlabeled" needs view=favorites or view=kept.']],
            $this->payload($this->client)['errors'],
        );
    }

    public function testTheLabeledViewListsEachLabelledArticleOnceByItsLatestLabel(): void
    {
        [$headers] = $this->seedLabelledArticles('labeled-latest@example.com');

        self::assertSame(['c', 'b', 'a'], $this->listTitles($headers, 'view=labeled'));
        self::assertSame(['a', 'b', 'c'], $this->listTitles($headers, 'view=labeled&order=asc'));
    }

    public function testTheLabeledViewOfOneLabelSortsByWhenThatLabelWasAdded(): void
    {
        [$headers, $work] = $this->seedLabelledArticles('labeled-folder@example.com');
        $folder = 'view=labeled&label=' . $work->requireId();

        self::assertSame(['a', 'c'], $this->listTitles($headers, $folder));
        self::assertSame(['c', 'a'], $this->listTitles($headers, $folder . '&order=asc'));
    }

    public function testAnotherUsersLabelNeitherListsNorSortsTheLabeledView(): void
    {
        [$headers, $reader] = $this->bearerAndUser('labeled-reader@example.com');
        $stranger = $this->factory()->create('labeled-stranger@example.com');
        $feed = $this->subscribe($reader);
        $this->subscribeTo($feed, $stranger);
        $older = $this->entry($feed, 'older', '01');
        $newer = $this->entry($feed, 'newer', '02');
        $mine = $this->labelNamed($reader, 'Mine');
        $theirs = $this->labelNamed($stranger, 'Theirs');
        $this->attachLabel($mine, $older, new \DateTimeImmutable('2026-12-24T08:00:00Z'));
        $this->attachLabel($mine, $newer, new \DateTimeImmutable('2026-12-24T09:00:00Z'));
        $this->attachLabel($theirs, $older, new \DateTimeImmutable('2026-12-24T12:00:00Z'));
        $this->attachLabel($theirs, $this->entry($feed, 'only theirs', '03'));

        self::assertSame(['newer', 'older'], $this->listTitles($headers, 'view=labeled'));
        self::assertSame([], $this->listTitles($headers, 'view=labeled&label=' . $theirs->requireId()));
    }

    public function testALabelOnFavoritesKeepsTheOrderByFavoriteDate(): void
    {
        [$headers, $user] = $this->bearerAndUser('label-scope-favorite-order@example.com');
        $work = $this->labelNamed($user, 'Work');
        $feed = $this->subscribe($user);
        $favoritedLast = $this->entry($feed, 'favorited last', '03');
        $labelledLast = $this->entry($feed, 'labelled last', '01');
        $this->state($user, $favoritedLast, favorite: true, kept: false);
        $this->state($user, $labelledLast, favorite: true, kept: false);
        $this->attachLabel($work, $favoritedLast, new \DateTimeImmutable('2026-12-24T09:00:00Z'));
        $this->attachLabel($work, $labelledLast, new \DateTimeImmutable('2026-12-24T10:00:00Z'));

        self::assertSame(
            ['favorited last', 'labelled last'],
            $this->listTitles($headers, 'view=favorites&label=' . $work->requireId()),
        );
    }

    /** @param list<list<string>> $expectedPages */
    #[DataProvider('provideOrders')]
    public function testPagingWalksEveryArticleLabelledInTheSameSecondOnce(string $order, array $expectedPages): void
    {
        [$headers, $user] = $this->bearerAndUser('labeled-paging@example.com');
        $work = $this->labelNamed($user, 'Work');
        $feed = $this->subscribe($user);
        foreach (['p1', 'p2', 'p3', 'p4', 'p5'] as $title) {
            $this->attachLabel($work, $this->entry($feed, $title, '01'));
        }
        $pagedList = 'view=labeled&limit=2&order=' . $order;

        self::assertSame($expectedPages, $this->walkPages($headers, $pagedList));
        self::assertSame($expectedPages, $this->walkPages($headers, $pagedList . '&label=' . $work->requireId()));
    }

    /** @return iterable<string, array{string, list<list<string>>}> */
    public static function provideOrders(): iterable
    {
        yield 'newest first' => ['desc', [['p5', 'p4'], ['p3', 'p2'], ['p1']]];
        yield 'oldest first' => ['asc', [['p1', 'p2'], ['p3', 'p4'], ['p5']]];
    }

    public function testAMutedWordHidesNoLabelledArticle(): void
    {
        [$headers, $user] = $this->bearerAndUser('labeled-muted@example.com');
        $entry = $this->entry($this->subscribe($user), 'muted', '01');
        $this->attachLabel($this->labelNamed($user, 'Work'), $entry);
        $mutedAt = new \DateTimeImmutable('2026-12-24T11:00:00Z');
        $rule = new Rule($user, RuleAction::Mute, RuleConditionKind::Words, 'muted', 'muted', $mutedAt);
        $this->entityManager()->persist($rule);
        $this->entityManager()->persist(new MutedEntry($user, $entry, $rule, $mutedAt));
        $this->entityManager()->flush();

        self::assertSame(['muted'], $this->listTitles($headers, 'view=labeled'));
    }

    public function testAnotherUsersLabelListsNothing(): void
    {
        [$headers] = $this->seedThreeEntries('label-scope-own@example.com');
        [, $foreignWork] = $this->seedThreeEntries('label-scope-stranger@example.com');

        self::assertSame([], $this->listTitles($headers, 'view=favorites&label=' . $foreignWork->requireId()));
    }

    public function testAnotherUsersLabelOnTheSameEntryDoesNotHideItFromUnlabeled(): void
    {
        [$headers, , $entryB] = $this->seedThreeEntries('label-scope-shared-feed@example.com');
        $stranger = $this->factory()->create('label-scope-shared-stranger@example.com');
        $this->attachLabel($this->labelNamed($stranger, 'Theirs'), $entryB);

        self::assertSame(['b'], $this->listTitles($headers, 'view=kept&label=unlabeled'));
    }

    public function testCursorPagingWalksEveryLabeledFavorite(): void
    {
        [$headers, $user] = $this->bearerAndUser('label-scope-paging@example.com');
        $work = $this->labelNamed($user, 'Work');
        $feed = $this->subscribe($user);
        foreach (['p1' => '03', 'p2' => '02', 'p3' => '01'] as $title => $day) {
            $entry = $this->entry($feed, $title, $day);
            $this->state($user, $entry, favorite: true, kept: false);
            $this->attachLabel($work, $entry);
        }

        $firstPageQuery = 'view=favorites&limit=2&label=' . $work->requireId();
        $this->client->request('GET', '/api/entries?' . $firstPageQuery, server: $headers);
        $firstPage = $this->payload($this->client);
        self::assertSame(['p1', 'p2'], $this->collectTitles($firstPage));
        self::assertIsString($firstPage['nextCursor']);

        $nextPageQuery = $firstPageQuery . '&cursor=' . urlencode($firstPage['nextCursor']);
        self::assertSame(['p3'], $this->listTitles($headers, $nextPageQuery));
    }

    /**
     * A, B, C as in the label counts test: A favorite and kept with Work, B kept without a label, C favorite with Work.
     *
     * @return array{array<string, string>, Label, Entry}
     */
    private function seedThreeEntries(string $email): array
    {
        [$headers, $user] = $this->bearerAndUser($email);
        $work = $this->labelNamed($user, 'Work');
        $feed = $this->subscribe($user);
        $entryA = $this->entry($feed, 'a', '03');
        $entryB = $this->entry($feed, 'b', '02');
        $entryC = $this->entry($feed, 'c', '01');
        $this->state($user, $entryA, favorite: true, kept: true);
        $this->state($user, $entryB, favorite: false, kept: true);
        $this->state($user, $entryC, favorite: true, kept: false);
        $this->attachLabel($work, $entryA);
        $this->attachLabel($work, $entryC);

        return [$headers, $work, $entryB];
    }

    /**
     * A with Work, B with Later and C with both: Later as the newest label of all, Work as the oldest.
     *
     * @return array{array<string, string>, Label}
     */
    private function seedLabelledArticles(string $email): array
    {
        [$headers, $user] = $this->bearerAndUser($email);
        $work = $this->labelNamed($user, 'Work');
        $later = $this->labelNamed($user, 'Later');
        $feed = $this->subscribe($user);
        $entryC = $this->entry($feed, 'c', '01');
        $this->attachLabel($work, $this->entry($feed, 'a', '03'), new \DateTimeImmutable('2026-12-24T10:00:00Z'));
        $this->attachLabel($later, $this->entry($feed, 'b', '02'), new \DateTimeImmutable('2026-12-24T11:00:00Z'));
        $this->attachLabel($work, $entryC, new \DateTimeImmutable('2026-12-24T09:00:00Z'));
        $this->attachLabel($later, $entryC, new \DateTimeImmutable('2026-12-24T12:00:00Z'));
        $labelledByAStranger = $this->entry($feed, 'stranger', '04');
        $stranger = $this->factory()->create('stranger-' . $email);
        $this->attachLabel($this->labelNamed($stranger, 'Theirs'), $labelledByAStranger);
        $this->entry($feed, 'plain', '05');

        return [$headers, $work];
    }

    /**
     * @param array<string, string> $headers
     *
     * @return list<list<string>> the titles of each page until no cursor is left
     */
    private function walkPages(array $headers, string $queryString): array
    {
        $pages = [];
        $cursorParameter = '';
        do {
            $this->client->request('GET', '/api/entries?' . $queryString . $cursorParameter, server: $headers);
            self::assertResponseIsSuccessful();
            $body = $this->payload($this->client);
            $pages[] = $this->collectTitles($body);
            $nextCursor = $body['nextCursor'];
            $cursorParameter = \is_string($nextCursor) ? '&cursor=' . urlencode($nextCursor) : '';
        } while ($cursorParameter !== '' && \count($pages) < 5);

        return $pages;
    }

    /**
     * @param array<string, string> $headers
     *
     * @return list<string>
     */
    private function listTitles(array $headers, string $queryString): array
    {
        $this->client->request('GET', '/api/entries?' . $queryString, server: $headers);
        self::assertResponseIsSuccessful();

        return $this->collectTitles($this->payload($this->client));
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return list<string>
     */
    private function collectTitles(array $body): array
    {
        $entries = $body['entries'];
        self::assertIsArray($entries);

        return array_map(static function (mixed $entry): string {
            self::assertIsArray($entry);
            self::assertIsString($entry['title']);

            return $entry['title'];
        }, array_values($entries));
    }

    private function subscribe(User $user): Feed
    {
        $feed = new Feed('https://label-scope.example/' . uniqid('', true) . '.xml');
        $this->entityManager()->persist($feed);
        $this->subscribeTo($feed, $user);

        return $feed;
    }

    private function subscribeTo(Feed $feed, User $user): void
    {
        $this->entityManager()->persist(new Subscription($user, $feed, new \DateTimeImmutable('2026-07-01T00:00:00Z')));
        $this->entityManager()->flush();
    }

    private function entry(Feed $feed, string $title, string $day): Entry
    {
        $moment = new \DateTimeImmutable('2026-07-' . $day . 'T00:00:00Z');
        $guid = uniqid($title, true);
        $entry = new Entry($feed, $guid, 'https://label-scope.example/' . $guid, $title, $moment, $moment);
        $this->entityManager()->persist($entry);
        $this->entityManager()->flush();

        return $entry;
    }

    private function state(User $user, Entry $entry, bool $favorite, bool $kept): void
    {
        $state = new EntryState($user, $entry);
        if ($favorite) {
            StateMarks::markFavorite($state, $entry->getEffectiveDate());
        }
        if ($kept) {
            StateMarks::markKept($state, $entry->getEffectiveDate());
        }
        $this->entityManager()->persist($state);
        $this->entityManager()->flush();
    }
}
