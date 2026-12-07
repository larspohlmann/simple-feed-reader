<?php

declare(strict_types=1);

namespace App\Service\Library\ListCache;

final readonly class ListCacheMarks
{
    private const int FLAG_TTL_SECONDS = 1296000;

    public function __construct(private ListCacheConnection $connection)
    {
    }

    public function markUserDirty(int $userId): void
    {
        $this->connection->run(
            fn (\Redis $redis): mixed => $redis->sAdd($this->connection->formatKey('dirty'), (string) $userId),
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

            return \is_array($userIds)
                ? array_map(intval(...), array_values(array_filter($userIds, \is_string(...))))
                : [];
        }, []);
    }

    public function markContentChanged(): void
    {
        $this->connection->run(
            fn (\Redis $redis): mixed => $redis->set(
                $this->connection->formatKey('content'),
                '1',
                ['EX' => self::FLAG_TTL_SECONDS],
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
