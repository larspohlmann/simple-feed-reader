<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Rule;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Rule>
 */
final class RuleDigestRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Rule::class);
    }

    /** @return int the rows changed; MySQL counts none when the flag already had that value */
    public function changeDigestInclusion(int $userId, int $ruleId, bool $includeInDigest): int
    {
        return (int) $this->getEntityManager()->getConnection()->executeStatement(
            'UPDATE rule SET include_in_digest = ? WHERE user_id = ? AND id = ?',
            [$includeInDigest, $userId, $ruleId],
            [Types::BOOLEAN, Types::INTEGER, Types::INTEGER],
        );
    }
}
