<?php

declare(strict_types=1);

namespace App\Tests\Service\Operations\Backup\Pass;

use App\Entity\EntryLabel;
use App\Entity\EntryState;
use App\Entity\Feed;
use App\Entity\User;
use App\Repository\CategoryRepository;
use App\Repository\EntryBatchInserter;
use App\Repository\EntryCopyRepository;
use App\Repository\EntryLabelRemovalRepository;
use App\Repository\EntryLabelRepository;
use App\Repository\EntryStateRepository;
use App\Repository\LabelRepository;
use App\Repository\NextPosition;
use App\Repository\SharedLinkRepository;
use App\Repository\SharedLinkResolutionRepository;
use App\Service\Content\LinkCard\SharedLinkWriter;
use App\Service\Foundation\Clock\NaiveUtcClock;
use App\Service\Foundation\Url\UrlNormalizer;
use App\Service\Ingestion\Category\CategoryNormalizer;
use App\Service\Ingestion\Ingest\EntryCategoryWriter;
use App\Service\Ingestion\Language\Factory\LanguageDetectionFactory;
use App\Service\Ingestion\Language\LanguageGuess;
use App\Service\Ingestion\Language\PreviewLanguage;
use App\Service\Library\Label\EntryLabeling;
use App\Service\Library\Label\LabelEditor;
use App\Service\Library\Label\LabelNameLock;
use App\Service\Library\Reading\EntryStateResolver;
use App\Service\Operations\Backup\Dto\BackupLine\BackedUpLabel;
use App\Service\Operations\Backup\Dto\BackupLine\BackedUpMarks;
use App\Service\Operations\Backup\Dto\BackupLine\EntryLine;
use App\Service\Operations\Backup\Dto\BackupLine\EntryStateLine;
use App\Service\Operations\Backup\Exception\InvalidBackupException;
use App\Service\Operations\Backup\Factory\RestoredEntryStateFactory;
use App\Service\Operations\Backup\Factory\RestoreEntryLoaderFactory;
use App\Service\Operations\Backup\Pass\RestoreDestination;
use App\Service\Operations\Backup\Pass\RestoreEntryLoader;
use App\Service\Operations\Backup\Pass\RestoreFeedTargets;
use App\Service\Operations\Backup\RestoreEntries\RestoreEntriesInterface;
use App\Service\Operations\Backup\RestoreEntryShares\RestoreEntrySharesInterface;
use App\Service\Operations\Backup\RestoreEntryStates\RestoreEntryStatesInterface;
use App\Service\Operations\Backup\RestoreFeeds\RestoreFeedsInterface;
use App\Tests\DbTestCase;
use App\Tests\Support\EntryUrlHashes;
use App\Tests\Support\ListCache\ReadsListCacheServices;
use App\Tests\Support\SavedPostFixtures;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Clock\MockClock;

/**
 * Pins the read-back directly: after a batch insert the loader asks for the ids of exactly the hashes it wrote, never
 * the whole feed. AccountRestorerTest covers the same path end to end.
 */
final class RestoreEntryLoaderTest extends DbTestCase
{
    use ReadsListCacheServices;

    private const string FEED_URL = 'https://one.example/feed.xml';

    public function testTheIdReadBackAsksOnlyForTheHashesItJustInserted(): void
    {
        $known = $this->line('guid-known');
        $fresh = $this->line('guid-fresh');
        $entries = $this->createMock(RestoreEntriesInterface::class);
        $entries->method('guidHashToIdMapForFeed')->with(7)->willReturn([$known->guidHash => 1]);
        $entries->expects($this->once())
            ->method('entryIdsByGuidHash')
            ->with(7, [$fresh->guidHash])
            ->willReturn([$fresh->guidHash => 42]);
        $entries->method('entriesAfterId')->willReturn([]);
        $loader = $this->loader($entries);

        $loader->bufferEntry($known);
        $loader->bufferEntry($fresh);
        $loader->finish();

        self::assertSame(1, $loader->entriesCreated());
    }

    public function testAReadBackThatMissesARowItJustWroteIsALogicError(): void
    {
        $fresh = $this->line('guid-fresh');
        $entries = $this->createStub(RestoreEntriesInterface::class);
        $entries->method('entryIdsByGuidHash')->willReturn([]);
        $entries->method('guidHashToIdMapForFeed')->willReturn([]);
        $loader = $this->loader($entries);

        $loader->bufferEntry($fresh);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('An entry this restore just wrote cannot be read back.');
        $loader->finish();
    }

    public function testAnEntryOfAPrivateSocialFeedIsRefused(): void
    {
        $loader = $this->loader($this->createStub(RestoreEntriesInterface::class));

        $this->expectException(InvalidBackupException::class);
        $this->expectExceptionMessage('private social feed');
        $loader->bufferEntry($this->line('guid-private', 'social:bluesky:1:home'));
    }

    public function testAnEntryStateOfAPrivateSocialFeedIsRefused(): void
    {
        $loader = $this->loader($this->createStub(RestoreEntriesInterface::class));
        $state = new EntryStateLine(
            'social:bluesky:1:home',
            hash('sha256', 'guid'),
            false,
            null,
            false,
            null,
            new BackedUpMarks(),
            [],
        );

        $this->expectException(InvalidBackupException::class);
        $this->expectExceptionMessage('private social feed');
        $loader->loadState($state);
    }

