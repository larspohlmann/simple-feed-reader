<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Enum\PlannedTask;
use App\Service\Operations\Maintenance\MaintenanceSweep\MaintenanceSweepInterface;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/** A maintenance sweep that records the deadlines it was run with. */
#[AsTaggedItem(index: 'recording')]
final class RecordingMaintenanceSweep implements MaintenanceSweepInterface
{
    /** @var list<\DateTimeImmutable> */
    public array $deadlines = [];

    /** @var list<PlannedTask> */
    private array $tasks;

    public function __construct(PlannedTask ...$tasks)
    {
        $this->tasks = [] === $tasks ? [PlannedTask::Digests] : array_values($tasks);
    }

    public static function ran(): RecordingSweepReport
    {
        return new RecordingSweepReport(true);
    }

    public static function idle(): RecordingSweepReport
    {
        return new RecordingSweepReport(false);
    }

    /** @return list<PlannedTask> */
    public function plannedTasks(): array
    {
        return $this->tasks;
    }

    public function run(\DateTimeImmutable $deadline): RecordingSweepReport
    {
        $this->deadlines[] = $deadline;

        return self::ran();
    }

    public function idleReport(): RecordingSweepReport
    {
        return self::idle();
    }
}
