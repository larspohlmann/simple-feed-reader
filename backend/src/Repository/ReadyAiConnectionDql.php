<?php

declare(strict_types=1);

namespace App\Repository;

use Doctrine\ORM\QueryBuilder;

/** `AiReadiness` in DQL, for the checks that ask whether any account has a connection a sweep would use. */
final class ReadyAiConnectionDql
{
    public static function restrictToReady(QueryBuilder $qb, string $connectionAlias): void
    {
        $qb->andWhere(\sprintf('%s.chosenModel.model IS NOT NULL', $connectionAlias));
    }

    public static function restrictToReadyToWriteText(QueryBuilder $qb, string $connectionAlias): void
    {
        self::restrictToReady($qb, $connectionAlias);
        $qb->andWhere(\sprintf('%s.chosenModel.scoringProtocol IS NULL', $connectionAlias));
    }

    private function __construct()
    {
    }
}
