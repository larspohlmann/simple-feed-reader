<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Middleware;

/**
 * Records every SQL statement run, so a test can count queries: an N+1 returns the same body as one batched read.
 * Fetch it after the request you measure: each request after a client's first reboots the kernel, whose connection
 * reports to a new recorder, so one fetched earlier records nothing.
 */
final class QueryRecorder implements Middleware
{
    /**
     * DoctrineBundle builds the connection with a per-connection clone registered under this id; the plain class id is
     * an unwired instance that records nothing.
     */
    public const SERVICE_ID = self::class . '.default';

    /** @var list<string> */
    private array $queries = [];

    private ?string $failingNeedle = null;

    /** @var array{needle: string, interruption: \Closure(): void}|null */
    private ?array $interruption = null;

    public function wrap(Driver $driver): Driver
    {
        return new QueryRecorderDriver($driver, $this);
    }

    public function record(string $sql): void
    {
        $this->queries[] = $sql;

        if (null !== $this->interruption && $this->contains($sql, $this->interruption['needle'])) {
            $interruption = $this->interruption['interruption'];
            $this->interruption = null;
            $interruption();
        }

        if (null !== $this->failingNeedle && $this->contains($sql, $this->failingNeedle)) {
            throw new SimulatedFailure(\sprintf('A statement containing "%s" was made to fail.', $this->failingNeedle));
        }
    }

    public function failQueriesMatching(string $needle): void
    {
        $this->failingNeedle = $needle;
    }

    /**
     * Runs the interruption once, right before the first statement containing the needle: another process's write.
     *
     * @param \Closure(): void $interruption
     */
    public function interruptBefore(string $needle, \Closure $interruption): void
    {
        $this->interruption = ['needle' => $needle, 'interruption' => $interruption];
    }

    public function reset(): void
    {
        $this->queries = [];
    }

    /**
     * Every statement executed since the last reset.
     *
     * @return list<string>
     */
    public function queries(): array
    {
        return $this->queries;
    }

    /**
     * The statements whose first FROM names the table, so a subquery that only mentions it is not counted.
     *
     * @return list<string>
     */
    public function queriesSelectingFrom(string $table): array
    {
        return array_values(array_filter(
            $this->queries,
            static fn (string $sql): bool => preg_match('/\bFROM (\w+)/i', $sql, $match) === 1
                && strtolower($match[1]) === strtolower($table),
        ));
    }

    /** @return list<string> */
    public function queriesMatching(string $needle): array
    {
        return array_values(array_filter(
            $this->queries,
            fn (string $sql): bool => $this->contains($sql, $needle),
        ));
    }

    private function contains(string $sql, string $needle): bool
    {
        return str_contains(strtolower($sql), strtolower($needle));
    }
}
