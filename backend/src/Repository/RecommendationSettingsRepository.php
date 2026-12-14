<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\AiProviderSettings;
use App\Entity\RecommendationSettings;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\Query\Expr\Join;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<RecommendationSettings>
 */
final class RecommendationSettingsRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, RecommendationSettings::class);
    }

    public function findForUser(User $user): ?RecommendationSettings
    {
        return $this->findOneBy(['user' => $user]);
    }

    /**
     * Every active account that opted into a scheduled run; the finder decides which of them are due right now.
     *
     * @return list<RecommendationSettings>
     */
    public function findWithAutoGenerateInterval(\DateTimeImmutable $now): array
    {
        /** @var list<RecommendationSettings> $rows */
        $rows = $this->scheduledRuns($now)->addSelect('owner')->getQuery()->getResult();

        return $rows;
    }

    public function hasReadyWithAutoGenerateInterval(\DateTimeImmutable $now): bool
    {
        $qb = $this->scheduledRuns($now)->join('owner.activeAiProviderSettings', 'connection');
        ReadyAiConnectionDql::restrictToReady($qb, 'connection');

        return self::hasAnyRow($qb);
    }

    /**
     * Every active account that scheduled its profile; the finder decides which of them are due right now.
     *
     * @return list<RecommendationSettings>
     */
    public function findWithProfileInterval(\DateTimeImmutable $now): array
    {
        /** @var list<RecommendationSettings> $rows */
        $rows = $this->scheduledProfiles($now)->addSelect('owner')->getQuery()->getResult();

        return $rows;
    }

    /**
     * Whether an account findWithProfileInterval() returns has a connection that builds profiles: its pick, else its
     * active one, ready to write text, as ProfileConnections decides.
     */
    public function hasReadyWithProfileInterval(\DateTimeImmutable $now): bool
    {
        $qb = $this->scheduledProfiles($now)->join(
            AiProviderSettings::class,
            'connection',
            Join::WITH,
            'connection.id = COALESCE(IDENTITY(s.profileConnection), IDENTITY(owner.activeAiProviderSettings))',
        );
        ReadyAiConnectionDql::restrictToReadyToWriteText($qb, 'connection');

        return self::hasAnyRow($qb);
    }

    private function scheduledRuns(\DateTimeImmutable $now): QueryBuilder
    {
        return $this->withActiveOwner($now)->andWhere('s.autoGenerateIntervalHours IS NOT NULL');
    }

    private function scheduledProfiles(\DateTimeImmutable $now): QueryBuilder
    {
        return $this->withActiveOwner($now)->andWhere('s.profileTuning.intervalHours IS NOT NULL');
    }

    private function withActiveOwner(\DateTimeImmutable $now): QueryBuilder
    {
        $qb = $this->createQueryBuilder('s')->join('s.user', 'owner');
        ActiveAccountDql::restrict($qb, 'owner', $now);

        return $qb;
    }

    private static function hasAnyRow(QueryBuilder $qb): bool
    {
        return [] !== $qb->select('s.id')->setMaxResults(1)->getQuery()->getArrayResult();
    }
}
