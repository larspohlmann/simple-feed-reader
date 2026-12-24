<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Entry;
use App\Entity\EntryLabel;
use App\Entity\EntryState;
use App\Entity\Label;
use App\Entity\LabelStyle;
use App\Entity\Subscription;
use App\Entity\User;
use App\Repository\Exception\RecordNotFoundException;
use App\Service\Library\Label\Model\LabelTalliesModel;
use App\Service\Library\Label\Model\LabelTallyModel;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\Query\Expr\Join;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Label>
 */
final class LabelRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry, private readonly NextPosition $nextPosition)
    {
        parent::__construct($registry, Label::class);
    }

    /** Locks the user's row until the transaction ends, so label names for one user are claimed one at a time. */
    public function lockLabelNames(int $userId): void
    {
        $this->getEntityManager()->createQueryBuilder()
            ->select('u.id')
            ->from(User::class, 'u')
            ->andWhere('u.id = :userId')->setParameter('userId', $userId)
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->getScalarResult();
    }

    /** @return list<Label> the user's labels in their own order */
    public function findForUser(int $userId): array
    {
        /** @var list<Label> $labels */
        $labels = $this->createQueryBuilder('l')
            ->andWhere('IDENTITY(l.user) = :user')->setParameter('user', $userId)
            ->orderBy('l.position', 'ASC')
            ->addOrderBy('l.id', 'ASC')
            ->getQuery()
            ->getResult();

        return $labels;
    }

    public function nextPositionForUser(int $userId): int
    {
        return $this->nextPosition->in(
            $this->createQueryBuilder('l')->andWhere('IDENTITY(l.user) = :user')->setParameter('user', $userId),
        );
    }

    public function findOneForUser(int $userId, int $labelId): ?Label
    {
        /** @var Label|null $label */
        $label = $this->createQueryBuilder('l')
            ->andWhere('l.id = :id')->setParameter('id', $labelId)
            ->andWhere('IDENTITY(l.user) = :user')->setParameter('user', $userId)
            ->getQuery()
            ->getOneOrNullResult();

        return $label;
    }

    public function requireOneForUser(int $userId, int $labelId): Label
    {
        return $this->findOneForUser($userId, $labelId) ?? throw new RecordNotFoundException('No such label.');
    }

    public function findForUserByName(int $userId, string $name): ?Label
    {
        /** @var Label|null $label */
        $label = $this->createQueryBuilder('l')
            ->andWhere('IDENTITY(l.user) = :user')->setParameter('user', $userId)
            ->andWhere('LOWER(l.name) = LOWER(:name)')->setParameter('name', $name)
            ->orderBy('l.id', 'ASC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $label;
    }

    public function existsForUserAndName(int $userId, string $name, ?int $excludeId = null): bool
    {
        $qb = $this->createQueryBuilder('l')
            ->select('COUNT(l.id)')
            ->andWhere('IDENTITY(l.user) = :user')->setParameter('user', $userId)
            ->andWhere('LOWER(l.name) = LOWER(:name)')->setParameter('name', $name);

        if (null !== $excludeId) {
            $qb->andWhere('l.id != :excludeId')->setParameter('excludeId', $excludeId);
        }

        return (int) $qb->getQuery()->getSingleScalarResult() > 0;
    }

    /** Counts cover still-subscribed feeds only, the scope of the Favorites, Kept and Labels lists. */
    public function countTalliesForUser(int $userId): LabelTalliesModel
    {
        return new LabelTalliesModel(
            $this->tallyLabels($userId),
            $this->countUnlabeled($userId, 'favoritedAt'),
            $this->countUnlabeled($userId, 'keptAt'),
            $this->countLabeled($userId),
        );
    }

    /** @return array<int, int> the entries each rule labelled, by rule id */
    public function countByRuleForUser(int $userId): array
    {
        /** @var list<array{ruleId: int|string, entryCount: int|string}> $rows */
        $rows = $this->getEntityManager()->createQueryBuilder()
            ->select('rule.id AS ruleId', 'COUNT(entryLabel.entry) AS entryCount')
            ->from(EntryLabel::class, 'entryLabel')
            ->join('entryLabel.rule', 'rule')
            ->where('rule.user = :user')
            ->groupBy('rule.id')
            ->setParameter('user', $userId)
            ->getQuery()
            ->getScalarResult();

        $counts = [];
        foreach ($rows as $row) {
            $counts[(int) $row['ruleId']] = (int) $row['entryCount'];
        }

        return $counts;
    }

    /** @return list<LabelTallyModel> */
    private function tallyLabels(int $userId): array
    {
        /** @var list<array{id: int|string, name: string, color: ?string, icon: ?string, favorites: int|string|null, kept: int|string|null, articles: int|string}> $rows */
        $rows = $this->createQueryBuilder('l')
            ->select('l.id AS id', 'l.name AS name', 'l.color AS color', 'l.icon AS icon')
            ->addSelect('SUM(CASE WHEN s.id IS NOT NULL AND es.favoritedAt IS NOT NULL THEN 1 ELSE 0 END) AS favorites')
            ->addSelect('SUM(CASE WHEN s.id IS NOT NULL AND es.keptAt IS NOT NULL THEN 1 ELSE 0 END) AS kept')
            ->addSelect('COUNT(s.id) AS articles')
            ->leftJoin(EntryLabel::class, 'el', Join::ON, 'el.label = l')
            ->leftJoin('el.entry', 'e')
            ->leftJoin(EntryState::class, 'es', Join::ON, 'es.entry = e AND IDENTITY(es.user) = :user')
            ->leftJoin(Subscription::class, 's', Join::ON, 's.feed = e.feed AND IDENTITY(s.user) = :user')
            ->andWhere('IDENTITY(l.user) = :user')
            ->setParameter('user', $userId)
            ->groupBy('l.id', 'l.name', 'l.color', 'l.icon', 'l.position')
            ->orderBy('l.position', 'ASC')
            ->addOrderBy('l.id', 'ASC')
            ->getQuery()
            ->getArrayResult();

        return array_map(
            static fn (array $row): LabelTallyModel => new LabelTallyModel(
                (int) $row['id'],
                $row['name'],
                new LabelStyle($row['color'], $row['icon']),
                (int) $row['favorites'],
                (int) $row['kept'],
                (int) $row['articles'],
            ),
            $rows,
        );
    }

    /** @param 'favoritedAt'|'keptAt' $markField */
    private function countUnlabeled(int $userId, string $markField): int
    {
        $query = $this->getEntityManager()->createQueryBuilder()
            ->select('COUNT(es.entry)')
            ->from(EntryState::class, 'es')
            ->join('es.entry', 'e')
            ->join(Subscription::class, 's', Join::ON, 's.feed = e.feed AND IDENTITY(s.user) = :user')
            ->andWhere('IDENTITY(es.user) = :user')
            ->andWhere('es.' . $markField . ' IS NOT NULL')
            ->andWhere('NOT ' . EntryLabelDql::exists(EntryAliases::primary()))
            ->setParameter('user', $userId);

        return (int) $query->getQuery()->getSingleScalarResult();
    }

    private function countLabeled(int $userId): int
    {
        $query = $this->getEntityManager()->createQueryBuilder()
            ->select('COUNT(e.id)')
            ->from(Entry::class, 'e')
            ->join(Subscription::class, 's', Join::ON, 's.feed = e.feed AND IDENTITY(s.user) = :user')
            ->andWhere(EntryLabelDql::buildLabeledByReaderCondition(EntryAliases::primary()))
            ->setParameter('user', $userId);
        ThreadRootDql::restrict($query, EntryAliases::primary());

        return (int) $query->getQuery()->getSingleScalarResult();
    }
}
