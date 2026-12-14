<?php

declare(strict_types=1);

namespace App\Tests\Service\Curation\YourStream\FeatureUse;

use App\Entity\YourStreamTuning;
use App\Enum\PlannedTask;
use App\Repository\YourStreamStateRepository;
use App\Service\Curation\YourStream\FeatureUse\YourStreamInUse;
use App\Service\Foundation\Clock\NaiveUtcClock;
use App\Tests\DbTestCase;
use App\Tests\Support\SeedsUsers;
use App\Tests\Support\StoresYourStreamTuning;

final class YourStreamInUseTest extends DbTestCase
{
    use SeedsUsers;
    use StoresYourStreamTuning;

    public function testNamesBothYourStreamTasks(): void
    {
        self::assertSame([PlannedTask::YourStream, PlannedTask::YourStreamWords], $this->check()->plannedTasks());
    }

    public function testYourStreamIsNotInUseWithoutAnAccount(): void
    {
        self::assertFalse($this->check()->isInUse());
    }

    public function testYourStreamIsInUseForAnAccountAtTheDefaults(): void
    {
        $this->user('default@example.com');

        self::assertTrue($this->check()->isInUse());
    }

    public function testYourStreamIsInUseForAnAccountThatSwitchedItOn(): void
    {
        $this->storeYourStreamTuning($this->user('on@example.com'), $this->tuning(true));

        self::assertTrue($this->check()->isInUse());
    }

    public function testYourStreamIsNotInUseWhenEveryAccountSwitchedItOff(): void
    {
        $this->storeYourStreamTuning($this->user('off@example.com'), $this->tuning(false));

        self::assertFalse($this->check()->isInUse());
    }

    private function tuning(bool $enabled): YourStreamTuning
    {
        return new YourStreamTuning($enabled, YourStreamTuning::defaults()->getPrecision());
    }

    private function check(): YourStreamInUse
    {
        $states = self::getContainer()->get(YourStreamStateRepository::class);
        $clock = self::getContainer()->get(NaiveUtcClock::class);
        self::assertInstanceOf(YourStreamStateRepository::class, $states);
        self::assertInstanceOf(NaiveUtcClock::class, $clock);

        return new YourStreamInUse($states, $clock);
    }
}
