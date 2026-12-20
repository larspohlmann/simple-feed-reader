<?php

declare(strict_types=1);

namespace App\Tests\Doctrine;

use App\Entity\EntryState;
use App\Tests\DbTestCase;
use Doctrine\DBAL\Platforms\SQLitePlatform;

/** SQLite has no GREATEST, and both engines' many-argument maximum is null as soon as one argument is. */
final class LatestInstantRenderingTest extends DbTestCase
{
    public function testEachEngineTakesItsMaximumOverCoalescedArgumentsAndNullsTheFloorAgain(): void
    {
        $sql = $this->entityManager
            ->createQuery(\sprintf('SELECT LATEST_INSTANT(es.likedAt, es.keptAt) FROM %s es', EntryState::class))
            ->getSQL();
        self::assertIsString($sql);

        $maximum = $this->entityManager->getConnection()->getDatabasePlatform() instanceof SQLitePlatform
            ? 'MAX'
            : 'GREATEST';
        self::assertMatchesRegularExpression(
            \sprintf(
                "/NULLIF\(%s\(COALESCE\(\w+\.liked_at, '1000-01-01 00:00:00'\),"
                . " COALESCE\(\w+\.kept_at, '1000-01-01 00:00:00'\)\), '1000-01-01 00:00:00'\)/",
                $maximum,
            ),
            $sql,
        );
        self::assertStringNotContainsString('LATEST_INSTANT', $sql);
    }
}
