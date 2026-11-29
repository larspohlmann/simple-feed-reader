<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Entry;
use App\Entity\MutedTerm;
use App\Entity\Subscription;
use App\Enum\MutedTermKind;
use App\Service\Library\Mute\Model\EntryIdRangeModel;
use App\Service\Library\Mute\Model\MutedTermSliceModel;
use App\Service\Library\Search\Support\LikePattern;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;

final readonly class MutedTermCandidateRepository
{
    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    /** 0 while no entry exists. */
    public function findNewestEntryId(): int
    {
        return (int) $this->entityManager->createQuery(sprintf('SELECT MAX(entry.id) FROM %s entry', Entry::class))
            ->getSingleScalarResult();
    }

    /**
     * @param list<int> $feedIds
     *
     * @return EntryIdRangeModel|null null when none of the feeds holds an entry
     */
    public function findEntryIdRange(array $feedIds): ?EntryIdRangeModel
    {
        /** @var array{oldest: int|string|null, newest: int|string|null} $row */
        $row = $this->entityManager->createQuery(sprintf(
            'SELECT MIN(entry.id) AS oldest, MAX(entry.id) AS newest FROM %s entry WHERE entry.feed IN (:feedIds)',
            Entry::class,
        ))
            ->setParameter('feedIds', $feedIds)
            ->getSingleResult();

        return null === $row['oldest'] || null === $row['newest']
            ? null
            : new EntryIdRangeModel((int) $row['oldest'], (int) $row['newest']);
    }

    /**
     * @param list<int> $feedIds
     *
     * @return array<int, list<int>> keyed by feed id: the ids of its subscribers who mute at least one term
     */
    public function findMutingSubscriberIdsByFeedIds(array $feedIds): array
    {
        if ([] === $feedIds) {
            return [];
        }

        /** @var list<array{feedId: int|string, userId: int|string}> $rows */
        $rows = $this->entityManager->createQuery(sprintf(
            'SELECT IDENTITY(subscription.feed) AS feedId, IDENTITY(subscription.user) AS userId FROM %s subscription'
            . ' WHERE subscription.feed IN (:feedIds)'
            . ' AND EXISTS (SELECT 1 FROM %s term WHERE term.user = subscription.user)',
            Subscription::class,
            MutedTerm::class,
        ))
            ->setParameter('feedIds', $feedIds)
            ->getScalarResult();

        $subscriberIds = [];
        foreach ($rows as $row) {
            $subscriberIds[(int) $row['feedId']][] = (int) $row['userId'];
        }

        return $subscriberIds;
    }

    /**
     * The entries of the user's subscribed feeds with an id in the slice, narrowed by the term's prefilter. The
     * prefilter only drops entries that cannot match; the matcher decides the rest.
     *
     * @return list<Entry> each with its feed loaded
     */
    public function findCandidates(MutedTermSliceModel $slice): array
    {
        $queryBuilder = $this->entityManager->createQueryBuilder()
            ->select('entry', 'feed')
            ->from(Entry::class, 'entry')
            ->join('entry.feed', 'feed')
            ->where('entry.id > :after')
            ->andWhere('entry.id <= :upTo')
            ->andWhere(sprintf(
                'EXISTS (SELECT 1 FROM %s subscription'
                . ' WHERE subscription.feed = entry.feed AND subscription.user = :user)',
                Subscription::class,
            ))
            ->orderBy('entry.id')
            ->setParameter('after', $slice->afterEntryId)
            ->setParameter('upTo', $slice->upToEntryId)
            ->setParameter('user', $slice->userId);
        if (null !== $slice->feedIds) {
            $queryBuilder->andWhere('feed.id IN (:feedIds)')->setParameter('feedIds', $slice->feedIds);
        }
        $this->applyTermPrefilter($queryBuilder, $slice);

        /** @var list<Entry> $entries */
        $entries = $queryBuilder->getQuery()->getResult();

        return $entries;
    }

    private function applyTermPrefilter(QueryBuilder $queryBuilder, MutedTermSliceModel $slice): void
    {
        if (MutedTermKind::Account === $slice->kind) {
            $queryBuilder->andWhere('feed.network IS NOT NULL');
        }
        $fragment = $slice->prefilterFragment;
        if (null === $fragment) {
            return;
        }
        $queryBuilder->setParameter('fragment', LikePattern::containing($fragment));
        $queryBuilder->andWhere(match ($slice->kind) {
            MutedTermKind::Words => self::likeAny('entry.headline.title', 'entry.text.summary'),
            MutedTermKind::Account => self::likeAny('entry.author.profileUrl'),
        });
    }

    private static function likeAny(string ...$columns): string
    {
        return '(' . implode(' OR ', array_map(
            static fn (string $column): string => sprintf(
                "%s LIKE :fragment ESCAPE '%s'",
                $column,
                LikePattern::ESCAPE_CHARACTER,
            ),
            $columns,
        )) . ')';
    }
}
