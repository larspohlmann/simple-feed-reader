<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Entry;
use App\Entity\EntryState;
use App\Entity\Subscription;
use App\Service\Library\SubscriptionHistory\Model\TrackedSubscriptionModel;
use App\Service\Library\SubscriptionHistory\Support\UtcDay;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;

/**
 * What the daily history counts: subscriptions, their feeds' arrivals, their owners' opens.
 *
 * @phpstan-type FeedDayCount array{feedId: int, day: string, count: int}
 * @phpstan-type SubscriptionDayCount array{subscriptionId: int, day: string, count: int}
 * @phpstan-type FeedDayRow array{feedId: int|string, day: string, total: int|string}
 * @phpstan-type SubscriptionDayRow array{subscriptionId: int|string, day: string, total: int|string}
 * @phpstan-type TrackedRow array{
 *     subscriptionId: int|string,
 *     feedId: int|string,
 *     createdAt: \DateTimeImmutable,
 *     isSocial: int|string,
 * }
 */
final readonly class SubscriptionActivityRepository
{
    private const int ID_CHUNK_SIZE = 500;

    /** The first ten characters are the UTC day of both MySQL's DATETIME and SQLite's 'Y-m-d H:i:s' text. */
    private const string UTC_DAY_OF = 'SUBSTRING(%s, 1, 10)';

    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    /** @return list<TrackedSubscriptionModel> */
    public function trackedSubscriptions(): array
    {
        return $this->tracked($this->trackedQuery());
    }

    /** @return list<TrackedSubscriptionModel> */
    public function findPlainSubscriptions(int $userId): array
    {
        return $this->tracked(
            $this->trackedQuery()
                ->andWhere('IDENTITY(subscription.user) = :user')
                ->andWhere('feed.network IS NULL')
                ->setParameter('user', $userId),
        );
    }

    /**
     * @param array<int, string> $sinceDayByFeed feed id => the first 'Y-m-d' day it counts
     *
     * @return list<FeedDayCount>
     */
    public function arrivalCountsSince(array $sinceDayByFeed): array
    {
        return array_map(
            static fn (array $row): array => [
                'feedId' => (int) $row['feedId'],
                'day' => $row['day'],
                'count' => (int) $row['total'],
            ],
            self::inChunks($sinceDayByFeed, $this->countArrivalsPerDay(...)),
        );
    }

    /**
     * @param array<int, string> $sinceDayBySubscription subscription id => the first 'Y-m-d' day it counts
     *
     * @return list<SubscriptionDayCount>
     */
    public function readCountsSince(array $sinceDayBySubscription): array
    {
        return array_map(
            static fn (array $row): array => [
                'subscriptionId' => (int) $row['subscriptionId'],
                'day' => $row['day'],
                'count' => (int) $row['total'],
            ],
            self::inChunks($sinceDayBySubscription, $this->countReadsPerDay(...)),
        );
    }

    /**
     * @template Row of array<string, mixed>
     *
     * @param array<int, string>                                $sinceDayById
     * @param callable(non-empty-array<int, string>): list<Row> $rowsOf
     *
     * @return list<Row>
     */
    private static function inChunks(array $sinceDayById, callable $rowsOf): array
    {
        $rows = [];
        foreach (array_chunk($sinceDayById, self::ID_CHUNK_SIZE, true) as $chunk) {
            array_push($rows, ...$rowsOf($chunk));
        }

        return $rows;
    }

    /**
     * One window per distinct day, so a chunk stays one statement however its ids' days spread.
     *
     * @param non-empty-array<int, string> $sinceDayById
     */
    private static function restrictToWindows(
        QueryBuilder $qb,
        string $idExpression,
        string $dateColumn,
        array $sinceDayById,
    ): void {
        $idsBySinceDay = [];
        foreach ($sinceDayById as $id => $sinceDay) {
            $idsBySinceDay[$sinceDay][] = $id;
        }
        $windows = $qb->expr()->orX();
        $index = 0;
        foreach ($idsBySinceDay as $sinceDay => $ids) {
            $windows->add(\sprintf('(%1$s IN (:ids%2$d) AND %3$s >= :since%2$d)', $idExpression, $index, $dateColumn));
            $qb->setParameter('ids' . $index, $ids)
                ->setParameter('since' . $index, UtcDay::start((string) $sinceDay), Types::DATETIME_IMMUTABLE);
            ++$index;
        }
        // MySQL cannot read this bound out of the OR; without it the read count walks every subscribed root.
        $qb->andWhere($windows)
            ->andWhere(\sprintf('%s >= :oldestSince', $dateColumn))
            ->setParameter('oldestSince', UtcDay::start(min($sinceDayById)), Types::DATETIME_IMMUTABLE);
    }

    /**
     * @param non-empty-array<int, string> $sinceDayByFeed
     *
     * @return list<FeedDayRow>
     */
    private function countArrivalsPerDay(array $sinceDayByFeed): array
    {
        $qb = $this->entityManager->createQueryBuilder()
            ->select('IDENTITY(entry.feed) AS feedId', \sprintf(self::UTC_DAY_OF, 'entry.dates.createdAt') . ' AS day')
            ->addSelect('COUNT(entry.id) AS total')
            ->from(Entry::class, 'entry')
            ->andWhere(ThreadRootDql::buildRootOnly('entry'))
            ->groupBy('feedId')
            ->addGroupBy('day');
        self::restrictToWindows($qb, 'IDENTITY(entry.feed)', 'entry.dates.createdAt', $sinceDayByFeed);
        /** @var list<FeedDayRow> $rows */
        $rows = $qb->getQuery()->getArrayResult();

        return $rows;
    }

    /**
     * @param non-empty-array<int, string> $sinceDayBySubscription
     *
     * @return list<SubscriptionDayRow>
     */
    private function countReadsPerDay(array $sinceDayBySubscription): array
    {
        $qb = $this->entityManager->createQueryBuilder()
            ->select('subscription.id AS subscriptionId', \sprintf(self::UTC_DAY_OF, 'state.viewedAt') . ' AS day')
            ->addSelect('COUNT(entry.id) AS total')
            ->from(EntryState::class, 'state')
            ->join('state.entry', 'entry')
            ->join(
                Subscription::class,
                'subscription',
                'ON',
                'subscription.feed = entry.feed AND subscription.user = state.user',
            )
            ->andWhere(ThreadRootDql::buildRootOnly('entry'))
            ->groupBy('subscriptionId')
            ->addGroupBy('day');
        self::restrictToWindows($qb, 'subscription.id', 'state.viewedAt', $sinceDayBySubscription);
        /** @var list<SubscriptionDayRow> $rows */
        $rows = $qb->getQuery()->getArrayResult();

        return $rows;
    }

    private function trackedQuery(): QueryBuilder
    {
        $qb = $this->entityManager->createQueryBuilder()
            ->select(
                'subscription.id AS subscriptionId',
                'feed.id AS feedId',
                'subscription.createdAt AS createdAt',
                'CASE WHEN feed.network IS NULL THEN 0 ELSE 1 END AS isSocial',
            )
            ->from(Subscription::class, 'subscription')
            ->join('subscription.feed', 'feed')
            ->orderBy('subscription.id');
        SavedFeedDql::exclude($qb, 'feed');

        return $qb;
    }

    /** @return list<TrackedSubscriptionModel> */
    private function tracked(QueryBuilder $query): array
    {
        /** @var list<TrackedRow> $rows */
        $rows = $query->getQuery()->getArrayResult();

        return array_map(
            static fn (array $row): TrackedSubscriptionModel => new TrackedSubscriptionModel(
                (int) $row['subscriptionId'],
                (int) $row['feedId'],
                UtcDay::fromInstant($row['createdAt']),
                (int) $row['isSocial'] === 1,
            ),
            $rows,
        );
    }
}
