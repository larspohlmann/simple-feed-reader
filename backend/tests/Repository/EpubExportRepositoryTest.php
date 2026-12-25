<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Entity\Entry;
use App\Entity\EpubExport;
use App\Entity\EpubExportArticle;
use App\Entity\Feed;
use App\Entity\User;
use App\Repository\AccountWipeRepository;
use App\Repository\EpubExportArticleRepository;
use App\Repository\EpubExportRepository;
use App\Repository\Exception\RecordNotFoundException;
use App\Service\Operations\Queue\Model\QueueName;
use App\Tests\DbTestCase;
use App\Tests\Support\SeedsUsers;

final class EpubExportRepositoryTest extends DbTestCase
{
    use SeedsUsers;

    private EpubExportRepository $exports;
    private EpubExportArticleRepository $articles;

    protected function setUp(): void
    {
        parent::setUp();

        $this->exports = self::getContainer()->get(EpubExportRepository::class);
        $this->articles = self::getContainer()->get(EpubExportArticleRepository::class);
    }

    public function testAUserSeesOnlyTheirOwnExportsNewestFirst(): void
    {
        $owner = $this->user('owner@example.com');
        $other = $this->user('other@example.com');
        $older = $this->export($owner);
        $this->export($other);
        $newer = $this->export($owner);

        self::assertSame(
            [$newer->requireId(), $older->requireId()],
            $this->collectIds($this->exports->findAllForUser($owner->requireId())),
        );
    }

    public function testAForeignExportIsNotFound(): void
    {
        $owner = $this->user('owner@example.com');
        $other = $this->user('other@example.com');
        $export = $this->export($owner);

        self::assertSame($export, $this->exports->requireOneForUser($owner->requireId(), $export->requireId()));
        $this->expectException(RecordNotFoundException::class);
        $this->exports->requireOneForUser($other->requireId(), $export->requireId());
    }

    public function testTheUnfinishedCountIsPerUser(): void
    {
        $owner = $this->user('owner@example.com');
        $this->export($owner);
        $this->export($owner)->recordStart();
        $this->export($owner)->fail();
        $this->export($this->user('other@example.com'));
        $this->entityManager->flush();

        self::assertSame(2, $this->exports->countUnfinishedForUser($owner->requireId()));
    }

    public function testSurplusSkipsUnfinishedExports(): void
    {
        $owner = $this->user('owner@example.com');
        $this->export($owner);
        $middle = $this->export($owner);
        $middle->finish(1, 100);
        $this->export($owner)->finish(1, 100);
        $this->entityManager->flush();

        self::assertSame(
            [$middle->requireId()],
            $this->collectIds($this->exports->findSurplusForUser($owner->requireId(), 2)),
        );
    }

    public function testSurplusListsTheOldestFirst(): void
    {
        $owner = $this->user('owner@example.com');
        $oldest = $this->export($owner);
        $oldest->fail();
        $middle = $this->export($owner);
        $middle->finish(1, 100);
        $this->export($owner);
        $this->entityManager->flush();

        self::assertSame(
            [$oldest->requireId(), $middle->requireId()],
            $this->collectIds($this->exports->findSurplusForUser($owner->requireId(), 1)),
        );
    }

    public function testTheOldestUnfinishedExportComesNextWhoeverOwnsIt(): void
    {
        self::assertNull($this->exports->findNextUnfinished());
        self::assertFalse($this->exports->hasUnfinished());
        self::assertFalse($this->exports->hasAny());

        $done = $this->export($this->user('owner@example.com'));
        $done->finish(1, 100);
        $this->entityManager->flush();
        self::assertTrue($this->exports->hasAny());
        self::assertFalse($this->exports->hasUnfinished());

        $next = $this->export($this->user('other@example.com'));
        $this->export($done->getUser());

        self::assertSame($next, $this->exports->findNextUnfinished());
        self::assertTrue($this->exports->hasUnfinished());
    }