    public function testAStateWhoseEntryIsGoneIsSkippedAndTheRestOfItsBatchIsWritten(): void
    {
        $user = $this->user();
        $feed = new Feed(self::FEED_URL);
        $this->entityManager->persist($user);
        $this->entityManager->persist($feed);
        $first = SavedPostFixtures::entry($this->entityManager, $feed, 'first', null);
        $gone = SavedPostFixtures::entry($this->entityManager, $feed, 'gone', null);
        $last = SavedPostFixtures::entry($this->entityManager, $feed, 'last', null);
        $expectedLabels = [$first->requireId() => 'Label first', $last->requireId() => 'Label last'];
        $loader = $this->storingLoader($user, $feed);

        $loader->loadState($this->labelledState('first'));
        $loader->loadState($this->labelledState('gone'));
        $loader->loadState($this->labelledState('last'));
        $this->entityManager->remove($gone);
        $this->entityManager->flush();
        $loader->finish();

        self::assertSame(2, $loader->entryStatesCreated());
        self::assertSame(array_keys($expectedLabels), $this->storedStateEntryIds());
        self::assertSame($expectedLabels, $this->storedLabelNamesByEntryId());
    }

    private function storingLoader(User $user, Feed $feed): RestoreEntryLoader
    {
        $factory = self::getContainer()->get(RestoreEntryLoaderFactory::class);
        self::assertInstanceOf(RestoreEntryLoaderFactory::class, $factory);

        return $factory->create($user, [self::FEED_URL => $feed->requireId()]);
    }

    private function labelledState(string $guid): EntryStateLine
    {
        return new EntryStateLine(
            self::FEED_URL,
            hash('sha256', $guid),
            false,
            null,
            false,
            null,
            new BackedUpMarks(),
            [new BackedUpLabel('Label ' . $guid, new \DateTimeImmutable('2026-12-01T08:00:00Z'))],
        );
    }

    /** @return list<int> */
    private function storedStateEntryIds(): array
    {
        return array_map(
            static fn (EntryState $state): int => $state->getEntry()->requireId(),
            $this->entityManager->getRepository(EntryState::class)->findBy([], ['entry' => 'ASC']),
        );
    }

    /** @return array<int, string> */
    private function storedLabelNamesByEntryId(): array
    {
        $entryLabels = $this->entityManager->getRepository(EntryLabel::class)->findBy([], ['entry' => 'ASC']);
        $names = [];
        foreach ($entryLabels as $entryLabel) {
            $names[$entryLabel->getEntry()->requireId()] = $entryLabel->getLabel()->getName();
        }

        return $names;
    }

    private function loader(RestoreEntriesInterface $entries): RestoreEntryLoader
    {
        return new RestoreEntryLoader(
            $this->createStub(EntityManagerInterface::class),
            $entries,
            $this->createStub(RestoreEntryStatesInterface::class),
            $this->createStub(RestoreEntrySharesInterface::class),
            new EntryBatchInserter(
                $this->createStub(Connection::class),
                EntryUrlHashes::production(),
            ),
            new SharedLinkWriter(
                new SharedLinkRepository($this->createStub(ManagerRegistry::class)),
                new SharedLinkResolutionRepository($this->createStub(ManagerRegistry::class)),
                new UrlNormalizer(),
                new PreviewLanguage(new LanguageGuess(new LanguageDetectionFactory()->createForFeedLanguages())),
                new NaiveUtcClock(new MockClock('2026-08-01 00:00:00', 'UTC')),
            ),
            new EntryLabeling(
                new EntryLabelRepository($this->createStub(ManagerRegistry::class)),
                new EntryLabelRemovalRepository($this->createStub(ManagerRegistry::class)),
                new EntryCopyRepository($this->createStub(EntityManagerInterface::class)),
                new LabelEditor(
                    new LabelRepository($this->createStub(ManagerRegistry::class), new NextPosition()),
                    new LabelNameLock(
                        $this->createStub(EntityManagerInterface::class),
                        new LabelRepository($this->createStub(ManagerRegistry::class), new NextPosition()),
                    ),
                    $this->createStub(EntityManagerInterface::class),
                    $this->exemptionWrites(),
                ),
                new EntryStateResolver(new EntryStateRepository($this->createStub(ManagerRegistry::class))),
                $this->exemptionWrites(),
                new NaiveUtcClock(new MockClock('2026-08-01 00:00:00', 'UTC')),
            ),
            new RestoredEntryStateFactory(new MockClock('2026-08-01 00:00:00', 'UTC')),
            new EntryCategoryWriter(
                $this->createStub(EntityManagerInterface::class),
                new CategoryRepository($this->createStub(ManagerRegistry::class)),
                new CategoryNormalizer(),
            ),
            new RestoreDestination($this->user(), $this->targets($entries)),
        );
    }

    private function targets(RestoreEntriesInterface $entries): RestoreFeedTargets
    {
        $feeds = $this->createStub(RestoreFeedsInterface::class);
        $feeds->method('isReadByAnotherUser')->willReturn(false);

        return new RestoreFeedTargets(1, [self::FEED_URL => 7], $feeds, $entries);
    }

    private function user(): User
    {
        return new User('loader@example.com', new \DateTimeImmutable('2026-08-01'));
    }

    private function line(string $guid, string $feedUrl = self::FEED_URL): EntryLine
    {
        return new EntryLine(
            feedUrl: $feedUrl,
            guid: $guid,
            guidHash: hash('sha256', $guid),
            url: 'https://example.test/' . $guid,
            title: 'Title ' . $guid,
            author: null,
            summary: null,
            contentHtml: null,
            imageUrl: null,
            imageWidth: null,
            imageHeight: null,
            publishedAt: null,
            createdAt: new \DateTimeImmutable('2026-08-02 06:00:00'),
            effectiveDate: new \DateTimeImmutable('2026-08-02 05:00:00'),
        );
    }
}
