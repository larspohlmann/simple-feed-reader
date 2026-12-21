<?php

declare(strict_types=1);

namespace App\Tests\Doctrine;

use App\Entity\Feed;
use App\Entity\SocialLike;
use App\Tests\DbTestCase;

/** Runs on whichever engine the suite runs on: the function renders differently on SQLite and MySQL. */
final class LatestInstantFunctionTest extends DbTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->entityManager->persist(new Feed('https://latest-instant.example/feed.xml'));
        $this->entityManager->flush();
    }

    public function testTheNewestOfThreeInstantsWins(): void
    {
        self::assertSame(
            '2026-12-03 08:00:00',
            $this->latestOf(['2026-12-01 09:00:00', '2026-12-03 08:00:00', '2026-12-02 10:00:00']),
        );
    }

    public function testAMissingInstantIsSkipped(): void
    {
        self::assertSame('2026-12-01 09:00:00', $this->latestOf([null, '2026-12-01 09:00:00', null]));
    }

    public function testNoInstantAtAllIsNull(): void
    {
        self::assertNull($this->latestOf([null, null]));
    }

    public function testASubselectThatFindsNothingCountsAsMissing(): void
    {
        $latest = $this->entityManager
            ->createQuery(\sprintf(
                'SELECT LATEST_INSTANT(:instant, (SELECT MAX(socialLike.likedAt) FROM %s socialLike)) FROM %s feed',
                SocialLike::class,
                Feed::class,
            ))
            ->setParameter('instant', '2026-12-01 09:00:00')
            ->getSingleScalarResult();

        self::assertSame('2026-12-01 09:00:00', $latest);
    }

    /** @param list<string|null> $instants */
    private function latestOf(array $instants): mixed
    {
        $names = array_map(static fn (int $index): string => ':instant' . $index, array_keys($instants));
        $query = $this->entityManager->createQuery(\sprintf(
            'SELECT LATEST_INSTANT(%s) FROM %s feed',
            implode(', ', $names),
            Feed::class,
        ));
        foreach ($instants as $index => $instant) {
            $query->setParameter('instant' . $index, $instant);
        }

        return $query->getSingleScalarResult();
    }
}
