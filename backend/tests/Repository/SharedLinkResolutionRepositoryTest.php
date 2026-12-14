<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Entity\Entry;
use App\Entity\Feed;
use App\Entity\LinkCardContent;
use App\Entity\SharedLink;
use App\Entity\SharedLinkResolution;
use App\Enum\LinkResolution;
use App\Repository\SharedLinkResolutionRepository;
use App\Service\Content\LinkResolution\Model\LinkLandingModel;
use App\Service\Content\LinkResolution\Model\PendingLinkModel;
use App\Tests\DbTestCase;
use App\Tests\Support\PostEnrichers;
use App\Tests\Support\SharedLinks;

final class SharedLinkResolutionRepositoryTest extends DbTestCase
{
    private const string NOW = '2026-11-15 12:00:00';
    private const string POSTS = 'https://mastodon.social/@alice.rss';

    public function testPendingResolutionsAreReadInIdOrder(): void
    {
        $first = $this->linkOf('https://n.pr/a');
        $this->linkOf('https://example.com/2026/a-story');
        $second = $this->linkOf('https://n.pr/b');
        $this->linkOf('https://n.pr/c');

        self::assertEquals(
            [new PendingLinkModel($first, 'https://n.pr/a', 0), new PendingLinkModel($second, 'https://n.pr/b', 0)],
            $this->repository()->findDuePending(new \DateTimeImmutable(self::NOW), 2),
        );
    }

    public function testHasDuePendingOnBothEngines(): void
    {
        $now = new \DateTimeImmutable(self::NOW);
        self::assertFalse($this->repository()->hasDuePending($now));

        $linkId = $this->linkOf('https://n.pr/a');
        self::assertTrue($this->repository()->hasDuePending($now));

        $this->repository()->defer(
            new PendingLinkModel($linkId, 'https://n.pr/a', 0),
            new \DateTimeImmutable('2026-11-15 13:00:00'),
        );
        self::assertFalse($this->repository()->hasDuePending($now));
        self::assertTrue($this->repository()->hasDuePending(new \DateTimeImmutable('2026-11-15 13:00:00')));

        $this->repository()->settle(new PendingLinkModel($linkId, 'https://n.pr/a', 1), LinkLandingModel::unchanged());
        self::assertFalse($this->repository()->hasDuePending(new \DateTimeImmutable('2026-11-15 14:00:00')));
    }

    public function testASettledRowIsNotPending(): void
    {
        $linkId = $this->linkOf('https://n.pr/a');
        $this->repository()->settle(new PendingLinkModel($linkId, 'https://n.pr/a', 0), LinkLandingModel::unchanged());

        self::assertSame([], $this->repository()->findDuePending(new \DateTimeImmutable(self::NOW), 5));
    }

    public function testADeferredRowWaitsForItsRetry(): void
    {
        $linkId = $this->linkOf('https://n.pr/a');
        $this->repository()->defer(
            new PendingLinkModel($linkId, 'https://n.pr/a', 0),
            new \DateTimeImmutable('2026-11-15 13:00:00'),
        );

        self::assertSame([], $this->repository()->findDuePending(new \DateTimeImmutable('2026-11-15 12:59:59'), 5));
        self::assertEquals(
            [new PendingLinkModel($linkId, 'https://n.pr/a', 1)],
            $this->repository()->findDuePending(new \DateTimeImmutable('2026-11-15 13:00:00'), 5),
        );
    }

    public function testASettledRowStoresItsLanding(): void
    {
        $linkId = $this->linkOf('https://n.pr/a');

        $this->repository()->settle(
            new PendingLinkModel($linkId, 'https://n.pr/a', 0),
            LinkLandingModel::resolved('https://www.npr.org/a', 'hash-a'),
        );

        $stored = $this->stored($linkId);
        self::assertSame(LinkResolution::Resolved, $stored->getStatus());
        self::assertSame('https://www.npr.org/a', $stored->getResolvedUrl());
        self::assertSame('hash-a', $stored->getResolvedUrlHash());
        self::assertSame(1, $stored->getAttempts());
    }

    public function testASettleClearsTheRetry(): void
    {
        $linkId = $this->linkOf('https://n.pr/a');
        $this->repository()->defer(
            new PendingLinkModel($linkId, 'https://n.pr/a', 0),
            new \DateTimeImmutable('2026-11-15 13:00:00'),
        );

        $this->repository()->settle(new PendingLinkModel($linkId, 'https://n.pr/a', 1), LinkLandingModel::unresolved());

        $stored = $this->stored($linkId);
        self::assertSame(LinkResolution::Unresolved, $stored->getStatus());
        self::assertNull($stored->getRetryAt());
        self::assertSame(2, $stored->getAttempts());
    }

    public function testASettledRowIsNotSettledAgain(): void
    {
        $linkId = $this->linkOf('https://n.pr/a');
        $pending = new PendingLinkModel($linkId, 'https://n.pr/a', 0);

        $this->repository()->settle($pending, LinkLandingModel::resolved('https://a.example/a', 'hash-a'));
        $this->repository()->settle($pending, LinkLandingModel::resolved('https://b.example/b', 'hash-b'));
        $this->repository()->defer($pending, new \DateTimeImmutable('2026-11-15 13:00:00'));

        $stored = $this->stored($linkId);
        self::assertSame('https://a.example/a', $stored->getResolvedUrl());
        self::assertSame(1, $stored->getAttempts());
        self::assertNull($stored->getRetryAt());
    }

