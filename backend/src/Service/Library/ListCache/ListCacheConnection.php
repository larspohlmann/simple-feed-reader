<?php

declare(strict_types=1);

namespace App\Service\Library\ListCache;

use App\Service\Operations\Redis\Factory\RedisConnectionFactory;
use Monolog\Attribute\WithMonologChannel;
use Psr\Log\LoggerInterface;
use Symfony\Component\Cache\Exception\CacheException;
use Symfony\Component\Cache\Exception\InvalidArgumentException as CacheConnectionException;
use Symfony\Contracts\Service\ResetInterface;

#[WithMonologChannel('cache')]
final class ListCacheConnection implements ResetInterface
{
    public const int TTL_SECONDS = 1296000;

    private ?\Redis $connection = null;

    private bool $down = false;

    public function __construct(
        private readonly RedisConnectionFactory $connectionFactory,
        private readonly LoggerInterface $logger,
        private readonly string $listCachePrefix,
        private readonly string $listCacheRelease,
    ) {
    }

    public function isAvailable(): bool
    {
        return !$this->down && $this->connectionFactory->isConfigured();
    }

    public function reset(): void
    {
        $this->connection = null;
        $this->down = false;
    }

    /**
     * @return list<string>
     */
    public static function collectStrings(mixed $reply): array
    {
        return \is_array($reply) ? array_values(array_filter($reply, \is_string(...))) : [];
    }

    public function formatKey(string $name): string
    {
        return $this->listCachePrefix . $name;
    }

    public function formatReleaseKey(string $name): string
    {
        return $this->formatKey($this->listCacheRelease . ':' . $name);
    }

    /**
     * @template Result
     *
     * @param \Closure(\Redis): Result $operation
     * @param Result                   $fallback
     *
     * @return Result
     */
    public function run(\Closure $operation, mixed $fallback): mixed
    {
        if (!$this->isAvailable()) {
            return $fallback;
        }

        try {
            return $operation($this->connection ??= $this->connectionFactory->buildConnection());
        } catch (\RedisException | CacheException | CacheConnectionException $exception) {
            $this->down = true;
            $this->connection = null;
            $this->logger->warning(
                'The list cache is unreachable; lists are served from the database.',
                ['exception' => $exception],
            );

            return $fallback;
        }
    }
}
