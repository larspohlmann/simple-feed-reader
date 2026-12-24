<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Entry;
use App\Entity\EntryLabel;
use App\Entity\EntryState;
use App\Entity\Label;
use App\Entity\LabelStyle;
use App\Entity\Rule;
use App\Entity\Subscription;
use App\Entity\User;
use App\Enum\EntryView;
use App\Repository\Exception\RecordNotFoundException;
use App\Service\Library\Label\Model\LabelTalliesModel;
use App\Service\Library\Label\Model\LabelTallyModel;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\Query\Expr\Join;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Label>
 */
final class LabelRepository extends ServiceEntityRepository
{
    public function __construct(
        ManagerRegistry $registry,
        private readonly NextPosition $nextPosition,
        private readonly EntryScopePredicates $scope,
        private readonly DuplicateCollapseDql $collapse,
    ) {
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
        $folders = $this->countFolderArticles($userId);

        return new LabelTalliesModel(
            $this->tallyLabels($userId, array_column($folders, 'articleCount', 'labelId')),
            $this->countUnlabeled($userId, 'favoritedAt'),
            $this->countUnlabeled($userId, 'keptAt'),
            array_sum(array_column($folders, 'firstCount')),
        );
    }

    /**
     * The articles of the label's folder that each rule labelled, in one copy at least. The folder's own count is the
     * limit: it folds a chain of copies that one rule labelled only at both ends.
     *
     * @return array<int, int> by rule id
     */
    public function countByRuleForUser(int $userId): array
    {
        /** @var list<array{ruleId: int|string, labelId: int|string, articleCount: int|string}> $rows */
        $rows = $this->buildArticleCountQuery($userId, 'rule')
            ->addSelect('IDENTITY(labeled.rule) AS ruleId', 'IDENTITY(labeled.label) AS labelId')
            ->andWhere('labeled.rule IS NOT NULL')
            ->groupBy('labeled.rule', 'labeled.label')
            ->getQuery()
            ->getScalarResult();
        $folderCounts = [] === $rows ? [] : array_column(
            $this->countFolderArticles($userId),
            'articleCount',
            'labelId',
        );

        $counts = [];
        foreach ($rows as $row) {
            $counts[(int) $row['ruleId']] = min((int) $row['articleCount'], $folderCounts[(int) $row['labelId']] ?? 0);
        }

        return $counts;
    }

    /**
     * Both numbers come from one walk: MySQL reads a page of `entry` for nearly every labelled post.
     *
     * @return list<array{labelId: int, articleCount: int, firstCount: int}> articleCount is the rows of the label's
     *     folder, firstCount this label's share of the rows of the labeled view: a post counts for its first label
     */
    private function countFolderArticles(int $userId): array
    {
        $query = $this->buildArticleCountQuery($userId, 'label');
        $wholeView = CollapseScope::fromScope($this->buildFolderScope($userId));
        /** @var list<array{labelId: int|string, articleCount: int|string, firstCount: int|string}> $rows */
        $rows = $query
            ->addSelect('IDENTITY(labeled.label) AS labelId')
            ->addSelect(\sprintf(
                'SUM(CASE WHEN %s AND %s THEN 1 ELSE 0 END) AS firstCount',
                EntryLabelDql::buildFirstRowCondition('labeled'),
                $this->collapse->buildCondition($query, $wholeView, 'wholeView'),
            ))
            ->groupBy('labeled.label')
            ->getQuery()
            ->getScalarResult();

        return array_map(static fn (array $row): array => array_map(intval(...), $row), $rows);
    }

    /**
     * Counts what the labeled view lists, a copy folding only under one that shares the counted label or rule.
     *
     * @param 'label'|'rule' $sharedField
     */
    private function buildArticleCountQuery(int $userId, string $sharedField): QueryBuilder
    {
        $applyFolderScope = $this->buildFolderScope($userId);
        $query = $this->getEntityManager()->createQueryBuilder()
            ->select('COUNT(e.id) AS articleCount')
            ->from(Entry::class, 'e')
            ->join(Subscription::class, 's', Join::ON, 's.feed = e.feed AND s.user = :user')
            ->join(EntryLabel::class, 'labeled', Join::ON, 'labeled.entry = e')
            ->join('labeled.label', 'label')
            ->andWhere('label.user = :user');
        $applyFolderScope($query, EntryAliases::primary());
        $this->collapse->apply($query, CollapseScope::fromScope(
            static function (QueryBuilder $copies, EntryAliases $aliases) use ($applyFolderScope, $sharedField): void {
                $applyFolderScope($copies, $aliases);
                $copies->andWhere(EntryLabelDql::buildSharedCondition($aliases, $sharedField, 'labeled'));
            },
        ), $userId);

        return $query;
    }

    /** @return \Closure(QueryBuilder, EntryAliases): void */
    private function buildFolderScope(int $userId): \Closure
    {
        return new EntryListScope($this->scope, null)->buildFor(new EntryQuery($userId, EntryView::Labeled));
    }

    /**
     * @param array<int, int> $articleCounts by label id
     *
     * @return list<LabelTallyModel>
     */
    private function tallyLabels(int $userId, array $articleCounts): array
    {
        /** @var list<array{id: int|string, name: string, color: ?string, icon: ?string, favorites: int|string|null, kept: int|string|null, rules: int|string}> $rows */
        $rows = $this->createQueryBuilder('l')
            ->select('l.id AS id', 'l.name AS name', 'l.color AS color', 'l.icon AS icon')
            ->addSelect('SUM(CASE WHEN s.id IS NOT NULL AND es.favoritedAt IS NOT NULL THEN 1 ELSE 0 END) AS favorites')
            ->addSelect('SUM(CASE WHEN s.id IS NOT NULL AND es.keptAt IS NOT NULL THEN 1 ELSE 0 END) AS kept')
            ->addSelect(\sprintf('(SELECT COUNT(rule.id) FROM %s rule WHERE rule.label = l) AS rules', Rule::class))
            ->leftJoin(EntryLabel::class, 'el', Join::ON, 'el.label = l')
            ->leftJoin(EntryState::class, 'es', Join::ON, 'es.entry = el.entry AND IDENTITY(es.user) = :user'
                . ' AND (es.favoritedAt IS NOT NULL OR es.keptAt IS NOT NULL)')
            ->leftJoin('es.entry', 'e')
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
                $articleCounts[(int) $row['id']] ?? 0,
                (int) $row['rules'],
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
}
