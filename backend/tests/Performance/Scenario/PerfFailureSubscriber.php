<?php

declare(strict_types=1);

namespace App\Tests\Performance\Scenario;

use PHPUnit\Event\Test\Failed;
use PHPUnit\Event\Test\FailedSubscriber;

final readonly class PerfFailureSubscriber implements FailedSubscriber
{
    public function notify(Failed $event): void
    {
        PerfRun::recordBrokenTest($event->test()->id());
    }
}
