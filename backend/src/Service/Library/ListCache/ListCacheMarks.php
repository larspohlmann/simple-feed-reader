<?php

declare(strict_types=1);

namespace App\Service\Library\ListCache;

final readonly class ListCacheMarks
{
    public function __construct(private ListCacheConnection $connection)
    {
    }

    public function markUserDirty(int $userId): void
    {
        $this->markUsersDirty([$userId]);
    }

    /**
     * @param list<int> $userIds
     */
    public function markUsersDirty(array $userIds): void
    {
        if ([] === $userIds) {
            return;
        }

        $this->connection->run(
            fn (\Redis $redis): mixed => $redis->sAddArray(
                $this->connection->formatKey('dirty'),
                array_map(strval(...), $userIds),
            ),
            false,
        );
    }

    /**
     * @return list<int>
     */
    public function takeDirtyUsers(int $limit): array
    {
        return $this->connection->run(function (\Redis $redis) use ($limit): array {
            $userIds = $redis->sPop($this->connection->formatKey('dirty'), $limit);

            return array_map(intval(...), ListCacheConnection::collectStrings($userIds));
        }, []);
    }

    public function markContentChanged(): void
    {
        $this->connection->run(
            fn (\Redis $redis): mixed => $redis->set(
                $this->connection->formatKey('content'),
                '1',
                ['EX' => ListCacheConnection::TTL_SECONDS],
            ),
            false,
        );
    }

    public function takeContentChanged(): bool
    {
        return $this->connection->run(
            fn (\Redis $redis): bool => \is_string($redis->getDel($this->connection->formatKey('content'))),
            false,
        );
    }
}
