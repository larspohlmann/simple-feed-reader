<?php

declare(strict_types=1);

namespace App\Tests\Service\Operations\Backup;

use App\Entity\Category;
use App\Entity\Entry;
use App\Entity\EntryAttachment;
use App\Entity\EntryMedium;
use App\Entity\EntryShare;
use App\Entity\EntryState;
use App\Entity\Feed;
use App\Entity\LinkCardContent;
use App\Entity\Subscription;
use App\Entity\User;
use App\Repository\EntryBatchInserter;
use App\Repository\EntryRepository;
use App\Repository\EntryShareRepository;
use App\Repository\EntryStateRepository;
use App\Repository\FeedRepository;
use App\Repository\SubscribedEntryCountRepository;
use App\Service\Foundation\Sanitize\EntrySanitizer;
use App\Service\Foundation\Sanitize\TrailingBlankRemover;
use App\Service\Ingestion\Category\CategoryNormalizer;
use App\Service\Ingestion\Ingest\EntryCategoryWriter;
use App\Service\Library\Label\EntryLabeling;
use App\Service\Operations\Backup\BackupFitCheck;
use App\Service\Operations\Backup\BackupReader;
use App\Service\Operations\Backup\EntryPartInspector;
use App\Service\Operations\Backup\EntryPartRestorer;
use App\Service\Operations\Backup\Exception\BackupDoesNotFitException;
use App\Service\Operations\Backup\Exception\InvalidBackupException;
use App\Service\Operations\Backup\Factory\RestoredEntryStateFactory;
use App\Service\Operations\Backup\Factory\RestoreEntryLoaderFactory;
use App\Service\Operations\Backup\RestoredEntryFinisher;
use App\Tests\DbTestCase;
use App\Tests\Service\Library\Search\RecordingSearchIndexWriter;
use App\Tests\Support\ArrivedEntriesWiring;
use App\Tests\Support\CanonicalItems;
use App\Tests\Support\PostEnrichers;
use App\Tests\Support\ReloadsEntities;
use App\Tests\Support\SharedLinks;
use App\Tests\Support\StateMarks;
use App\Tests\Support\UserFactory;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class EntryPartRestorerTest extends DbTestCase
{
    use ReloadsEntities;

    private const string FEED_URL = 'https://entry-part.example/feed.xml';

    private UserFactory $userFactory;
    private RecordingSearchIndexWriter $indexWriter;
    private static int $userSequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        /** @var UserPasswordHasherInterface $hasher */
        $hasher = self::getContainer()->get(UserPasswordHasherInterface::class);
        $this->userFactory = new UserFactory($this->entityManager, $hasher);
        $this->indexWriter = new RecordingSearchIndexWriter();
    }

    public function testItCreatesTheEntriesAndTheirStates(): void
    {
        $user = $this->subscribedUser(self::FEED_URL);
        $gzip = $this->entryPart([
            $this->entryLine('a'),
            $this->entryLine('b'),
            $this->entryStateLine('a', isFavorite: true),
        ]);

        $result = $this->restorer()->load($user, $gzip);

        self::assertSame(2, $result->entries);
        self::assertSame(1, $result->entryStates);
        $this->entityManager->clear();
        $entryA = $this->findEntry('a');
        $entryB = $this->findEntry('b');
        self::assertNotNull($entryA);
        self::assertNotNull($entryB);
        $state = $this->stateFor($user, $entryA);
        self::assertNotNull($state);
        self::assertEquals(new \DateTimeImmutable('2026-08-01 00:00:00'), $state->getFavoritedAt());
    }

    public function testANewFormatLineRestoresTheExactDates(): void
    {
        $user = $this->subscribedUser(self::FEED_URL);
        $gzip = $this->entryPart([
            $this->entryLine('a'),
            array_replace($this->entryStateLine('a'), [
                'favoritedAt' => '2026-08-05T10:00:00+00:00',
                'keptAt' => '2026-08-06T09:30:00+00:00',
            ]),
        ]);

        $this->restorer()->load($user, $gzip);

        $this->entityManager->clear();
        $state = $this->restoredStateOf($user, 'a');
        self::assertEquals(new \DateTimeImmutable('2026-08-05 10:00:00'), $state->getFavoritedAt());
        self::assertEquals(new \DateTimeImmutable('2026-08-06 09:30:00'), $state->getKeptAt());
    }

    public function testARestoredBodyCrossesTheEntrySanitizer(): void
    {
        $user = $this->subscribedUser(self::FEED_URL);
        $gzip = $this->entryPart([
            array_replace($this->entryLine('a'), ['contentHtml' => '<p>Kept</p><img src="x" onerror="alert(1)">']),
        ]);

        $this->restorer()->load($user, $gzip);

        $this->entityManager->clear();
        self::assertSame('<p>Kept</p><img />', $this->findEntry('a')?->getText()->getContentHtml());
    }

    public function testReadMarksAreRestoredExactlyAsBackedUpIncludingALegacyUndatedOne(): void
    {
        $user = $this->subscribedUser(self::FEED_URL);
        $gzip = $this->entryPart([
            $this->entryLine('a'),
            $this->entryLine('b'),
            $this->entryLine('c'),
            array_replace($this->entryStateLine('a'), ['isHidden' => true, 'hiddenAt' => '2026-08-02T00:00:00+00:00']),
            array_replace($this->entryStateLine('b'), ['isHidden' => true, 'isKept' => true]),
            array_replace($this->entryStateLine('c'), ['hiddenAt' => '2026-08-03T00:00:00+00:00']),
        ]);

        $this->restorer()->load($user, $gzip);

        $this->entityManager->clear();
        $dated = $this->restoredStateOf($user, 'a');
        self::assertTrue($dated->isHidden());
        self::assertEquals(new \DateTimeImmutable('2026-08-02 00:00:00'), $dated->getHiddenAt());
        self::assertFalse($dated->isKept());
        $legacy = $this->restoredStateOf($user, 'b');
        self::assertTrue($legacy->isHidden());
        self::assertNull($legacy->getHiddenAt());
        self::assertTrue($legacy->isKept());
        self::assertEquals(new \DateTimeImmutable('2026-08-01 00:00:00'), $legacy->getKeptAt());
        self::assertFalse($legacy->isFavorite());
        $staleUnread = $this->restoredStateOf($user, 'c');
        self::assertFalse($staleUnread->isHidden());
        self::assertEquals(new \DateTimeImmutable('2026-08-03 00:00:00'), $staleUnread->getHiddenAt());
    }

    public function testAStoredMediumOrAttachmentWithoutItsKeysIsLeftOutWhenRead(): void
    {
        $user = $this->subscribedUser(self::FEED_URL);
        $gzip = $this->entryPart([
            array_replace($this->entryLine('a'), [
                'media' => [
                    ['kind' => 'image'],
                    ['url' => 'https://i/no-kind.jpg'],
                    ['url' => 'https://i/kept.jpg', 'kind' => 'image'],
                ],
                'attachments' => [
                    ['mimeType' => 'audio/mpeg'],
                    ['url' => 'https://cdn/kept.mp3'],
                ],
            ]),
        ]);

        $this->restorer()->load($user, $gzip);

        $this->entityManager->clear();
        $entry = $this->findEntry('a');
        self::assertNotNull($entry);
        self::assertSame(
            ['https://i/kept.jpg'],
            array_map(static fn (EntryMedium $medium): string => $medium->url, $entry->getMedia()),
        );
        self::assertSame(
            ['https://cdn/kept.mp3'],
            array_map(static fn (EntryAttachment $attachment): string => $attachment->url, $entry->getAttachments()),
        );
    }

    public function testARetriedPartCreatesNothingAndFailsNothing(): void
    {
        $user = $this->subscribedUser(self::FEED_URL);
        $gzip = $this->entryPart([
            $this->entryLine('a'),
            $this->entryStateLine('a', isFavorite: true),
        ]);
        $restorer = $this->restorer();
        $restorer->load($user, $gzip);
        $this->entityManager->clear();

        $second = $restorer->load($this->reload($user), $gzip);

        self::assertSame(0, $second->entries);
        self::assertSame(0, $second->entryStates);
        $this->entityManager->clear();
        self::assertSame(1, $this->scalarInt('SELECT COUNT(*) FROM entry'));
        self::assertSame(1, $this->scalarInt('SELECT COUNT(*) FROM entry_state'));
    }

    public function testAnEntryTheSchedulerAlreadyFetchedIsKeptAndStillGetsItsState(): void
    {
        $user = $this->subscribedUser(self::FEED_URL);
        $feed = $this->feedByUrl(self::FEED_URL);
        $this->makeEntry($feed, 'a', 'Scheduler Title');
        $this->entityManager->flush();

        $gzip = $this->entryPart([
            $this->entryLine('a', title: 'Backup Title'),
            $this->entryStateLine('a', isFavorite: true),
        ]);

        $result = $this->restorer()->load($this->reload($user), $gzip);

        self::assertSame(0, $result->entries);
        self::assertSame(1, $result->entryStates);
        $this->entityManager->clear();
        $entry = $this->findEntry('a');
        self::assertNotNull($entry);
        self::assertSame('Scheduler Title', $entry->getTitle());
        $state = $this->stateFor($this->reload($user), $entry);
        self::assertNotNull($state);
        self::assertTrue($state->isFavorite());
    }

    public function testAnExistingStateRowIsLeftUntouched(): void
    {
        $user = $this->subscribedUser(self::FEED_URL);
        $feed = $this->feedByUrl(self::FEED_URL);
        $entry = $this->makeEntry($feed, 'a', 'Title');
        $state = new EntryState($user, $entry);
        StateMarks::clearFavorite($state);
        $this->entityManager->persist($state);
        $this->entityManager->flush();

        $gzip = $this->entryPart([$this->entryStateLine('a', isFavorite: true)]);

        $result = $this->restorer()->load($this->reload($user), $gzip);

        self::assertSame(0, $result->entryStates);
        $this->entityManager->clear();
        $entry = $this->findEntry('a');
        self::assertNotNull($entry);
        $reloaded = $this->stateFor($this->reload($user), $entry);
        self::assertNotNull($reloaded);
        self::assertFalse($reloaded->isFavorite());
    }

    public function testAShareLineSharesTheRestoredEntryAtItsInstant(): void
    {
        $user = $this->subscribedUser(self::FEED_URL);
        $gzip = $this->entryPart([
            $this->entryLine('a'),
            $this->entryLine('b'),
            $this->entryShareLine('a', '2026-08-06T10:00:00+00:00'),
        ]);

        $this->restorer()->load($user, $gzip);

        self::assertEquals(new \DateTimeImmutable('2026-08-06T10:00:00Z'), $this->sharedAtOf($user, 'a'));
        self::assertNull($this->sharedAtOf($user, 'b'));
    }

    public function testAnExistingShareKeepsItsOwnInstant(): void
    {
        $user = $this->subscribedUser(self::FEED_URL);
        $entry = $this->makeEntry($this->feedByUrl(self::FEED_URL), 'a', 'Title');
        $this->entityManager->persist(new EntryShare($user, $entry, new \DateTimeImmutable('2026-09-01T10:00:00Z')));
        $this->entityManager->flush();

        $gzip = $this->entryPart([$this->entryShareLine('a', '2026-08-06T10:00:00+00:00')]);
        $this->restorer()->load($this->reload($user), $gzip);

        self::assertEquals(new \DateTimeImmutable('2026-09-01T10:00:00Z'), $this->sharedAtOf($user, 'a'));
    }

    public function testAFeedAnotherAccountReadsGetsNoNewEntries(): void
    {
        $user = $this->subscribedUser(self::FEED_URL);
        $feed = $this->feedByUrl(self::FEED_URL);
        $stranger = $this->userFactory->create($this->nextEmail());
        $this->entityManager->persist(
            new Subscription($stranger, $feed, new \DateTimeImmutable('2026-07-02 00:00:00')),
        );
        $this->entityManager->flush();

        $gzip = $this->entryPart([$this->entryLine('a')]);

        $result = $this->restorer()->load($this->reload($user), $gzip);

        self::assertSame(0, $result->entries);
        $this->entityManager->clear();
        self::assertSame(0, $this->scalarInt('SELECT COUNT(*) FROM entry'));
    }

    public function testAPartNamingAnUnsubscribedFeedIsRefusedBeforeAnyWrite(): void
    {
        $user = $this->subscribedUser(self::FEED_URL);
        $gzip = $this->entryPart([
            $this->entryLine('a'),
            $this->entryLine('b', feedUrl: 'https://foreign.example/feed.xml'),
        ]);

        try {
            $this->restorer()->load($user, $gzip);
            self::fail('An entry part naming an unsubscribed feed was accepted.');
        } catch (InvalidBackupException) {
            // Expected.
        }

        $this->entityManager->clear();
        self::assertSame(0, $this->scalarInt('SELECT COUNT(*) FROM entry'));
    }

    public function testAStateNamingAnUnsubscribedFeedIsRefused(): void
    {
        $user = $this->subscribedUser(self::FEED_URL);
        $gzip = $this->entryPart([
            $this->entryLine('a'),
            $this->entryStateLine('b', feedUrl: 'https://foreign.example/feed.xml'),
        ]);

        $this->expectException(InvalidBackupException::class);

        $this->restorer()->load($user, $gzip);
    }

    public function testTheFoundationIsRefused(): void
    {
        $user = $this->subscribedUser(self::FEED_URL);

        $this->expectException(InvalidBackupException::class);

        $this->restorer()->load($user, $this->foundationGzip());
    }

    public function testItRefusesAPartThatWouldBreachTheAccountEntryCeiling(): void
    {
        $user = $this->subscribedUser(self::FEED_URL);
        $feed = $this->feedByUrl(self::FEED_URL);
        $this->makeEntry($feed, 'existing-a', 'A');
        $this->makeEntry($feed, 'existing-b', 'B');
        $this->entityManager->flush();

        $gzip = $this->entryPart([$this->entryLine('new')]);

        $this->expectException(BackupDoesNotFitException::class);

        $this->restorer(accountEntryCeiling: 2)->load($this->reload($user), $gzip);
    }

    public function testAPartThatExactlyFillsTheAccountEntryCeilingIsAccepted(): void
    {
        $user = $this->subscribedUser(self::FEED_URL);
        $feed = $this->feedByUrl(self::FEED_URL);
        $this->makeEntry($feed, 'existing-a', 'A');
        $this->entityManager->flush();

        $gzip = $this->entryPart([$this->entryLine('new')]);

        $result = $this->restorer(accountEntryCeiling: 2)->load($this->reload($user), $gzip);

        self::assertSame(1, $result->entries);
    }

    public function testAPartReimportingAlreadyPresentEntriesFitsUnderTheCeiling(): void
    {
        $user = $this->subscribedUser(self::FEED_URL);
        $feed = $this->feedByUrl(self::FEED_URL);
        $this->makeEntry($feed, 'a', 'A');
        $this->makeEntry($feed, 'b', 'B');
        $this->entityManager->flush();

        $gzip = $this->entryPart([$this->entryLine('a'), $this->entryLine('b')]);

        $result = $this->restorer(accountEntryCeiling: 2)->load($this->reload($user), $gzip);

        self::assertSame(0, $result->entries);
    }

    public function testTheCeilingCountsOnlyTheGenuinelyNewEntriesOfAPart(): void
    {
        $user = $this->subscribedUser(self::FEED_URL);
        $feed = $this->feedByUrl(self::FEED_URL);
        $this->makeEntry($feed, 'a', 'A');
        $this->entityManager->flush();

        $gzip = $this->entryPart([
            $this->entryLine('a'),
            $this->entryLine('b'),
            $this->entryLine('c'),
        ]);

        $this->expectException(BackupDoesNotFitException::class);

        $this->restorer(accountEntryCeiling: 2)->load($this->reload($user), $gzip);
    }

    public function testTheCeilingSumsTheNewEntriesOfEveryFeedThePartNames(): void
    {
        $secondFeedUrl = 'https://second.example/feed.xml';
        $user = $this->subscribedUser(self::FEED_URL);
        $this->subscribeTo($user, $secondFeedUrl);

        $gzip = $this->entryPart([
            $this->entryLine('a'),
            $this->entryLine('b', feedUrl: $secondFeedUrl),
        ]);

        $this->expectException(BackupDoesNotFitException::class);

        $this->restorer(accountEntryCeiling: 1)->load($this->reload($user), $gzip);
    }

    public function testItLoadsTheEntriesOfEveryFeedThePartNames(): void
    {
        $secondFeedUrl = 'https://second.example/feed.xml';
        $user = $this->subscribedUser(self::FEED_URL);
        $this->subscribeTo($user, $secondFeedUrl);

        $gzip = $this->entryPart([
            $this->entryLine('a'),
            $this->entryLine('b', feedUrl: $secondFeedUrl),
        ]);

        $result = $this->restorer()->load($this->reload($user), $gzip);

        self::assertSame(2, $result->entries);
        $this->entityManager->clear();
        self::assertNotNull($this->findEntry('a'));
        self::assertNotNull($this->findEntry('b'));
    }

    public function testAnEntryStateFollowingAnAlreadyStatedOneInTheSamePartIsStillCreated(): void
    {
        $user = $this->subscribedUser(self::FEED_URL);
        $feed = $this->feedByUrl(self::FEED_URL);
        $entryA = $this->makeEntry($feed, 'a', 'A');
        $this->makeEntry($feed, 'b', 'B');
        $this->entityManager->flush();
        $existingState = new EntryState($user, $entryA);
        StateMarks::clearFavorite($existingState);
        $this->entityManager->persist($existingState);
        $this->entityManager->flush();

        $gzip = $this->entryPart([
            $this->entryStateLine('a', isFavorite: true),
            $this->entryStateLine('b', isFavorite: true),
        ]);

        $result = $this->restorer()->load($this->reload($user), $gzip);

        self::assertSame(1, $result->entryStates);
        $this->entityManager->clear();
        $entryB = $this->findEntry('b');
        self::assertNotNull($entryB);
        $stateB = $this->stateFor($this->reload($user), $entryB);
        self::assertNotNull($stateB);
        self::assertTrue($stateB->isFavorite());
    }

    public function testCreatedEntriesReachTheSearchIndex(): void
    {
        $user = $this->subscribedUser(self::FEED_URL);
        $gzip = $this->entryPart([$this->entryLine('a'), $this->entryLine('b')]);

        $this->restorer()->load($user, $gzip);

        $indexedIds = [];
        foreach ($this->indexWriter->upserts as $batch) {
            foreach ($batch as $indexedEntry) {
                $indexedIds[] = $indexedEntry->id;
            }
        }
        sort($indexedIds);

        $this->entityManager->clear();
        $entryA = $this->findEntry('a');
        $entryB = $this->findEntry('b');
        self::assertNotNull($entryA);
        self::assertNotNull($entryB);
        $createdIds = [$entryA->requireId(), $entryB->requireId()];
        sort($createdIds);

        self::assertSame($createdIds, $indexedIds);
    }

    public function testEveryCreatedEntryReachesTheSearchIndexPastTheFirstBatch(): void
    {
        $user = $this->subscribedUser(self::FEED_URL);
        $tokens = array_map(strval(...), range(1, 501));
        $gzip = $this->entryPart(array_map(fn (string $token): array => $this->entryLine($token), $tokens));

        $this->restorer()->load($user, $gzip);

        self::assertSame(501, array_sum(array_map(count(...), $this->indexWriter->upserts)));
    }

    public function testLeavesNoIndexedEntryInTheIdentityMap(): void
    {
        $user = $this->subscribedUser(self::FEED_URL);
        $gzip = $this->entryPart([$this->entryLine('a'), $this->entryLine('b')]);

        $this->restorer()->load($user, $gzip);

        $this->assertNoneManaged(Entry::class);
    }

    public function testLeavesNoWrittenStateInTheIdentityMap(): void
    {
        $user = $this->subscribedUser(self::FEED_URL);
        $this->makeEntry($this->feedByUrl(self::FEED_URL), 'a', 'Title');
        $this->entityManager->flush();
        $gzip = $this->entryPart([$this->entryStateLine('a', isFavorite: true)]);

        $result = $this->restorer()->load($this->reload($user), $gzip);

        self::assertSame(1, $result->entryStates);
        $this->assertNoneManaged(EntryState::class);
    }

    public function testARestoredCardMergesIntoAnExistingLink(): void
    {
        $user = $this->subscribedUser(self::FEED_URL);
        $stored = SharedLinks::of(
            $this->entityManager,
            new LinkCardContent('https://shared.example/a', 'Stored', 'As stored', null, 'shared.example'),
        );
        $gzip = $this->entryPart([$this->entryLine('carded') + [
            'linkCards' => [self::card('https://shared.example/a?utm_source=file', 'From the file')],
            'shareKind' => 'quote',
            'quote' => self::quote(self::card('https://quoted.example/b', 'Quoted card')),
        ]]);

        $this->restorer()->load($user, $gzip);

        $this->entityManager->clear();
        $entry = $this->findEntry('carded');
        self::assertNotNull($entry);
        $cards = PostEnrichers::linkCards($this->entityManager)->contentsByEntryIds([$entry->requireId()]);
        self::assertEquals(
            [new LinkCardContent('https://shared.example/a', 'Stored', 'As stored', null, 'shared.example')],
            $cards[$entry->requireId()],
        );
        self::assertSame(
            $stored->requireId(),
            $this->scalarInt('SELECT shared_link_id FROM link_card WHERE entry_id = ?', [$entry->requireId()]),
        );
        self::assertSame('Quoted card', $entry->getQuotedPost()?->linkCard?->title);
        self::assertSame(2, $this->scalarInt('SELECT COUNT(*) FROM shared_link'));
    }

    public function testAnOlderBackupLineStillImports(): void
    {
        $user = $this->subscribedUser(self::FEED_URL);
        $decoded = json_decode(sprintf(
            '{"kind":"entry","feedUrl":"%s","guid":"%s","guidHash":"%s",'
            . '"url":"https://one.example/a","discussionUrl":null,"commentsFeedUrl":null,"commentsLoad":null,'
            . '"title":"Article","titleDerived":false,"shareKind":"quote",'
            . '"quote":{"url":"https://bsky.app/profile/q/post/3k",'
            . '"authorName":"Q","authorHandle":"q","authorAvatarUrl":null,"postedAt":null,"text":"hi","media":[],'
            . '"nestedQuote":null,"linkCard":{"url":"https://n.example/s","title":"Story","description":"D",'
            . '"imageUrl":"https://n.example/s.jpg","siteName":"n.example"}},"author":null,'
            . '"authorUrl":null,"authorAvatarUrl":null,"summary":null,"contentHtml":null,"language":null,'
            . '"imageUrl":null,"imageWidth":null,"imageHeight":null,"imageRenditions":[],"media":[],"attachments":[],'
            . '"chapters":[],"chaptersUrl":null,"linkCards":[{"url":"https://card.example/x","title":"Card",'
            . '"description":null,"imageUrl":null,"siteName":"card.example"}],"origin":null,'
            . '"publishedAt":null,"createdAt":"2026-08-02T00:00:00+00:00","effectiveDate":"2026-08-03T00:00:00+00:00"}',
            self::FEED_URL,
            $this->guid('older'),
            $this->guidHash('older'),
        ), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        $line = [];
        foreach ($decoded as $key => $value) {
            $line[(string) $key] = $value;
        }

        $this->restorer()->load($user, $this->entryPart([$line]));

        $this->entityManager->clear();
        $entry = $this->findEntry('older');
        self::assertNotNull($entry);
        $cards = PostEnrichers::linkCards($this->entityManager)->contentsByEntryIds([$entry->requireId()]);
        self::assertEquals(
            [new LinkCardContent('https://card.example/x', 'Card', null, null, 'card.example')],
            $cards[$entry->requireId()],
        );
        self::assertEquals(
            new LinkCardContent('https://n.example/s', 'Story', 'D', 'https://n.example/s.jpg', 'n.example'),
            $entry->getQuotedPost()?->linkCard,
        );
        self::assertSame(0, $this->scalarInt('SELECT COUNT(*) FROM shared_link WHERE language IS NOT NULL'));
    }

    /** @return array<string, string|null> */
    private static function card(string $url, string $title): array
    {
        return ['url' => $url, 'title' => $title, 'description' => null, 'imageUrl' => null, 'siteName' => 'example'];
    }

    /**
     * @param array<string, string|null> $card
     *
     * @return array<string, mixed>
     */
    private static function quote(array $card): array
    {
        return [
            'url' => 'https://bsky.app/profile/q/post/3k', 'authorName' => 'Q', 'authorHandle' => 'q',
            'authorAvatarUrl' => null, 'postedAt' => null, 'text' => 'hi', 'media' => [], 'nestedQuote' => null,
            'linkCard' => $card,
        ];
    }

    private function restorer(int $accountEntryCeiling = BackupFitCheck::MAX_ENTRIES): EntryPartRestorer
    {
        /** @var BackupReader $reader */
        $reader = self::getContainer()->get(BackupReader::class);
        /** @var FeedRepository $feeds */
        $feeds = self::getContainer()->get(FeedRepository::class);
        /** @var EntryRepository $entries */
        $entries = self::getContainer()->get(EntryRepository::class);
        /** @var SubscribedEntryCountRepository $subscribedEntryCounts */
        $subscribedEntryCounts = self::getContainer()->get(SubscribedEntryCountRepository::class);
        /** @var EntryStateRepository $entryStates */
        $entryStates = self::getContainer()->get(EntryStateRepository::class);
        /** @var EntryShareRepository $entryShares */
        $entryShares = self::getContainer()->get(EntryShareRepository::class);
        /** @var EntryBatchInserter $inserter */
        $inserter = self::getContainer()->get(EntryBatchInserter::class);
        /** @var EntryLabeling $labeling */
        $labeling = self::getContainer()->get(EntryLabeling::class);

        $inspector = new EntryPartInspector($reader, $feeds, $entries, $subscribedEntryCounts, $accountEntryCeiling);
        $loaderFactory = new RestoreEntryLoaderFactory(
            $this->entityManager,
            $entries,
            $entryStates,
            $entryShares,
            $inserter,
            PostEnrichers::sharedLinkWriter($this->entityManager),
            $labeling,
            new RestoredEntryStateFactory(new MockClock('2026-08-20 00:00:00', 'UTC')),
            $feeds,
            new EntryCategoryWriter(
                $this->entityManager,
                $this->entityManager->getRepository(Category::class),
                new CategoryNormalizer(),
            ),
        );

        return new EntryPartRestorer(
            $inspector,
            $reader,
            $loaderFactory,
            new RestoredEntryFinisher(
                $this->entityManager,
                $entries,
                CanonicalItems::buildLinker($this->entityManager, new MockClock('2026-08-20 00:00:00', 'UTC')),
                ArrivedEntriesWiring::build(
                    $this->entityManager,
                    new MockClock('2026-08-20 00:00:00', 'UTC'),
                    $this->indexWriter,
                ),
            ),
            new EntrySanitizer(new TrailingBlankRemover()),
        );
    }

    private function subscribedUser(string $feedUrl): User
    {
        $user = $this->userFactory->create($this->nextEmail());
        $feed = new Feed($feedUrl);
        $this->entityManager->persist($feed);
        $this->entityManager->persist(new Subscription($user, $feed, new \DateTimeImmutable('2026-07-01 00:00:00')));
        $this->entityManager->flush();

        return $user;
    }

    private function subscribeTo(User $user, string $feedUrl): void
    {
        $feed = new Feed($feedUrl);
        $this->entityManager->persist($feed);
        $this->entityManager->persist(new Subscription($user, $feed, new \DateTimeImmutable('2026-07-01 00:00:00')));
        $this->entityManager->flush();
    }

    private function nextEmail(): string
    {
        return sprintf('entry-part-restorer-%d@example.com', ++self::$userSequence);
    }

    private function feedByUrl(string $url): Feed
    {
        $feed = $this->entityManager->getRepository(Feed::class)->findOneBy(['url' => $url]);
        self::assertInstanceOf(Feed::class, $feed);

        return $feed;
    }

    private function makeEntry(Feed $feed, string $token, string $title): Entry
    {
        $entry = new Entry(
            $feed,
            $this->guid($token),
            'https://entry-part.example/' . $token,
            $title,
            new \DateTimeImmutable('2026-08-01 00:00:00'),
            new \DateTimeImmutable('2026-08-01 00:00:00'),
        );
        $this->entityManager->persist($entry);

        return $entry;
    }

    private function findEntry(string $token): ?Entry
    {
        /** @var Entry|null $entry */
        $entry = $this->entityManager->createQueryBuilder()
            ->select('e')
            ->from(Entry::class, 'e')
            ->andWhere('e.guid.hash = :guidHash')
            ->setParameter('guidHash', $this->guidHash($token))
            ->getQuery()
            ->getOneOrNullResult();

        return $entry;
    }

    private function stateFor(User $user, Entry $entry): ?EntryState
    {
        /** @var EntryState|null $state */
        $state = $this->entityManager->getRepository(EntryState::class)
            ->findOneBy(['user' => $user->getId(), 'entry' => $entry->getId()]);

        return $state;
    }

    private function sharedAtOf(User $user, string $token): ?\DateTimeImmutable
    {
        $entry = $this->findEntry($token);
        self::assertNotNull($entry);
        /** @var EntryShareRepository $shares */
        $shares = $this->entityManager->getRepository(EntryShare::class);

        return $shares->findSharedAt($user->requireId(), $entry->requireId());
    }

    private function restoredStateOf(User $user, string $token): EntryState
    {
        $entry = $this->findEntry($token);
        self::assertNotNull($entry);
        $state = $this->stateFor($user, $entry);
        self::assertNotNull($state);

        return $state;
    }

    /**
     * @param list<int|string> $parameters
     */
    private function scalarInt(string $sql, array $parameters = []): int
    {
        $value = $this->entityManager->getConnection()->fetchOne($sql, $parameters);
        self::assertIsNumeric($value);

        return (int) $value;
    }

    private function guid(string $token): string
    {
        return 'guid-' . $token;
    }

    /** sha256(guid), as Entry computes it: a file's guidHash and a pre-inserted row must agree for the lookups. */
    private function guidHash(string $token): string
    {
        return hash('sha256', $this->guid($token));
    }

    /** @return array<string, mixed> */
    private function entryLine(string $token, string $feedUrl = self::FEED_URL, string $title = 'Title'): array
    {
        return [
            'kind' => 'entry', 'feedUrl' => $feedUrl, 'guid' => $this->guid($token),
            'guidHash' => $this->guidHash($token), 'url' => null, 'title' => $title,
            'author' => null, 'summary' => null, 'contentHtml' => null, 'imageUrl' => null,
            'imageWidth' => null, 'imageHeight' => null, 'publishedAt' => null,
            'createdAt' => '2026-08-01T00:00:00+00:00', 'effectiveDate' => '2026-08-01T00:00:00+00:00',
        ];
    }

    /** @return array<string, mixed> */
    private function entryStateLine(string $token, string $feedUrl = self::FEED_URL, bool $isFavorite = false): array
    {
        return [
            'kind' => 'entryState', 'feedUrl' => $feedUrl, 'guidHash' => $this->guidHash($token),
            'isHidden' => false, 'isFavorite' => $isFavorite, 'isKept' => false, 'hiddenAt' => null,
            'isViewed' => false, 'viewedAt' => null,
        ];
    }

    /** @return array<string, mixed> */
    private function entryShareLine(string $token, string $sharedAt): array
    {
        return [
            'kind' => 'entryShare', 'feedUrl' => self::FEED_URL, 'guidHash' => $this->guidHash($token),
            'sharedAt' => $sharedAt,
        ];
    }

    /** @param list<array<string, mixed>> $lines */
    private function entryPart(array $lines): string
    {
        $counts = ['entry' => 0, 'entryState' => 0, 'entryShare' => 0];
        foreach ($lines as $line) {
            $kind = $line['kind'];
            self::assertIsString($kind);
            if (isset($counts[$kind])) {
                ++$counts[$kind];
            }
        }

        return $this->gzipOf([
            $this->entryPartHeader(),
            ...$lines,
            ['kind' => 'footer', 'counts' => $counts],
        ]);
    }

    /** @return array<string, mixed> */
    private function entryPartHeader(): array
    {
        return [
            'kind' => 'header', 'schemaVersion' => 3, 'createdAt' => '2026-08-17T09:00:00+00:00',
            'sourceUrl' => 'https://source.example', 'sourceEmail' => 'source@example.com',
            'backupId' => 'backup-1', 'part' => 1, 'parts' => null, 'totals' => null,
        ];
    }

    private function foundationGzip(): string
    {
        return $this->gzipOf([
            [
                'kind' => 'header', 'schemaVersion' => 3, 'createdAt' => '2026-08-17T09:00:00+00:00',
                'sourceUrl' => 'https://source.example', 'sourceEmail' => 'source@example.com',
                'backupId' => 'backup-1', 'part' => 0, 'parts' => 1,
                'totals' => ['entries' => 0, 'entryStates' => 0],
            ],
            ['kind' => 'account', 'locale' => 'en', 'scrapeFallbackEnabled' => false, 'magazineStyle' => 'boxed'],
            ['kind' => 'footer', 'counts' => [
                'tag' => 0, 'savedSearch' => 0, 'feed' => 0, 'subscription' => 0, 'entry' => 0, 'entryState' => 0,
            ]],
        ]);
    }

    /** @param list<array<string, mixed>> $lines */
    private function gzipOf(array $lines): string
    {
        $ndjson = implode("\n", array_map(
            static fn (array $line): string => json_encode($line, \JSON_THROW_ON_ERROR),
            $lines,
        )) . "\n";

        return (string) gzencode($ndjson);
    }
}
