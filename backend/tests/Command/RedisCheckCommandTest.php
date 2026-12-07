<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Command\RedisCheckCommand;
use App\Service\Operations\Redis\Factory\RedisConnectionFactory;
use App\Service\Operations\Redis\RedisProbe;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class RedisCheckCommandTest extends TestCase
{
    private function runCheck(string $url): CommandTester
    {
        $tester = new CommandTester(new RedisCheckCommand(new RedisProbe(new RedisConnectionFactory($url))));
        $tester->execute([]);

        return $tester;
    }

    public function testUnconfiguredSucceeds(): void
    {
        $tester = $this->runCheck('');

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringContainsString('Redis is not configured.', $tester->getDisplay());
    }

    public function testUnreachableFails(): void
    {
        $tester = $this->runCheck('redis://127.0.0.1:1');

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringNotContainsString('reachable.', $tester->getDisplay());
    }

    public function testReachableSucceeds(): void
    {
        $url = (string) getenv('REDIS_URL');
        if ('' === $url) {
            self::markTestSkipped('REDIS_URL is empty on this leg; the reachable check runs against Docker.');
        }

        $tester = $this->runCheck($url);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringContainsString('Redis is reachable.', $tester->getDisplay());
    }
}
