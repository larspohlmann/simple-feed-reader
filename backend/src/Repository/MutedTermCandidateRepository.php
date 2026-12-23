<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Entry;
use App\Entity\EntryCategory;
use App\Entity\MutedTerm;
use App\Entity\Subscription;
use App\Enum\MutedTermKind;
use App\Enum\SocialNetwork;
use App\Service\Library\Mute\Model\MatchableEntryModel;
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
     * The feed's entries after the given id, lowest id first: a keyset walk over the feed's own entries.
     *
     * @return list<MatchableEntryModel>
     */
    public function findFeedEntriesAfter(int $feedId, int $afterEntryId, int $limit): array
    {
        return $this->readMatchable(
            $this->buildMatchableQuery()
                ->where('entry.feed = :feed')
                ->andWhere('entry.id > :after')
                ->orderBy('entry.id')
                ->setMaxResults($limit)
                ->setParameter('feed', $feedId)
                ->setParameter('after', $afterEntryId),
        );
    }

    /**
     * @param list<int> $entryIds
     *
     * @return list<MatchableEntryModel>
     */
    public function findMatchableEntries(array $entryIds): array
    {
        if ([] === $entryIds) {
            return [];
        }

        return $this->readMatchable(
            $this->buildMatchableQuery()->where('entry.id IN (:entryIds)')->setParameter('entryIds', $entryIds),
        );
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
     * @return list<MatchableEntryModel>
     */
    public function findCandidates(MutedTermSliceModel $slice): array
    {
        return $this->readMatchable($this->buildCandidateQuery($slice));
    }

    /**
     * The same entries as findCandidates(), lowest id first and at most the limit.
     *
     * @return list<MatchableEntryModel>
     */
    public function findFirstCandidates(MutedTermSliceModel $slice, int $limit): array
    {
        if ([] === $slice->feedIds) {
            return [];
        }

        return $this->readMatchable($this->buildCandidateQuery($slice)->setMaxResults($limit));
    }

    private function buildCandidateQuery(MutedTermSliceModel $slice): QueryBuilder
    {
        $queryBuilder = $this->buildMatchableQuery()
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
            $queryBuilder->andWhere('entry.feed IN (:feedIds)')->setParameter('feedIds', $slice->feedIds);
        }
        $this->applyTermPrefilter($queryBuilder, $slice);

        return $queryBuilder;
    }

    private function buildMatchableQuery(): QueryBuilder
    {
        return $this->entityManager->createQueryBuilder()
            ->select(
                'entry.id AS entryId',
                'feed.id AS feedId',
                'entry.headline.title AS title',
                'entry.text.summary AS summary',
                'feed.network AS network',
                'entry.author.profileUrl AS authorUrl',
            )
            ->from(Entry::class, 'entry')
            ->join('entry.feed', 'feed');
    }

    /** @return list<MatchableEntryModel> */
    private function readMatchable(QueryBuilder $queryBuilder): array
    {
        /**
         * @var list<array{
         *     entryId: int|string, feedId: int|string, title: string, summary: ?string,
         *     network: ?SocialNetwork, authorUrl: ?string,
         * }> $rows
         */
        $rows = $queryBuilder->getQuery()->getArrayResult();

        return array_map(
            static fn (array $row): MatchableEntryModel => new MatchableEntryModel(
                (int) $row['entryId'],
                (int) $row['feedId'],
                $row['title'],
                $row['summary'],
                $row['network'],
                $row['authorUrl'],
            ),
            $rows,
        );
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
            MutedTermKind::Title => self::likeAny('entry.headline.title'),
            MutedTermKind::Account => self::likeAny('entry.author.profileUrl'),
            MutedTermKind::Category => sprintf(
                "EXISTS (SELECT 1 FROM %s entryCategory WHERE entryCategory.entry = entry"
                . " AND entryCategory.label LIKE :fragment ESCAPE '%s')",
                EntryCategory::class,
                LikePattern::ESCAPE_CHARACTER,
            ),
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
