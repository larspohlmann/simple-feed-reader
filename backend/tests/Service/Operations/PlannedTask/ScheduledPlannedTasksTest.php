<?php

declare(strict_types=1);

namespace App\Tests\Service\Operations\PlannedTask;

use App\Enum\PlannedTask;
use App\Service\Operations\PlannedTask\ScheduledPlannedTasks;
use App\Service\Operations\Worker\WorkerSchedule;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Scheduler\Attribute\AsPeriodicTask;

final class ScheduledPlannedTasksTest extends TestCase
{
    public function testEveryPeriodicTaskMapsToItsOwnPlannedTask(): void
    {
        $tasks = [];
        foreach ($this->periodicTaskAttributes() as $class => $attribute) {
            $task = new ScheduledPlannedTasks()->findTask($class);
            self::assertNotNull($task, $class . ' maps to no planned task');
            $tasks[] = $task;
        }

        self::assertCount(23, $tasks);
        self::assertSame($tasks, array_values(array_unique($tasks, SORT_REGULAR)));
    }

    public function testEveryPeriodicTaskFrequencyMatchesItsPlannedTask(): void
    {
        foreach ($this->periodicTaskAttributes() as $class => $attribute) {
            $task = new ScheduledPlannedTasks()->findTask($class);
            self::assertInstanceOf(PlannedTask::class, $task);

            self::assertSame(
                $task->frequencySeconds(),
                $this->parseFrequencySeconds((string) $attribute->frequency),
                $class,
            );
        }
    }

    public function testAnUnknownServiceMapsToNoTask(): void
    {
        self::assertNull(new ScheduledPlannedTasks()->findTask(WorkerSchedule::class));
    }

    private function parseFrequencySeconds(string $frequency): int
    {
        $interval = \DateInterval::createFromDateString($frequency);
        self::assertNotFalse($interval);
        $epoch = new \DateTimeImmutable('@0');

        return $epoch->add($interval)->getTimestamp();
    }

    /** @return array<class-string, AsPeriodicTask> */
    private function periodicTaskAttributes(): array
    {
        $attributes = [];
        foreach (glob(__DIR__ . '/../../../../src/Service/Operations/Worker/*.php') ?: [] as $file) {
            /** @var class-string $class */
            $class = 'App\\Service\\Operations\\Worker\\' . basename($file, '.php');
            $found = new \ReflectionClass($class)->getAttributes(AsPeriodicTask::class);
            if ([] !== $found) {
                $attributes[$class] = $found[0]->newInstance();
            }
        }

        return $attributes;
    }
}
