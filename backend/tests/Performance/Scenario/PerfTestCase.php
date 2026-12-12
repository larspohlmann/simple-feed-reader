<?php

declare(strict_types=1);

namespace App\Tests\Performance\Scenario;

use App\Entity\User;
use App\Service\Foundation\Clock\NaiveUtcClock;
use App\Tests\DbTestCase;
use App\Tests\Performance\Plan\AllowList;
use App\Tests\Performance\Plan\ExplainableStatements;
use App\Tests\Performance\Plan\HardRules;
use App\Tests\Performance\Plan\PlanPin;
use App\Tests\Performance\Plan\PlanReader;
use App\Tests\Performance\Plan\QueryOrigin;
use App\Tests\Performance\Plan\ScenarioKind;
use App\Tests\Performance\Plan\SchemaTables;
use App\Tests\Performance\Plan\StatementPlan;
use App\Tests\Performance\Seed\PerfDataset;
use App\Tests\Performance\Seed\SeedMarker;
use Doctrine\Bundle\DoctrineBundle\Middleware\BacktraceDebugDataHolder;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

abstract class PerfTestCase extends DbTestCase
{
    use ClockSensitiveTrait;

    private const string CONNECTION_NAME = 'default';

    /** Seeded ages count back from the seed date, so every window reads the data the seeders laid out for it (#2891). */
    protected function setUp(): void
    {
        parent::setUp();
        self::mockTime(SeedMarker::readSeededOn($this->entityManager->getConnection()));
    }

    protected function now(): \DateTimeImmutable
    {
        return $this->service(NaiveUtcClock::class)->now();
    }

    /** @return list<CapturedStatement> */
    protected function captureStatements(callable $scenario): array
    {
        $debugData = self::getContainer()->get('doctrine.debug_data_holder');
        self::assertInstanceOf(BacktraceDebugDataHolder::class, $debugData);
        $debugData->reset();

        $startedAt = hrtime(true);
        $scenario();
        PerfRun::recordTiming($this->scenarioName(), (hrtime(true) - $startedAt) / 1e6);

        $statements = [];
        foreach ($debugData->getData()[self::CONNECTION_NAME] ?? [] as $record) {
            $sql = $record['sql'] ?? null;
            if (!is_string($sql)) {
                throw new \LogicException('The debug data holder kept a query record without SQL.');
            }
            if (ExplainableStatements::isExplained($sql)) {
                $statements[] = $this->buildStatement($sql, $record);
            }
        }

        return $statements;
    }

    /** @param list<CapturedStatement> $statements */
    protected function assertPlans(ScenarioKind $kind, array $statements, PlanPin ...$pins): void
    {
        $connection = $this->entityManager->getConnection();
        $schemaTables = new SchemaTables($connection->createSchemaManager()->listTableNames());
        $hardRules = new HardRules(new AllowList());

        $plansByOrigin = [];
        $findings = [];
        foreach ($statements as $statement) {
            $plan = $this->explain($connection, $statement);
            $plansByOrigin[$statement->origin][] = $plan;
            foreach ($schemaTables->collectUnknownTables($plan) as $table) {
                $findings[] = $statement->origin . ': EXPLAIN names ' . $table
                    . ', neither a schema table nor a virtual one, so the hard rules cannot judge it';
            }
            foreach ($hardRules->violations($kind, $statement->origin, $plan) as $violation) {
                $findings[] = $statement->origin . ': ' . $violation;
            }
        }
        foreach ($pins as $pin) {
            array_push($findings, ...$pin->collectViolations($plansByOrigin));
        }

        $this->failOnFindings(array_values(array_unique($findings)));
    }

    protected function assertScenario(ScenarioKind $kind, callable $scenario, PlanPin ...$pins): void
    {
        $statements = $this->captureStatements($scenario);

        self::assertNotSame([], $statements);
        $this->assertPlans($kind, $statements, ...$pins);
    }

    /**
     * @template T of object
     * @param class-string<T> $class
     * @return T
     */
    protected function service(string $class): object
    {
        $service = self::getContainer()->get($class);
        self::assertInstanceOf($class, $service);

        return $service;
    }

    protected function mainUser(): User
    {
        $user = $this->entityManager->find(User::class, PerfDataset::MAIN_USER_ID);
        self::assertInstanceOf(User::class, $user);

        return $user;
    }

    protected function seededIds(): SeededIds
    {
        return new SeededIds($this->entityManager->getConnection());
    }

    /** @param array<mixed> $record a doctrine.debug_data_holder query record */
    private function buildStatement(string $sql, array $record): CapturedStatement
    {
        $parameters = $record['params'] ?? [];
        $types = $record['types'] ?? [];
        $backtrace = $record['backtrace'] ?? null;
        if (!is_array($parameters) || !is_array($types) || !is_array($backtrace)) {
            throw new \LogicException('The debug data holder kept no parameters, types or backtrace for ' . $sql);
        }
        ksort($parameters);
        ksort($types);
        $origin = QueryOrigin::fromBacktrace($this->readFrames($backtrace));

        return new CapturedStatement($sql, array_values($parameters), array_values($types), $origin);
    }

    /**
     * @param array<mixed> $backtrace
     * @return list<array{class?: string, function?: string}>
     */
    private function readFrames(array $backtrace): array
    {
        $frames = [];
        foreach ($backtrace as $frame) {
            $class = is_array($frame) ? ($frame['class'] ?? null) : null;
            $function = is_array($frame) ? ($frame['function'] ?? null) : null;
            $frames[] = is_string($class) && is_string($function) ? ['class' => $class, 'function' => $function] : [];
        }

        return $frames;
    }

    private function explain(Connection $connection, CapturedStatement $statement): StatementPlan
    {
        $types = array_map(
            static fn (mixed $type): ParameterType => $type instanceof ParameterType
                ? $type
                : throw new \LogicException('A captured parameter type is no ParameterType: ' . get_debug_type($type)),
            $statement->types,
        );
        $explainJson = $connection->fetchOne('EXPLAIN FORMAT=JSON ' . $statement->sql, $statement->parameters, $types);
        if (!is_string($explainJson)) {
            throw new \LogicException('EXPLAIN FORMAT=JSON returned no document for ' . $statement->sql);
        }

        return (new PlanReader())->parsePlan($explainJson, $statement->sql);
    }

    /** @param list<string> $findings */
    private function failOnFindings(array $findings): void
    {
        if ($findings !== []) {
            $count = count($findings);
            self::fail(sprintf("%s: %d finding(s):\n%s", $this->scenarioName(), $count, implode("\n", $findings)));
        }
        $this->addToAssertionCount(1);
    }

    private function scenarioName(): string
    {
        return substr((string) strrchr('\\' . static::class, '\\'), 1) . '::' . $this->name();
    }
}
