<?php

declare(strict_types=1);

namespace App\Service\Curation\StoryAi;

use App\Entity\User;
use App\Repository\UserRepository;
use App\Service\Curation\Ai\Exception\ProviderRateLimitedException;
use App\Service\Curation\StoryAi\Model\DueWorkModel;
use App\Service\Curation\StoryAi\Model\StoryAiReportModel;
use App\Service\Curation\StoryAi\Pass\StoryAiPass;
use App\Service\Curation\StoryAi\StoryAiTask\StoryAiTaskInterface;
use App\Service\Foundation\Clock\NaiveUtcClock;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/** Runs every story AI task over the due stories of each active Trending reader; a rate limit stops that reader. */
final readonly class StoryAiSweep
{
    /** @param iterable<StoryAiTaskInterface> $tasks */
    public function __construct(
        #[AutowireIterator('app.story_ai_task')]
        private iterable $tasks,
        private UserRepository $users,
        private NaiveUtcClock $clock,
    ) {
    }

    public function runDue(): StoryAiReportModel
    {
        return $this->runDueUntil(null);
    }

    /** Starts a story only before the deadline. */
    public function runDueBefore(\DateTimeImmutable $deadline): StoryAiReportModel
    {
        return $this->runDueUntil($deadline);
    }

    public function findDueWork(): DueWorkModel
    {
        $work = DueWorkModel::none();
        foreach ($this->users->activeTrendingReaders($this->clock->now()) as $reader) {
            foreach ($this->tasks as $task) {
                $work = $work->plus($this->findDueWorkFor($task, $reader));
            }
        }

        return $work;
    }

    private function findDueWorkFor(StoryAiTaskInterface $task, User $reader): DueWorkModel
    {
        if ($task->findConnection($reader) === null) {
            return DueWorkModel::none();
        }
        $dueStories = $task->findDueStories($reader, $this->clock->now());

        return $dueStories === [] ? DueWorkModel::none() : new DueWorkModel(\count($dueStories), min($dueStories));
    }

    private function runDueUntil(?\DateTimeImmutable $deadline): StoryAiReportModel
    {
        $report = StoryAiReportModel::none();
        foreach ($this->users->activeTrendingReaders($this->clock->now()) as $reader) {
            if ($deadline !== null && $this->clock->now() >= $deadline) {
                return $this->hasDueStory($reader) ? $report->addingLeftForTime(1) : $report;
            }
            $report = $report->plus($this->runFor($reader, $deadline));
        }

        return $report;
    }

    private function runFor(User $reader, ?\DateTimeImmutable $deadline): StoryAiReportModel
    {
        $report = StoryAiReportModel::none();
        foreach ($this->tasks as $task) {
            $connection = $task->findConnection($reader);
            if ($connection === null) {
                continue;
            }
            $pass = new StoryAiPass($reader, $connection, $task->task(), $deadline);
            foreach (array_keys($task->findDueStories($reader, $this->clock->now())) as $storyId) {
                if ($pass->isPastDeadline($this->clock->now())) {
                    return $report->addingLeftForTime(1);
                }
                try {
                    $report = $report->counting($task->run($pass, $storyId));
                } catch (ProviderRateLimitedException) {
                    return $report;
                }
            }
        }

        return $report;
    }

    private function hasDueStory(User $reader): bool
    {
        foreach ($this->tasks as $task) {
            if ($task->findConnection($reader) !== null && $task->findDueStories($reader, $this->clock->now()) !== []) {
                return true;
            }
        }

        return false;
    }
}
