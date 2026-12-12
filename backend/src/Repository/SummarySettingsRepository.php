<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\SummarySettings;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<SummarySettings> */
final class SummarySettingsRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, SummarySettings::class);
    }

    public function findForUser(User $user): ?SummarySettings
    {
        return $this->find($user->requireId());
    }
}