    public function testAStaleAttemptIsNotRecorded(): void
    {
        $linkId = $this->linkOf('https://n.pr/a');
        $this->repository()->defer(
            new PendingLinkModel($linkId, 'https://n.pr/a', 0),
            new \DateTimeImmutable('2026-11-15 13:00:00'),
        );

        $this->repository()->settle(new PendingLinkModel($linkId, 'https://n.pr/a', 0), LinkLandingModel::unchanged());

        self::assertSame(LinkResolution::Pending, $this->stored($linkId)->getStatus());
    }

    public function testSettlingALinkRekeysThePostsItLeads(): void
    {
        $short = self::card('https://n.pr/a');
        $leading = $this->entryWithCards(self::POSTS, 'leading', [$short], 'short-hash');
        $trailing = $this->entryWithCards(
            self::POSTS,
            'trailing',
            [self::card('https://o.example/b'), $short],
            'other',
        );
        $outlet = $this->entryWithCards('https://outlet.example/feed.xml', 'outlet', [$short], 'outlet-hash');
        $preDeploy = $this->entryWithCards(self::POSTS, 'pre-deploy', [$short], null);
        $linkId = $this->linkOf('https://n.pr/a');

        $this->repository()->settle(
            new PendingLinkModel($linkId, 'https://n.pr/a', 0),
            LinkLandingModel::resolved('https://x/a', 'landing'),
        );

        self::assertSame('landing', $this->readArticleHash($leading));
        self::assertSame('other', $this->readArticleHash($trailing));
        self::assertSame('outlet-hash', $this->readArticleHash($outlet));
        self::assertNull($this->readArticleHash($preDeploy));
    }

    public function testAStaleSettleRekeysNothing(): void
    {
        $post = $this->entryWithCards(self::POSTS, 'stale', [self::card('https://n.pr/a')], 'short-hash');
        $pending = new PendingLinkModel($this->linkOf('https://n.pr/a'), 'https://n.pr/a', 0);

        $this->repository()->settle($pending, LinkLandingModel::resolved('https://a.example/a', 'hash-a'));
        $this->repository()->settle($pending, LinkLandingModel::resolved('https://b.example/b', 'hash-b'));

        self::assertSame('hash-a', $this->readArticleHash($post));
    }

    public function testASettledLinkLandsWhereItResolved(): void
    {
        $link = SharedLinks::of($this->entityManager, self::card('https://n.pr/a'));
        $this->repository()->settle(
            new PendingLinkModel($link->requireId(), 'https://n.pr/a', 0),
            LinkLandingModel::resolved('https://x/a', 'landing'),
        );

        self::assertSame('landing', $this->repository()->resolveLandingHash($link));
    }

    public function testThePendingOrPlainLinkLandsOnItself(): void
    {
        $short = SharedLinks::of($this->entityManager, self::card('https://n.pr/a'));
        $plain = SharedLinks::of($this->entityManager, self::card('https://example.com/2026/a-story'));

        self::assertSame($short->getUrlHash(), $this->repository()->resolveLandingHash($short));
        self::assertSame($plain->getUrlHash(), $this->repository()->resolveLandingHash($plain));
    }

    public function testALinkNotYetStoredLandsOnItself(): void
    {
        $link = new SharedLink('unstored', self::card('https://n.pr/new'), null, new \DateTimeImmutable(self::NOW));

        self::assertSame('unstored', $this->repository()->resolveLandingHash($link));
    }

    /** @param list<LinkCardContent> $cards */
    private function entryWithCards(string $feedUrl, string $guid, array $cards, ?string $articleHash): int
    {
        $feed = $this->entityManager->getRepository(Feed::class)->findOneBy(['url' => $feedUrl]) ?? new Feed($feedUrl);
        $entry = new Entry(
            $feed,
            $guid,
            'https://feed.example/' . $guid . '/1',
            'Entry',
            new \DateTimeImmutable(self::NOW),
            new \DateTimeImmutable(self::NOW),
        );
        $this->entityManager->persist($feed);
        $this->entityManager->persist($entry);
        PostEnrichers::entryLinks($this->entityManager)->attach($entry, $cards);
        $this->entityManager->flush();
        $this->entityManager->getConnection()->executeStatement(
            'UPDATE entry SET article_hash = ? WHERE id = ?',
            [$articleHash, $entry->requireId()],
        );

        return $entry->requireId();
    }

    private function readArticleHash(int $entryId): ?string
    {
        $articleHash = $this->entityManager->getConnection()
            ->fetchOne('SELECT article_hash FROM entry WHERE id = ?', [$entryId]);

        return \is_string($articleHash) ? $articleHash : null;
    }

    private static function card(string $url): LinkCardContent
    {
        return new LinkCardContent($url, 'Title', null, null, 'example.com');
    }

    private function linkOf(string $url): int
    {
        return SharedLinks::of(
            $this->entityManager,
            new LinkCardContent($url, 'Title', null, null, 'example.com'),
        )->requireId();
    }

    private function stored(int $linkId): SharedLinkResolution
    {
        $this->entityManager->clear();
        $stored = $this->entityManager->find(SharedLinkResolution::class, $linkId);
        self::assertInstanceOf(SharedLinkResolution::class, $stored);

        return $stored;
    }

    private function repository(): SharedLinkResolutionRepository
    {
        $repository = self::getContainer()->get(SharedLinkResolutionRepository::class);
        self::assertInstanceOf(SharedLinkResolutionRepository::class, $repository);

        return $repository;
    }
}
