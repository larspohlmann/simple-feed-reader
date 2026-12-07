<?php

declare(strict_types=1);

namespace App\Tests\Http\Admin;

use App\Http\Admin\SelfUpdateStatusJson;
use App\Service\Operations\Redis\Model\RedisChoice;
use App\Service\Operations\SelfUpdate\Model\SelfUpdatePhase;
use App\Service\Operations\SelfUpdate\Model\SelfUpdateStatusModel;
use App\Service\Operations\SelfUpdate\Model\UpdateRunModel;
use PHPUnit\Framework\TestCase;

final class SelfUpdateStatusJsonTest extends TestCase
{
    public function testARunningRunHasAStartButNoFinishOrExitCode(): void
    {
        $run = new UpdateRunModel(
            'abc',
            SelfUpdatePhase::Running,
            new \DateTimeImmutable('2026-10-31T10:00:00+00:00'),
            null,
            null,
        );

        self::assertSame(
            [
                'updaterPresent' => true,
                'phase' => 'running',
                'startedAt' => '2026-10-31T10:00:00+00:00',
                'finishedAt' => null,
                'exitCode' => null,
                'log' => 'pulling images',
                'redisChoice' => 'enabled',
            ],
            SelfUpdateStatusJson::from(
                new SelfUpdateStatusModel(true, SelfUpdatePhase::Running, $run, 'pulling images', RedisChoice::Enabled),
            ),
        );
    }

    public function testARunWithoutAStartTimeSendsNullForIt(): void
    {
        $run = new UpdateRunModel(
            'abc',
            SelfUpdatePhase::Failed,
            null,
            new \DateTimeImmutable('2026-10-31T10:05:00+00:00'),
            2,
        );

        $json = SelfUpdateStatusJson::from(
            new SelfUpdateStatusModel(false, SelfUpdatePhase::Failed, $run, '', RedisChoice::Undecided),
        );

        self::assertNull($json['startedAt']);
        self::assertSame('2026-10-31T10:05:00+00:00', $json['finishedAt']);
        self::assertSame(2, $json['exitCode']);
        self::assertSame('undecided', $json['redisChoice']);
    }
}
