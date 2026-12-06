<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Entity\Entry;
use App\Entity\EntryState;
use App\Entity\EntryTranscript;
use App\Entity\Feed;
use App\Entity\InclusionChange;
use App\Entity\Subscription;
use App\Entity\TranscriptParagraph;
use App\Entity\User;
use App\Enum\ListOrder;
use App\Enum\TranscriptFormat;
use App\Pagination\EntryCursor;
use App\Repository\DateOrderedPage;
use App\Repository\DuplicateCollapseDql;
use App\Repository\EntryDuplicateAttacher;
use App\Repository\EntryListRepository;
use App\Repository\EntryListRowHydrator;
use App\Repository\EntryProjection;
use App\Repository\EntryScopePredicates;
use App\Repository\EntrySearchQuery;
use App\Repository\SearchTermsPredicateBuilder;
use App\Repository\SubscriptionScopeRepository;
use App\Service\Library\Search\Model\SearchTermsModel;
use App\Tests\DbTestCase;
use App\Tests\Support\QueryRecorder;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\DataProvider;

/** The database search over title, summary and transcript text, ignoring case and accents on either engine. */
final class EntrySearchTest extends DbTestCase
{
    /** klimaAcrossEverySource() puts seven roots in the reader's scope. */
    private const int FIXTURE_SCOPE = 7;

    private User $user;
    private Feed $feed;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = new User('reader@example.com', new \DateTimeImmutable('2026-07-01T00:00:00Z'));
        $this->entityManager->persist($this->user);

        $this->feed = new Feed('https://example.com/feed.xml');
        $this->feed->setTitle('Example');
        $this->entityManager->persist($this->feed);

        $this->entityManager->persist(
            new Subscription($this->user, $this->feed, new \DateTimeImmutable('2026-07-01T00:00:00Z')),
        );

