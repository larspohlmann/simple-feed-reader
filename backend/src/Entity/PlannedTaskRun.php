<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\PlannedTask;
use App\Enum\PlannedTaskDriver;
use App\Enum\PlannedTaskMissReason;
use App\Repository\PlannedTaskRunRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: PlannedTaskRunRepository::class)]
#[ORM\Table(name: 'planned_task_run')]
final class PlannedTaskRun
{
    #[ORM\Id]
    #[ORM\Column(length: 48, enumType: PlannedTask::class)]
    private PlannedTask $task;

    #[ORM\Column(length: 16, enumType: PlannedTaskDriver::class)]
    private PlannedTaskDriver $driver;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $startedAt = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $finishedAt = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $keptUpAt = null;

    #[ORM\Column(nullable: true)]
    private ?int $keptUpMillis = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $missedAt = null;

    #[ORM\Column(length: 24, nullable: true, enumType: PlannedTaskMissReason::class)]
    private ?PlannedTaskMissReason $missReason = null;

    #[ORM\Column(options: ['default' => 0])]
    private int $missesSinceKeptUp = 0;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $failedAt = null;

    #[ORM\Column(length: 500, nullable: true)]
    private ?string $failureMessage = null;

    public function __construct(PlannedTask $task, PlannedTaskDriver $driver)
    {
        $this->task = $task;
        $this->driver = $driver;
    }

    public function getTask(): PlannedTask
    {
        return $this->task;
    }

    public function getDriver(): PlannedTaskDriver
    {
        return $this->driver;
    }

    public function getStartedAt(): ?\DateTimeImmutable
    {
        return $this->startedAt;
    }

    public function getFinishedAt(): ?\DateTimeImmutable
    {
        return $this->finishedAt;
    }

    public function getKeptUpAt(): ?\DateTimeImmutable
    {
        return $this->keptUpAt;
    }

    public function getKeptUpMillis(): ?int
    {
        return $this->keptUpMillis;
    }

    public function getMissedAt(): ?\DateTimeImmutable
    {
        return $this->missedAt;
    }

    public function getMissReason(): ?PlannedTaskMissReason
    {
        return $this->missReason;
    }

    public function getMissesSinceKeptUp(): int
    {
        return $this->missesSinceKeptUp;
    }

    public function getFailedAt(): ?\DateTimeImmutable
    {
        return $this->failedAt;
    }

    public function getFailureMessage(): ?string
    {
        return $this->failureMessage;
    }

    public function getLastAttemptAt(): ?\DateTimeImmutable
    {
        $attempts = array_filter([$this->startedAt, $this->missedAt, $this->failedAt]);

        return $attempts === [] ? null : max($attempts);
    }

    public function isUnfinished(): bool
    {
        return $this->startedAt !== null && ($this->finishedAt === null || $this->startedAt > $this->finishedAt);
    }
}
