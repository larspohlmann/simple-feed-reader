<?php

declare(strict_types=1);

namespace App\Tests\Service\Social\Media;

use App\Service\Social\Media\Exception\MediaStillProcessingException;
use App\Service\Social\Media\MediaProcessingWait;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

final class MediaProcessingWaitTest extends TestCase
{
    public function testAResultOnTheFirstAttemptNeedsNoSleep(): void
    {
        $clock = new MockClock('2026-12-20 12:00:00 UTC');
        $started = $clock->now();

        $result = new MediaProcessingWait($clock)->awaitResult(static fn (): string => 'ready', 'Still going.');

        self::assertSame('ready', $result);
        self::assertSame(0, $clock->now()->getTimestamp() - $started->getTimestamp());
    }

    public function testItAsksOnceASecondUntilTheResultArrives(): void
    {
        $clock = new MockClock('2026-12-20 12:00:00 UTC');
        $started = $clock->now();
        $attempts = 0;

        $result = new MediaProcessingWait($clock)->awaitResult(
            static function () use (&$attempts): ?int {
                return ++$attempts < 4 ? null : $attempts;
            },
            'Still going.',
        );

        self::assertSame(4, $result);
        self::assertSame(3, $clock->now()->getTimestamp() - $started->getTimestamp());
    }

    public function testItGivesUpAfterThirtySecondsWithoutSleepingAfterTheLastAttempt(): void
    {
        $clock = new MockClock('2026-12-20 12:00:00 UTC');
        $started = $clock->now();
        $attempts = 0;

        try {
            new MediaProcessingWait($clock)->awaitResult(
                static function () use (&$attempts): ?string {
                    ++$attempts;

                    return null;
                },
                'The network is still working.',
            );
            self::fail('The wait must give up.');
        } catch (MediaStillProcessingException $exception) {
            self::assertSame('The network is still working.', $exception->getMessage());
            self::assertSame(31, $attempts);
            self::assertSame(30, $clock->now()->getTimestamp() - $started->getTimestamp());
        }
    }
}