    public function testTheBacklogCountsQueuedAndPreparing(): void
    {
        $owner = $this->user('owner@example.com');
        $this->export($owner, '2026-12-25 11:00:00')->recordStart();
        $this->export($owner, '2026-12-25 09:00:00');
        $this->export($owner, '2026-12-25 08:00:00')->fail();
        $this->entityManager->flush();

        $backlog = $this->exports->findBacklog(QueueName::EpubExports);

        self::assertSame(2, $backlog->waiting);
        self::assertEquals(
            new \DateTimeImmutable('2026-12-25 09:00:00', new \DateTimeZone('UTC')),
            $backlog->oldestQueuedAt,
        );
    }

    public function testThePickedArticlesAreReadByPosition(): void
    {
        $export = $this->export($this->user('owner@example.com'));
        $second = $this->pick($export, 'b', 2);
        $first = $this->pick($export, 'a', 1);
        $otherExport = $this->export($export->getUser());
        $this->pick($otherExport, 'c', 0);

        self::assertSame([$first, $second], $this->articles->findAllForExport($export));
        self::assertSame($first, $this->articles->findNextUnprepared($export));

        $first->markPrepared();
        $this->entityManager->flush();

        self::assertSame($second, $this->articles->findNextUnprepared($export));
        self::assertSame(
            [$export->requireId() => 1],
            $this->articles->countPreparedByExport([$export->requireId(), $otherExport->requireId()]),
        );
        self::assertSame([], $this->articles->countPreparedByExport([]));
    }

    public function testDeletingThePickedArticlesLeavesOtherExportsAlone(): void
    {
        $export = $this->export($this->user('owner@example.com'));
        $this->pick($export, 'a', 1);
        $otherExport = $this->export($export->getUser());
        $this->pick($otherExport, 'b', 1);

        $this->articles->deleteAllForExport($export);

        self::assertSame([], $this->articles->findAllForExport($export));
        self::assertCount(1, $this->articles->findAllForExport($otherExport));
    }

    public function testDeletingAnEntryDropsItsPickedArticle(): void
    {
        $export = $this->export($this->user('owner@example.com'));
        $article = $this->pick($export, 'a', 1);

        $this->entityManager->remove($article->getEntry());
        $this->entityManager->flush();
        $this->entityManager->clear();

        self::assertSame(0, $this->articles->count());
    }

    public function testAnAccountWipeDropsTheExportsAndTheirArticles(): void
    {
        $owner = $this->user('owner@example.com');
        $this->pick($this->export($owner), 'a', 1);
        $kept = $this->export($this->user('other@example.com'));

        self::getContainer()->get(AccountWipeRepository::class)->deleteOwnedRows($owner);
        $this->entityManager->clear();

        self::assertSame([$kept->requireId()], $this->collectIds($this->exports->findAll()));
        self::assertSame(0, $this->articles->count());
    }

    private function export(User $user, string $createdAt = '2026-12-25 10:00:00'): EpubExport
    {
        $export = new EpubExport($user, 'Saved', 'saved.epub', 1, new \DateTimeImmutable($createdAt));
        $this->entityManager->persist($export);
        $this->entityManager->flush();

        return $export;
    }

    private function pick(EpubExport $export, string $guid, int $position): EpubExportArticle
    {
        $feed = new Feed("https://example.com/$guid.xml");
        $this->entityManager->persist($feed);
        $at = new \DateTimeImmutable('2026-12-01 00:00:00');
        $entry = new Entry($feed, $guid, "https://example.com/$guid", $guid, $at, $at);
        $this->entityManager->persist($entry);
        $article = new EpubExportArticle($export, $entry, $position);
        $this->entityManager->persist($article);
        $this->entityManager->flush();

        return $article;
    }

    /**
     * @param list<EpubExport> $exports
     *
     * @return list<int>
     */
    private function collectIds(array $exports): array
    {
        return array_map(static fn (EpubExport $export): int => $export->requireId(), $exports);
    }
}
