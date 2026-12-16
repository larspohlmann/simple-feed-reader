<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Entity\ArticleSummary;
use App\Entity\Entry;
use App\Entity\Feed;
use App\Entity\LinkCardContent;
use App\Entity\SharedLink;
use App\Entity\SummaryTarget;
use App\Entity\User;
use App\Enum\SummarySource;
use App\Repository\RetentionRepository;
use App\Repository\SharedLinkRepository;
use App\Tests\DbTestCase;
use App\Tests\Support\OpenedPages;
use App\Tests\Support\SeedsUsers;
use App\Tests\Support\SharedLinks;
use App\Tests\Support\ThreadChains;

final class ArticleSummaryRetentionTest extends DbTestCase
{
    use SeedsUsers;

    private const string WRITTEN_AT = '2026-12-12 10:00:00';

    public function testPrunedEntryTakesItsSummary(): void
    {
        $entry = $this->entryWithSummary('prune-summary@example.com');

        $deleted = $this->retention()->deleteUnprotectedEntries([$entry->requireId()]);

        self::assertSame([$entry->requireId()], $deleted);
        self::assertSame(0, $this->storedSummaries());
    }

    public function testSweptLinkTakesItsSummary(): void
    {
        $this->linkWithSummary('sweep-summary@example.com');

        $deleted = $this->sweepAcrossTheGrace();

        self::assertSame(1, $deleted);
        self::assertSame(0, $this->storedLinks());
        self::assertSame(0, $this->storedSummaries());
    }

    public function testSummaryDoesNotKeepALinkAlive(): void
    {
        $this->linkWithSummary('alive-summary@example.com');

        self::assertSame(1, $this->sweepAcrossTheGrace());
        self::assertSame(0, $this->storedLinks());
    }

    public function testDeletingAUserTakesTheirSummaries(): void
    {
        $user = $this->user('user-summary@example.com');
        $bystander = $this->user('bystander-summary@example.com');
        $entry = $this->persistedEntry();
        $this->persistSummary($user, $entry);
        $this->persistSummary($bystander, $entry);
        $this->entityManager->flush();

        $this->entityManager->getConnection()->executeStatement(
            'DELETE FROM app_user WHERE id = ?',
            [$user->requireId()],
        );

        self::assertSame(1, $this->storedSummaries());
    }

    public function testDeletingAUserTakesTheirOpenedPages(): void
    {
        $user = $this->user('user-opened@example.com');
        $bystander = $this->user('bystander-opened@example.com');
        foreach ([$user, $bystander] as $reader) {
            OpenedPages::store(
                $this->entityManager,
                $reader,
                'https://example.com/opened',
                new \DateTimeImmutable(self::WRITTEN_AT),
            );
        }

        $this->entityManager->getConnection()->executeStatement(
            'DELETE FROM app_user WHERE id = ?',
            [$user->requireId()],
        );

        self::assertSame(1, $this->countRows('opened_page'));
    }

    private function entryWithSummary(string $email): Entry
    {
        $entry = $this->persistedEntry();
        $this->persistSummary($this->user($email), $entry);
        $this->entityManager->flush();

        return $entry;
    }

    private function linkWithSummary(string $email): void
    {
        $link = SharedLinks::of(
            $this->entityManager,
            new LinkCardContent('https://example.com/summarised', 'Title', null, null, 'example.com'),
        );
        $this->entityManager->persist(ArticleSummary::forTarget(
            $this->user($email),
            SummaryTarget::forLink($link),
            'A link summary.',
            'model-x',
            new \DateTimeImmutable(self::WRITTEN_AT),
        ));
        $this->entityManager->flush();
    }

    private function persistSummary(User $user, Entry $entry): void
    {
        $this->entityManager->persist(ArticleSummary::forTarget(
            $user,
            SummaryTarget::forEntry($entry, SummarySource::Reader),
            'A summary.',
            'model-x',
            new \DateTimeImmutable(self::WRITTEN_AT),
        ));
    }

    private function persistedEntry(): Entry
    {
        $feed = new Feed('https://example.com/' . uniqid('feed-', true) . '.rss');
        $now = new \DateTimeImmutable(self::WRITTEN_AT);
        $entry = new Entry($feed, uniqid('guid-', true), null, 'Title', $now, $now);
        $this->entityManager->persist($feed);
        $this->entityManager->persist($entry);
        $this->entityManager->flush();

        return $entry;
    }

    private function sweepAcrossTheGrace(): int
    {
        $links = $this->entityManager->getRepository(SharedLink::class);
        self::assertInstanceOf(SharedLinkRepository::class, $links);
        $first = $links->sweepUnreferenced(
            new \DateTimeImmutable('2026-12-12 10:00:00'),
            new \DateTimeImmutable('2026-12-11 10:00:00'),
        );

        return $first + $links->sweepUnreferenced(
            new \DateTimeImmutable('2026-12-14 10:00:00'),
            new \DateTimeImmutable('2026-12-13 10:00:00'),
        );
    }

    private function retention(): RetentionRepository
    {
        return new RetentionRepository($this->entityManager, ThreadChains::repository($this->entityManager));
    }

    private function storedSummaries(): int
    {
        return $this->countRows('article_summary');
    }

    private function storedLinks(): int
    {
        return $this->countRows('shared_link');
    }

    private function countRows(string $table): int
    {
        $count = $this->entityManager->getConnection()->fetchOne('SELECT COUNT(*) FROM ' . $table);
        self::assertIsNumeric($count);

        return (int) $count;
    }
}
