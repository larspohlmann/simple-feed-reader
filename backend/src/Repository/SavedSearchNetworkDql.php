<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\SavedSearchNetworkInclusion;

/** "The feed is no social network's, or :user lets its network into saved searches". The caller binds :user. */
final class SavedSearchNetworkDql
{
    private function __construct()
    {
    }

    public static function buildIncluded(string $feedAlias): string
    {
        return \sprintf(
            '(%1$s.network IS NULL OR EXISTS (SELECT 1 FROM %2$s %3$s WHERE %3$s.user = :user '
            . 'AND %3$s.network = %1$s.network))',
            $feedAlias,
            SavedSearchNetworkInclusion::class,
            'networkInclusion' . ucfirst($feedAlias),
        );
    }
}
