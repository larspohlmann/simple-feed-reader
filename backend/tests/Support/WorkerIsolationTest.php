<?php

declare(strict_types=1);

namespace App\Tests\Support;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Dotenv\Dotenv;

use function getenv;
use function putenv;

// No #[CoversClass]: phpunit.dist.xml scopes <source> to src/, so a test-support
// class is not a valid coverage target and the attribute warns under coverage.
final class WorkerIsolationTest extends TestCase
{
    private const array TOUCHED_NAMES = ['TEST_TOKEN', 'DATABASE_URL', 'CACHE_DIRECTORY', 'SYMFONY_DOTENV_VARS'];

    /** @var array<mixed> */
    private array $savedServer = [];

    /** @var array<mixed> */
    private array $savedEnv = [];

    /** @var array<string, string|false> */
    private array $savedProcessEnv = [];

    protected function setUp(): void
    {
        $this->savedServer = $_SERVER;
        $this->savedEnv = $_ENV;

        foreach (self::TOUCHED_NAMES as $name) {
            $this->savedProcessEnv[$name] = getenv($name);
        }
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->savedServer;
        $_ENV = $this->savedEnv;

        foreach ($this->savedProcessEnv as $name => $value) {
            putenv($value === false ? $name : $name . '=' . $value);
        }
    }

    public function testAWorkerIsolatesItsDatabaseAndCacheDirectory(): void
    {
        $this->startWorker('3', 'APP_ENV,DATABASE_URL,CACHE_DIRECTORY');

        WorkerIsolation::applyToEnvironment();

        self::assertSame('sqlite:///var/data_test3.db', $_SERVER['DATABASE_URL']);
        self::assertSame('/pools/app-sqlite3', $_SERVER['CACHE_DIRECTORY']);
    }

    public function testAnIsolatedValueIsNoLongerDotenvsToOverwrite(): void
    {
        $this->startWorker('3', 'APP_ENV,DATABASE_URL,CACHE_DIRECTORY,MIGRATION_DATABASE_URL');

        WorkerIsolation::applyToEnvironment();

        self::assertSame('APP_ENV,MIGRATION_DATABASE_URL', $_SERVER['SYMFONY_DOTENV_VARS']);
        self::assertSame('APP_ENV,MIGRATION_DATABASE_URL', $_ENV['SYMFONY_DOTENV_VARS']);
        self::assertSame('APP_ENV,MIGRATION_DATABASE_URL', getenv('SYMFONY_DOTENV_VARS'));
    }

    public function testALaterDotenvLoadKeepsTheIsolatedValues(): void
    {
        $this->startWorker('3', 'DATABASE_URL,CACHE_DIRECTORY');
        WorkerIsolation::applyToEnvironment();

        (new Dotenv())->populate(['DATABASE_URL' => 'sqlite:///var/data_test.db', 'CACHE_DIRECTORY' => '/pools/app']);

        self::assertSame('sqlite:///var/data_test3.db', $_SERVER['DATABASE_URL']);
        self::assertSame('/pools/app-sqlite3', $_SERVER['CACHE_DIRECTORY']);
    }

    public function testDotenvsVariableListMayEndUpEmpty(): void
    {
        $this->startWorker('3', 'DATABASE_URL,CACHE_DIRECTORY');

        WorkerIsolation::applyToEnvironment();

        self::assertSame('', $_SERVER['SYMFONY_DOTENV_VARS']);
    }

    public function testASerialRunKeepsItsDatabaseFile(): void
    {
        $this->startSerialRun('APP_ENV,DATABASE_URL,CACHE_DIRECTORY');

        WorkerIsolation::applyToEnvironment();

        self::assertSame('sqlite:///var/data_test.db', $_SERVER['DATABASE_URL']);
        self::assertSame('/pools/app-sqlite', $_SERVER['CACHE_DIRECTORY']);
    }

    public function testRunsOnTwoEnginesShareNoCacheDirectory(): void
    {
        $this->startWorker('3', 'APP_ENV,DATABASE_URL,CACHE_DIRECTORY');
        $this->exportEverywhere('DATABASE_URL', 'mysql://reader:secret@127.0.0.1:3306/reader?charset=utf8mb4');

        WorkerIsolation::applyToEnvironment();

        self::assertSame('/pools/app-mysql3', $_SERVER['CACHE_DIRECTORY']);
    }

    private function startWorker(string $workerToken, string $dotenvVariables): void
    {
        $this->exportRunEnvironment($workerToken, $dotenvVariables);
    }

    private function startSerialRun(string $dotenvVariables): void
    {
        $this->exportRunEnvironment('', $dotenvVariables);
    }

    private function exportRunEnvironment(string $workerToken, string $dotenvVariables): void
    {
        $this->exportEverywhere('TEST_TOKEN', $workerToken);
        $this->exportEverywhere('DATABASE_URL', 'sqlite:///var/data_test.db');
        $this->exportEverywhere('CACHE_DIRECTORY', '/pools/app');
        $this->exportEverywhere('SYMFONY_DOTENV_VARS', $dotenvVariables);
    }

    private function exportEverywhere(string $name, string $value): void
    {
        $_SERVER[$name] = $value;
        $_ENV[$name] = $value;
        putenv($name . '=' . $value);
    }
}
