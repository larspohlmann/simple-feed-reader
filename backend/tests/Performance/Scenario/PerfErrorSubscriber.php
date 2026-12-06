<?php

declare(strict_types=1);

namespace App\Tests\Performance\Scenario;

use PHPUnit\Event\Test\Errored;
use PHPUnit\Event\Test\ErroredSubscriber;

final readonly class PerfErrorSubscriber implements ErroredSubscriber
{
    public function notify(Errored $event): void
    {
        PerfRun::recordBrokenTest($event->test()->id());
    }
}
