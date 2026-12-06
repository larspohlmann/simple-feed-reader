<?php

declare(strict_types=1);

namespace App\Repository;

use App\Service\Library\SubscriptionHistory\Support\UtcDay;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\QueryBuilder;

/** Restricts an activity query to the days each id counts from: the id and date expressions it reads. */
final readonly class ActivityWindows
{
    public function __construct(private string $idExpression, private string $dateColumn)
    {
    }

    /**
     * One window per distinct day, so a chunk stays one statement however its ids' days spread.
     *
     * @param non-empty-array<int, string> $sinceDayById
     */
    public function restrict(QueryBuilder $qb, array $sinceDayById): void
    {
        $idsBySinceDay = [];
        foreach ($sinceDayById as $id => $sinceDay) {
            $idsBySinceDay[$sinceDay][] = $id;
        }
        $windows = $qb->expr()->orX();
        $index = 0;
        foreach ($idsBySinceDay as $sinceDay => $ids) {
            $windows->add(
                \sprintf('(%1$s IN (:ids%2$d) AND %3$s >= :since%2$d)', $this->idExpression, $index, $this->dateColumn),
            );
            $qb->setParameter('ids' . $index, $ids)
                ->setParameter('since' . $index, UtcDay::start((string) $sinceDay), Types::DATETIME_IMMUTABLE);
            ++$index;
        }
        // MySQL cannot read this bound out of the OR; without it the read count walks every subscribed root.
        $qb->andWhere($windows)
            ->andWhere(\sprintf('%s >= :oldestSince', $this->dateColumn))
            ->setParameter('oldestSince', UtcDay::start(min($sinceDayById)), Types::DATETIME_IMMUTABLE);
    }
}
