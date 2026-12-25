<?php

declare(strict_types=1);

namespace App\Repository;

use App\Doctrine\EntryPlanHint;
use App\Doctrine\EntryPlanHintWalker;
use App\Entity\Entry;
use App\Entity\EntryLabel;
use App\Entity\EntryLabelRule;
use App\Entity\EntryState;
use App\Entity\Label;
use App\Entity\LabelPositions;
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
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Query;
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

    /** @return list<Label> the user's labels in the order of Labels */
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
        /** @var array{labeled: int|string|null, favorites: int|string|null, kept: int|string|null} $highest */
        $highest = $this->createQueryBuilder('l')
            ->select('MAX(l.position) AS labeled', 'MAX(l.favoritesPosition) AS favorites')
            ->addSelect('MAX(l.keptPosition) AS kept')
            ->andWhere('IDENTITY(l.user) = :user')->setParameter('user', $userId)
            ->getQuery()
            ->getSingleResult();

        return null === $highest['labeled']
            ? 0
            : max((int) $highest['labeled'], (int) $highest['favorites'], (int) $highest['kept']) + 1;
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
        $folders = $this->countFolders($userId);

        return new LabelTalliesModel(
            $this->tallyLabels($userId, array_column($folders, null, 'labelId')),
            $this->countUnlabeled($userId, 'favoritedAt'),
            $this->countUnlabeled($userId, 'keptAt'),
            array_sum(array_column($folders, 'addedToTotal')),
            array_sum(array_column($folders, 'addedToUnreadTotal')),
        );
    }

    /**
     * The articles each rule matched that carry its label, in one copy at least. The folder's count is an upper bound,
     * not a correction: a chain of copies the rule matched only at both ends counts twice in a larger folder. That case
     * is accepted.
     *
     * @return array<int, int> by rule id; a rule without an article may be missing
     */
    public function countByRuleForUser(int $userId): array
    {
        $folder = new EntryQuery($userId, EntryView::Labeled);
        $query = $this->createLabeledQuery($folder);
        $query
            // Not IN or EXISTS: in some plans MySQL then counts a post once for each rule of its label.
            ->leftJoin(EntryLabelRule::class, 'matched', Join::ON, \sprintf(
                'matched.entry = labeled.entry AND (SELECT IDENTITY(matchedRule.label) FROM %s matchedRule'
                . ' WHERE matchedRule.id = IDENTITY(matched.rule)) = IDENTITY(labeled.label)',
                Rule::class,
            ))
            ->select('IDENTITY(labeled.label) AS labelId', 'IDENTITY(matched.rule) AS ruleId')
            ->addSelect(self::buildCount(
                EntryLabelDql::buildFirstRuleCondition('labeled', 'matched'),
                $this->buildSharedFold($query, $folder),
            ) . ' AS folderCount')
            ->addSelect(self::buildCount(
                'matched.rule IS NOT NULL',
                $this->buildSharedRuleFold($query, $folder),
            ) . ' AS ruleCount')
            // The IS NOT NULL changes no count: it stays because SQLite measured slower without it (#3233).
            ->andWhere(\sprintf(
                '(matched.rule IS NOT NULL'
                . ' OR (SELECT COUNT(labelRule.id) FROM %s labelRule WHERE labelRule.label = labeled.label) > 0)',
                Rule::class,
            ))
            ->groupBy('labeled.label', 'matched.rule');
        /** @var list<array{labelId: int|string, ruleId: int|string|null, folderCount: int|string, ruleCount: int|string}> $rows */
        $rows = self::buildFoldKeyQuery($query)->getScalarResult();

        $folderCounts = [];
        foreach ($rows as $row) {
            $labelId = (int) $row['labelId'];
            $folderCounts[$labelId] = ($folderCounts[$labelId] ?? 0) + (int) $row['folderCount'];
        }
        $counts = [];
        foreach ($rows as $row) {
            if (null !== $row['ruleId']) {
                $counts[(int) $row['ruleId']] = min((int) $row['ruleCount'], $folderCounts[(int) $row['labelId']]);
            }
        }

        return $counts;
    }

    /**
     * @return list<array{labelId: int, folderCount: int, unreadCount: int, addedToTotal: int, addedToUnreadTotal: int}>
     *     an article with several labels adds to the totals of the labeled view at its first label only
     */
    private function countFolders(int $userId): array
    {
        $folder = new EntryQuery($userId, EntryView::Labeled);
        $unreadFolder = $folder->withUnreadOnly();
        $isUnread = UnreadDql::predicate();
        $query = $this->createLabeledQuery($folder)
            ->leftJoin(EntryState::class, 'es', Join::ON, 'es.entry = e AND es.user = :user')
            ->setParameter('notHidden', false, Types::BOOLEAN);
        $query
            ->select('IDENTITY(labeled.label) AS labelId')
            ->addSelect(self::buildCount($this->buildSharedFold($query, $folder)) . ' AS folderCount')
            ->addSelect(self::buildCount(
                $isUnread,
                $this->buildSharedFold($query, $unreadFolder),
            ) . ' AS unreadCount')
            ->addSelect(self::buildCount(
                EntryLabelDql::buildFirstRowCondition('labeled'),
                $this->buildFoldAcrossLabels($query, $folder),
            ) . ' AS addedToTotal')
            ->addSelect(self::buildCount(
                $isUnread,
                EntryLabelDql::buildFirstRowCondition('labeled', 'unread'),
                $this->buildFoldAcrossLabels($query, $unreadFolder),
            ) . ' AS addedToUnreadTotal')
            ->groupBy('labeled.label');
        /** @var list<array{labelId: int|string, folderCount: int|string, unreadCount: int|string, addedToTotal: int|string, addedToUnreadTotal: int|string}> $rows */
        $rows = self::buildFoldKeyQuery($query)->getScalarResult();

        return array_map(static fn (array $row): array => array_map(intval(...), $row), $rows);
    }

    /** @return Query<mixed, mixed> */
    private static function buildFoldKeyQuery(QueryBuilder $counts): Query
    {
        $query = $counts->getQuery();
        EntryPlanHintWalker::apply($query, EntryPlanHint::FoldKeyLookup);

        return $query;
    }

    /** Nested, not joined by AND: MySQL runs the subqueries of every operand, also behind one that is false. */
    private static function buildCount(string ...$conditions): string
    {
        $count = '1';
        foreach (array_reverse($conditions) as $condition) {
            $count = \sprintf('CASE WHEN %s THEN %s ELSE 0 END', $condition, $count);
        }

        return \sprintf('SUM(%s)', $count);
    }

    /** The label rows of the posts the labeled view may list, before any copy is folded. */
    private function createLabeledQuery(EntryQuery $folder): QueryBuilder
    {
        $query = $this->getEntityManager()->createQueryBuilder()
            ->from(Entry::class, 'e')
            ->join(Subscription::class, 's', Join::ON, 's.feed = e.feed AND s.user = :user')
            ->join(EntryLabel::class, 'labeled', Join::ON, 'labeled.entry = e')
            ->join('labeled.label', 'label')
            ->andWhere('label.user = :user')
            ->setParameter('user', $folder->userId);
        $this->buildListScope()->buildFor($folder)($query, EntryAliases::primary());

        return $query;
    }

    /** The list's own fold, a copy hiding a post only when it shares the post's label. */
    private function buildSharedFold(QueryBuilder $query, EntryQuery $list): string
    {
        return $this->buildFoldAmong(
            $query,
            $list,
            static fn (EntryAliases $aliases): string => EntryLabelDql::buildSharedCondition($aliases, 'labeled'),
            $list->unreadOnly ? 'labelUnread' : 'label',
        );
    }

    /** The list's own fold, a copy hiding a post only when the same rule matched it. */
    private function buildSharedRuleFold(QueryBuilder $query, EntryQuery $list): string
    {
        return $this->buildFoldAmong(
            $query,
            $list,
            static fn (EntryAliases $aliases): string => EntryLabelDql::buildSharedRuleCondition($aliases, 'matched'),
            'rule',
        );
    }

    /** @param \Closure(EntryAliases): string $buildSharedCondition what a copy that hides a post fulfils */
    private function buildFoldAmong(
        QueryBuilder $query,
        EntryQuery $list,
        \Closure $buildSharedCondition,
        string $aliasPrefix,
    ): string {
        $shares = static function (QueryBuilder $copies, EntryAliases $aliases) use ($buildSharedCondition): void {
            $copies->andWhere($buildSharedCondition($aliases));
        };

        return $this->collapse->buildCondition(
            $query,
            $this->buildListScope()->buildCollapseScope($list)->withCondition($shares),
            $aliasPrefix,
        );
    }

    private function buildFoldAcrossLabels(QueryBuilder $query, EntryQuery $list): string
    {
        return $this->collapse->buildCondition(
            $query,
            $this->buildListScope()->buildCollapseScope($list),
            $list->unreadOnly ? 'totalUnread' : 'total',
        );
    }

    private function buildListScope(): EntryListScope
    {
        return new EntryListScope($this->scope, null);
    }

    /**
     * @param array<int, array{folderCount: int, unreadCount: int}> $folders by label id
     *
     * @return list<LabelTallyModel>
     */
    private function tallyLabels(int $userId, array $folders): array
    {
        /** @var list<array{id: int|string, name: string, color: ?string, icon: ?string, favorites: int|string|null, kept: int|string|null, rules: int|string, labeledPosition: int|string, favoritesPosition: int|string, keptPosition: int|string}> $rows */
        $rows = $this->createQueryBuilder('l')
            ->select('l.id AS id', 'l.name AS name', 'l.color AS color', 'l.icon AS icon')
            ->addSelect('l.position AS labeledPosition', 'l.favoritesPosition AS favoritesPosition')
            ->addSelect('l.keptPosition AS keptPosition')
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
            ->groupBy('l.id', 'l.name', 'l.color', 'l.icon', 'l.position', 'l.favoritesPosition', 'l.keptPosition')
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
                $folders[(int) $row['id']]['folderCount'] ?? 0,
                $folders[(int) $row['id']]['unreadCount'] ?? 0,
                (int) $row['rules'],
                new LabelPositions(
                    (int) $row['labeledPosition'],
                    (int) $row['favoritesPosition'],
                    (int) $row['keptPosition'],
                ),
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
            ->andWhere(EntryLabelDql::buildUnlabeledCondition(EntryAliases::primary()))
            ->setParameter('user', $userId);

        return (int) $query->getQuery()->getSingleScalarResult();
    }
}
