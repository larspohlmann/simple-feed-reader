<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Entity\User;
use App\Repository\ExistenceQuery;
use App\Tests\DbTestCase;
use App\Tests\Support\SeedsUsers;
use Doctrine\ORM\QueryBuilder;

final class ExistenceQueryTest extends DbTestCase
{
    use SeedsUsers;

    public function testAnEmptyResultHasNoRow(): void
    {
        self::assertFalse(ExistenceQuery::hasAnyRow($this->userIds()));
    }

    public function testAMatchingRowIsFound(): void
    {
        $this->user('reader@example.com');

        self::assertTrue(ExistenceQuery::hasAnyRow($this->userIds()));
    }

    public function testTheQueryReadsAtMostOneRow(): void
    {
        $qb = $this->userIds();

        ExistenceQuery::hasAnyRow($qb);

        self::assertSame(1, $qb->getMaxResults());
    }

    private function userIds(): QueryBuilder
    {
        return $this->entityManager->createQueryBuilder()->select('u.id')->from(User::class, 'u');
    }
}