        $this->entityManager->flush();
    }

    private function entry(
        string $guid,
        string $title,
        ?string $summary = null,
        string $effectiveDate = '2026-07-10T00:00:00Z',
    ): Entry {
        return $this->entryIn($this->feed, $guid, $title, $summary, $effectiveDate);
    }

    private function entryIn(Feed $feed, string $guid, string $title, ?string $summary, string $effectiveDate): Entry
    {
        $entry = new Entry(
            $feed,
            $guid,
            'https://example.com/' . $guid,
            $title,
            new \DateTimeImmutable('2026-07-01T00:00:00Z'),
            new \DateTimeImmutable($effectiveDate),
        );
        $entry->recordText($entry->getText()->withSummary($summary));
        $this->entityManager->persist($entry);
        $this->entityManager->flush();

        return $entry;
    }

    private function repository(): EntryListRepository
    {
        $repository = self::getContainer()->get(EntryListRepository::class);
        self::assertInstanceOf(EntryListRepository::class, $repository);

        return $repository;
    }

    /**
     * A repository whose search walks in date order once the reader's scope holds more than $plainScopeLimit roots, so
     * both plans run over a handful of fixture rows.
     */
    private function repositoryScopedAt(int $plainScopeLimit): EntryListRepository
    {
        $container = self::getContainer();
        /** @var ManagerRegistry $registry */
        $registry = $container->get(ManagerRegistry::class);
        /** @var EntryListRowHydrator $hydrator */
        $hydrator = $container->get(EntryListRowHydrator::class);
        /** @var SearchTermsPredicateBuilder $termsPredicateBuilder */
        $termsPredicateBuilder = $container->get(SearchTermsPredicateBuilder::class);
        /** @var EntryScopePredicates $scope */
        $scope = $container->get(EntryScopePredicates::class);
        /** @var DuplicateCollapseDql $collapse */
        $collapse = $container->get(DuplicateCollapseDql::class);
        /** @var EntryProjection $projection */
        $projection = $container->get(EntryProjection::class);
        /** @var SubscriptionScopeRepository $subscriptionScopes */
        $subscriptionScopes = $container->get(SubscriptionScopeRepository::class);
        /** @var EntryDuplicateAttacher $duplicates */
        $duplicates = $container->get(EntryDuplicateAttacher::class);

        return new EntryListRepository(
            $registry,
            $hydrator,
            $termsPredicateBuilder,
            $scope,
            $collapse,
            new DateOrderedPage(plainScopeLimit: $plainScopeLimit),
            $projection,
            $subscriptionScopes,
            $duplicates,
        );
    }

    /**
     * A sparse reader's scope stays below the limit and keeps the plain plan; a dense one reaches it and is walked.
     *
     * @return iterable<string, array{int}>
     */
    public static function bothPlans(): iterable
    {
        yield 'plain' => [self::FIXTURE_SCOPE];
        yield 'date-ordered walk' => [self::FIXTURE_SCOPE - 1];
    }

    /** @return list<string> the guids a search query returned, in order */
    private function collectGuids(EntrySearchQuery $query): array
    {
        $rows = $this->repository()->searchForUser($query);

        return array_map(static fn ($row) => $row->entry->getGuid(), $rows);
    }

    /** @return list<string> the guids the search returned, in order */
    private function search(string $input, ?EntryCursor $cursor = null, int $limit = 50): array
    {
        return $this->collectGuids(new EntrySearchQuery(
            userId: $this->user->requireId(),
            terms: SearchTermsModel::fromInput($input),
            cursor: $cursor,
            limit: $limit,
        ));
    }

    /** @return list<string> the unread guids the search returned, in order */
    private function unreadSearch(string $input, ?EntryCursor $cursor = null, int $limit = 50): array
    {
        return $this->collectGuids(new EntrySearchQuery(
            userId: $this->user->requireId(),
            terms: SearchTermsModel::fromInput($input),
            cursor: $cursor,
            limit: $limit,
            unread: true,
        ));
    }

    /** @return list<string> the guids an oldest-first search returned, in order */
    private function oldestFirstSearch(string $input, ?EntryCursor $cursor = null): array
    {
        return $this->collectGuids(new EntrySearchQuery(
            userId: $this->user->requireId(),
            terms: SearchTermsModel::fromInput($input),
            cursor: $cursor,
            order: ListOrder::OldestFirst,
        ));
    }

    /**
     * Every page a search walks, each as its guids, following the keyset cursor from each page's last row.
     *
     * @param \Closure(?EntryCursor): EntrySearchQuery $queryFrom
     *
     * @return list<list<string>>
     */
    private function collectPages(EntryListRepository $repository, \Closure $queryFrom): array
    {
        $pages = [];
        $cursor = null;
        do {
            $rows = $repository->searchForUser($queryFrom($cursor));
            $pages[] = array_map(static fn ($row): string => $row->entry->getGuid(), $rows);
            $last = end($rows);
            $cursor = $last === false
                ? null
                : new EntryCursor($last->entry->getEffectiveDate(), $last->entry->requireId());
        } while ($cursor !== null);

        return $pages;
    }

    /** @return \Closure(?EntryCursor): EntrySearchQuery */
    private function pagedBy(string $input, bool $unread = false, ListOrder $order = ListOrder::NewestFirst): \Closure
    {
        return fn (?EntryCursor $cursor): EntrySearchQuery => new EntrySearchQuery(
            userId: $this->user->requireId(),
            terms: SearchTermsModel::fromInput($input),
            cursor: $cursor,
            limit: 2,
            unread: $unread,
            order: $order,
        );
    }

    /**
     * Matches in the title, the summary and a transcript, across two subscribed feeds, with a tie on the date, a read
     * match, a substring-only match and a match in a feed the reader does not follow.
     *
     * @return Subscription the reader's subscription to the second feed
     */
    private function klimaAcrossEverySource(): Subscription
    {
        $second = new Feed('https://second.example.com/feed.xml');
        $this->entityManager->persist($second);
        $secondSubscription = new Subscription($this->user, $second, new \DateTimeImmutable('2026-07-01T00:00:00Z'));
        $this->entityManager->persist($secondSubscription);
        $unfollowed = new Feed('https://unfollowed.example.com/feed.xml');
        $this->entityManager->persist($unfollowed);

        $this->entry('unrelated', 'Cooking tips', null, '2026-07-15T00:00:00Z');
        $this->entryIn($unfollowed, 'unfollowed', 'Klima elsewhere', null, '2026-07-16T00:00:00Z');
        $this->entry('title', 'Klima heute', null, '2026-07-14T00:00:00Z');
        $episode = $this->entry('transcript', 'Episode', 'Nothing relevant', '2026-07-13T00:00:00Z');
        $this->transcribed($episode, 'Wir reden über Klima.');
        $this->entryIn($second, 'summary-tie-a', 'Notes', 'Das Klima kippt', '2026-07-12T00:00:00Z');
        $this->entry('substring-tie-b', 'More', 'Der Klimawandel', '2026-07-12T00:00:00Z');
        $read = new EntryState($this->user, $this->entry('read', 'Klima gelesen', null, '2026-07-11T00:00:00Z'));
        $read->hide(new \DateTimeImmutable('2026-07-01 09:00:00'));
        $this->entityManager->persist($read);
        $this->entryIn($second, 'oldest', 'Altes Klima', null, '2026-07-10T00:00:00Z');
        $this->entityManager->flush();

        return $secondSubscription;
    }

    #[DataProvider('bothPlans')]
    public function testEveryPageOfASubstringSearchKeepsItsRowsAndOrder(int $plainScopeLimit): void
    {
        $this->klimaAcrossEverySource();

        self::assertSame(
            [['title', 'transcript'], ['substring-tie-b', 'summary-tie-a'], ['read', 'oldest'], []],
            $this->collectPages($this->repositoryScopedAt($plainScopeLimit), $this->pagedBy('klima')),
        );
    }

    #[DataProvider('bothPlans')]
    public function testEveryPageOfAnOldestFirstSearchKeepsItsRowsAndOrder(int $plainScopeLimit): void
    {
        $this->klimaAcrossEverySource();

        self::assertSame(
            [['oldest', 'read'], ['summary-tie-a', 'substring-tie-b'], ['transcript', 'title'], []],
            $this->collectPages(
                $this->repositoryScopedAt($plainScopeLimit),
                $this->pagedBy('klima', order: ListOrder::OldestFirst),
            ),
        );
    }

    #[DataProvider('bothPlans')]
    public function testEveryPageOfAnUnreadSearchKeepsItsRowsAndOrder(int $plainScopeLimit): void
    {
        $this->klimaAcrossEverySource();

        self::assertSame(
            [['title', 'transcript'], ['substring-tie-b', 'summary-tie-a'], ['oldest'], []],
            $this->collectPages($this->repositoryScopedAt($plainScopeLimit), $this->pagedBy('klima', unread: true)),
        );
    }

    #[DataProvider('bothPlans')]
    public function testEveryPageOfAWholeWordSearchKeepsItsRowsAndOrder(int $plainScopeLimit): void
    {
        $this->klimaAcrossEverySource();

        self::assertSame(
            [['title', 'transcript'], ['summary-tie-a', 'read'], ['oldest'], []],
            $this->collectPages($this->repositoryScopedAt($plainScopeLimit), $this->pagedBy('Klima ')),
        );
    }

    /**
     * The rows are the same with or without the date-ordered walk (bothPlans), so this looks at the wire: only the page
     * query carries the bare JOIN_PREFIX hint; a duplicate lookup carries its own index hint.
     *
     * @return list<string>
     */
    private function walkedQueries(EntryListRepository $repository): array
    {
        /** @var QueryRecorder $recorder */
        $recorder = self::getContainer()->get(QueryRecorder::SERVICE_ID);
        $recorder->reset();
        $terms = SearchTermsModel::fromInput('klima');
        $repository->searchForUser(new EntrySearchQuery($this->user->requireId(), $terms));

        return array_values(array_filter(
            $recorder->queries(),
            static fn (string $sql): bool => preg_match('#^SELECT /\*\+ JOIN_PREFIX\(\w+\) \*/ #', $sql) === 1,
        ));
    }

    public function testADenseReadersSearchWalksTheEntriesInDateOrder(): void
    {
        $this->skipUnlessMySql();
        $this->klimaAcrossEverySource();

        $walked = $this->walkedQueries($this->repositoryScopedAt(self::FIXTURE_SCOPE - 1));

        self::assertCount(1, $walked);
        self::assertStringContainsString('ORDER BY', $walked[0]);
    }

    public function testASparseReadersSearchKeepsThePlainPlan(): void
    {
        $this->klimaAcrossEverySource();

        self::assertSame([], $this->walkedQueries($this->repositoryScopedAt(self::FIXTURE_SCOPE)));
    }

    public function testAFeedLeftOutOfAllItemsStillCountsTowardsTheWalk(): void
    {
        $this->skipUnlessMySql();
        $this->klimaAcrossEverySource()->changeInclusions(new InclusionChange(allItems: false));
        $this->entityManager->flush();

        $walked = $this->walkedQueries($this->repositoryScopedAt(self::FIXTURE_SCOPE - 1));

        self::assertCount(1, $walked);
    }

    public function testSearchOnSqliteRunsNoScopeProbe(): void
    {
        $this->skipUnlessSqlite();
        $this->klimaAcrossEverySource();
        /** @var QueryRecorder $recorder */
        $recorder = self::getContainer()->get(QueryRecorder::SERVICE_ID);
        $recorder->reset();

        $this->repositoryScopedAt(self::FIXTURE_SCOPE - 1)->searchForUser(
            new EntrySearchQuery($this->user->requireId(), SearchTermsModel::fromInput('klima')),
        );

        $probes = array_filter($recorder->queries(), static fn (string $sql): bool => str_contains($sql, ' OFFSET '));
        self::assertSame([], array_values($probes));
    }

    public function testAReaderBelowTheProductionLimitKeepsThePlainPlan(): void
    {
        $this->klimaAcrossEverySource();

        self::assertSame([], $this->walkedQueries($this->repository()));
    }

    private function transcribed(Entry $entry, string $searchText): void
    {
        $transcript = new EntryTranscript($entry, 'https://example.com/t.vtt', TranscriptFormat::Vtt, null);
        $transcript->fill([new TranscriptParagraph(null, null, $searchText)], $searchText);
        $this->entityManager->persist($transcript);
        $this->entityManager->flush();
    }

    private function queuedTranscript(Entry $entry): void
    {
        $this->entityManager->persist(
            new EntryTranscript($entry, 'https://example.com/t.vtt', TranscriptFormat::Vtt, null),
        );
        $this->entityManager->flush();
    }

    private function episodeSaidZwiebelring(): void
    {
        $this->transcribed($this->entry('spoken', 'Episode one', 'Nothing relevant'), 'Ann: Ein Zwiebelring, bitte.');
        $this->queuedTranscript($this->entry('queued', 'Episode two', 'Nothing relevant'));
    }

    public function testASubstringMatchesTranscriptText(): void
    {
        $this->episodeSaidZwiebelring();

        self::assertSame(['spoken'], $this->search('wiebel'));
    }

    public function testAWholeWordMatchesTranscriptText(): void
    {
        $this->episodeSaidZwiebelring();

        self::assertSame(['spoken'], $this->search('Zwiebelring '));
    }

    public function testAWholeWordRejectsAPartOfATranscriptWord(): void
    {
        $this->episodeSaidZwiebelring();

        self::assertSame([], $this->search('Zwiebel '));
    }

    public function testEveryTermMayMatchInTheTranscript(): void
    {
        $this->episodeSaidZwiebelring();

        self::assertSame(['spoken'], $this->search('Zwiebelring Ann'));
        self::assertSame(['spoken'], $this->search('Zwiebelring Ann '));
    }

    public function testATermMissingFromTheTranscriptRejectsTheEntry(): void
    {
        $this->episodeSaidZwiebelring();

        self::assertSame([], $this->search('Zwiebelring Nothere'));
    }

    public function testATitleMatchStillFindsAnEntryWithoutATranscriptRow(): void
    {
        $this->episodeSaidZwiebelring();
        $this->entry('plain', 'Zwiebelring in the title');

        self::assertEqualsCanonicalizing(['spoken', 'plain'], $this->search('Zwiebelring'));
    }

    public function testMatchesTheTitle(): void
    {
        $this->entry('hit', 'Angular 20 ships');
        $this->entry('miss', 'Something else');

        self::assertSame(['hit'], $this->search('angular'));
    }

    public function testMatchesTheSummary(): void
    {
        $this->entry('hit', 'Untitled', 'A walk through angular signals');
        $this->entry('miss', 'Untitled', 'A walk through something else');

        self::assertSame(['hit'], $this->search('angular'));
    }

    public function testIgnoresCaseForAnAsciiTerm(): void
    {
        $this->entry('hit', 'ANGULAR ships');

        self::assertSame(['hit'], $this->search('angular'));
    }

    public function testIgnoresCaseForAnUmlautTerm(): void
    {
        $this->entry('title', 'ÄRGER im Büro');
        $this->entry('summary', 'Untitled', 'Viel Ärger heute');
        $this->entry('miss', 'Nothing here');

        self::assertEqualsCanonicalizing(['title', 'summary'], $this->search('ärger'));
    }

    public function testIgnoresCaseForATermWithoutAsciiLetters(): void
    {
        $this->entry('hit', 'ΑΘΗΝΑ heute');
        $this->entry('miss', 'Berlin heute');

        self::assertSame(['hit'], $this->search('αθηνα'));
    }

    public function testIgnoresCaseForAnUmlautWholeWord(): void
    {
        $this->entry('hit', 'Viel Ärger heute');
        $this->entry('miss', 'Ärgernis heute');

        self::assertSame(['hit'], $this->search('ärger '));
    }

    public function testIgnoresCaseForAnUmlautInTheTranscript(): void
    {
        $this->transcribed($this->entry('spoken', 'Episode one', 'Nothing relevant'), 'Ann: Über den Fluss.');

        self::assertSame(['spoken'], $this->search('über den '));
    }

    public function testIgnoresAccentsEitherWay(): void
    {
        $this->entry('accented', 'Ein Café in Zürich');
        $this->entry('plain', 'Cafe culture');
        $this->entry('miss', 'Nothing here');

        self::assertEqualsCanonicalizing(['accented', 'plain'], $this->search('cafe'));
        self::assertEqualsCanonicalizing(['accented', 'plain'], $this->search('CAFÉ'));
    }

    public function testIgnoresAccentsInAWholeWord(): void
    {
        $this->entry('hit', 'Ein Café heute');
        $this->entry('miss', 'Cafeteria heute');

        self::assertSame(['hit'], $this->search('cafe '));
    }

    public function testIgnoresAccentsInTheTranscript(): void
    {
        $this->transcribed($this->entry('spoken', 'Episode one', 'Nothing relevant'), 'Ann: Über den Fluss.');

        self::assertSame(['spoken'], $this->search('uber den '));
        self::assertSame(['spoken'], $this->search('"uber den fluss"'));
    }

    public function testATermTooShortForTheIndexStillIgnoresCaseAndAccents(): void
    {
        $this->entry('hit', 'ÖL-Preis steigt');
        $this->entry('miss', 'Preis fällt');

        self::assertSame(['hit'], $this->search('ol preis'));
    }

    public function testRequiresEveryTermToMatch(): void
    {
        $this->entry('both', 'Angular signals explained');
        $this->entry('one', 'Angular routing explained');

        self::assertSame(['both'], $this->search('angular signals'));
    }

    public function testEachTermIsBoundToItsOwnParameter(): void
    {
        // Neither entry carries both terms, so nothing matches. Terms sharing one bound parameter would all take the
        // last term's value, and the entry matching only that term would come back.
        $this->entry('first-term-only', 'Angular explained');
        $this->entry('second-term-only', 'Signals explained');

        self::assertSame([], $this->search('angular signals'));
    }

    public function testMatchesTermsAcrossTitleAndSummary(): void
    {
        $this->entry('split', 'Angular 20 ships', 'The whole story about signals');

        self::assertSame(['split'], $this->search('angular signals'));
    }

    public function testSkipsEntriesInFeedsTheUserDoesNotSubscribeTo(): void
    {
        $other = new Feed('https://other.example.com/feed.xml');
        $this->entityManager->persist($other);
        $foreign = new Entry(
            $other,
            'foreign',
            'https://other.example.com/foreign',
            'Angular elsewhere',
            new \DateTimeImmutable('2026-07-01T00:00:00Z'),
            new \DateTimeImmutable('2026-07-10T00:00:00Z'),
        );
        $this->entityManager->persist($foreign);
        $this->entityManager->flush();

        self::assertSame([], $this->search('angular'));
    }

    public function testReturnsNewestFirst(): void
    {
        $this->entry('older', 'Angular one', null, '2026-07-10T00:00:00Z');
        $this->entry('newer', 'Angular two', null, '2026-07-12T00:00:00Z');

        self::assertSame(['newer', 'older'], $this->search('angular'));
    }

    public function testPagesWithTheKeysetCursor(): void
    {
        $this->entry('older', 'Angular one', null, '2026-07-10T00:00:00Z');
        $newer = $this->entry('newer', 'Angular two', null, '2026-07-12T00:00:00Z');

        $cursor = new EntryCursor($newer->getEffectiveDate(), $newer->requireId());

        self::assertSame(['older'], $this->search('angular', $cursor));
    }

    public function testReturnsOldestFirstWhenAsked(): void
    {
        $this->entry('newer', 'Angular two', null, '2026-07-12T00:00:00Z');
        $this->entry('older-lower-id', 'Angular one', null, '2026-07-10T00:00:00Z');
        $this->entry('older-higher-id', 'Angular one', null, '2026-07-10T00:00:00Z');

        self::assertSame(
            ['older-lower-id', 'older-higher-id', 'newer'],
            $this->oldestFirstSearch('angular'),
        );
    }

    public function testPagesOldestFirstWithTheKeysetCursor(): void
    {
        $older = $this->entry('older', 'Angular one', null, '2026-07-10T00:00:00Z');
        $this->entry('older-tied-a', 'Angular one', null, '2026-07-10T00:00:00Z');
        $this->entry('older-tied-b', 'Angular one', null, '2026-07-10T00:00:00Z');
        $this->entry('newer', 'Angular two', null, '2026-07-12T00:00:00Z');

        $cursor = new EntryCursor($older->getEffectiveDate(), $older->requireId());

        self::assertSame(
            ['older-tied-a', 'older-tied-b', 'newer'],
            $this->oldestFirstSearch('angular', $cursor),
        );
    }

    public function testUnreadSearchAppliesKeysetPaginationAfterFilteringReadMatches(): void
    {
        $this->entry('older', 'Angular one', null, '2026-07-10T00:00:00Z');
        $middle = $this->entry('middle', 'Angular two', null, '2026-07-11T00:00:00Z');
        $newer = $this->entry('newer', 'Angular three', null, '2026-07-12T00:00:00Z');
        $read = new EntryState($this->user, $newer);
        $read->hide(new \DateTimeImmutable('2026-07-01 09:00:00'));
        $this->entityManager->persist($read);
        $this->entityManager->flush();

        self::assertSame(['middle'], $this->unreadSearch('angular', limit: 1));
        $cursor = new EntryCursor($middle->getEffectiveDate(), $middle->requireId());
        self::assertSame(['older'], $this->unreadSearch('angular', $cursor, 1));
    }

    public function testHonoursTheLimit(): void
    {
        $this->entry('older', 'Angular one', null, '2026-07-10T00:00:00Z');
        $this->entry('newer', 'Angular two', null, '2026-07-12T00:00:00Z');

        self::assertSame(['newer'], $this->search('angular', null, 1));
    }

    public function testClampsALimitOfZeroToOneRow(): void
    {
        // EntrySearchQuery clamps 0 to 1; an untouched 0 would reach setMaxResults() and return no rows.
        $this->entry('older', 'Angular one', null, '2026-07-10T00:00:00Z');
        $this->entry('newer', 'Angular two', null, '2026-07-12T00:00:00Z');

        self::assertSame(['newer'], $this->search('angular', null, 0));
    }

    public function testTreatsAPercentSignAsAPlainCharacter(): void
    {
        $this->entry('literal', 'Inflation hits 100% this year');
        $this->entry('wildcard', 'Nothing to do with numbers');

        self::assertSame(['literal'], $this->search('100%'));
    }

    public function testTreatsAnUnderscoreAsAPlainCharacter(): void
    {
        $this->entry('literal', 'The snake_case debate');
        $this->entry('wildcard', 'The snakeXcase debate');

        self::assertSame(['literal'], $this->search('snake_case'));
    }

    public function testATrailingSpaceMatchesTheWholeWordOnItsOwn(): void
    {
        $this->entry('plain', 'punk');

        self::assertSame(['plain'], $this->search('punk '));
    }

    public function testATrailingSpaceMatchesTheWordAtTheStartOfTheTitle(): void
    {
        $this->entry('leading', 'Punk rock is back');

        self::assertSame(['leading'], $this->search('punk '));
    }

    // A whole-word match turns the haystack's punctuation into spaces, so the term must be normalized the same way;
    // German prose makes a hyphenated term the common case.
    public function testATrailingSpaceMatchesAHyphenatedTerm(): void
    {
        $this->entry('hyphen', 'Die neue E-Mail-Adresse ist da');

        self::assertSame(['hyphen'], $this->search('E-Mail '));
    }

    public function testATrailingSpaceMatchesATermCarryingASlash(): void
    {
        $this->entry('slash', 'The TCP/IP stack explained');

        self::assertSame(['slash'], $this->search('TCP/IP '));
    }

    public function testAHyphenatedTermMatchesTheSameWordWrittenWithAnEnDash(): void
    {
        // Both normalize to "E Mail", so both match. It is also why a punctuated term skips the cheap "%term%"
        // prefilter: "E-Mail" is not a raw substring of "E–Mail".
        $this->entry('endash', 'Die neue E–Mail kam an');

        self::assertSame(['endash'], $this->search('E-Mail '));
    }

    public function testAHyphenatedTermStillDoesNotMatchAWordItOnlyStarts(): void
    {
        // Normalizing the term must not have widened whole-word mode back into
        // substring mode: "E-Mail" normalizes to "E Mail", which must not be
        // found inside "E-Mailadresse" ("E Mailadresse").
        $this->entry('miss', 'Die E-Mailadresse fehlt');

        self::assertSame([], $this->search('E-Mail '));
    }

    public function testATrailingSpaceMatchesTheWordFollowedByAComma(): void
    {
        $this->entry('comma', 'punk, and proud of it');

        self::assertSame(['comma'], $this->search('punk '));
    }

    public function testATrailingSpaceMatchesTheWordInsideParentheses(): void
    {
        $this->entry('parens', 'A genre (punk) explained');

        self::assertSame(['parens'], $this->search('punk '));
    }

    public function testATrailingSpaceDoesNotMatchAWordItOnlyStarts(): void
    {
        $this->entry('miss', 'Es hat gehörig gepunktet');

        self::assertSame([], $this->search('punk '));
    }

    public function testATrailingSpaceDoesNotMatchAWordItOnlyEnds(): void
    {
        $this->entry('miss', 'The rise of cyberpunk');

        self::assertSame([], $this->search('punk '));
    }

    public function testWithoutATrailingSpaceTheOldSubstringBehaviourStillMatches(): void
    {
        $this->entry('hit', 'Es hat gehörig gepunktet');

        self::assertSame(['hit'], $this->search('punk'));
    }

    public function testAMultiTermWholeWordQueryRequiresEveryTermToMatchWhole(): void
    {
        $this->entry('both', 'Die neue Studie zeigt es');
        $this->entry('partial', 'Die neuestudie zeigt es');

        self::assertSame(['both'], $this->search('die neue studie '));
    }

    public function testAMultiTermWholeWordQueryChecksEachTermsOwnWordNotJustAnyTerms(): void
    {
        // "punk" is only a substring here ("cyberpunk"); "perfect" is a whole word. Each term's check binds its own
        // parameter, or this would match on "perfect" alone.
        $this->entry('miss', 'cyberpunk is perfect');

        self::assertSame([], $this->search('punk perfect '));
    }

    public function testWholeWordModeStillTreatsAPercentSignAsAPlainCharacter(): void
    {
        $this->entry('literal', 'Inflation hits 100% this year');
        $this->entry('wildcard', 'Nothing to do with numbers');

        self::assertSame(['literal'], $this->search('100% '));
    }

    public function testAQuotedPhraseMatchesOnlyTheWordsTogetherInOrder(): void
    {
        $this->entry('together', 'The climate change report is out');
        $this->entry('apart', 'A change in the climate of the debate');

        self::assertSame(['together'], $this->search('"climate change"'));
    }

    public function testTheSameWordsUnquotedMatchThemApart(): void
    {
        // The contrast to the phrase search above: without the quotes the two
        // words match wherever each appears, so the entry that carries them
        // apart qualifies too.
        $this->entry('together', 'The climate change report is out');
        $this->entry('apart', 'A change in the climate of the debate');

        self::assertSame(['apart', 'together'], $this->search('climate change'));
    }

    public function testAQuotedPhraseStillMatchesAcrossASingleSpace(): void
    {
        $this->entry('hit', 'Untitled', 'a deep dive into machine learning today');

        self::assertSame(['hit'], $this->search('"machine learning"'));
    }
}
