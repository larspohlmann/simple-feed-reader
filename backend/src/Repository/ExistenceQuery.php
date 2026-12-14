<?php

declare(strict_types=1);

namespace App\Repository;

use Doctrine\ORM\QueryBuilder;

final class ExistenceQuery
{
    public static function hasAnyRow(QueryBuilder $qb): bool
    {
        return [] !== $qb->setMaxResults(1)->getQuery()->getArrayResult();
    }

    private function __construct()
    {
    }
}
