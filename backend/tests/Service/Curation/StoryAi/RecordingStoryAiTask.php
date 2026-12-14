<?php

declare(strict_types=1);

namespace App\Tests\Service\Curation\StoryAi;

use App\Entity\AiProviderSettings;
use App\Entity\User;
use App\Enum\StoryAiTask;
use App\Service\Curation\Ai\Exception\ProviderRateLimitedException;
use App\Service\Curation\StoryAi\Model\StoryAiOutcomeModel;
use App\Service\Curation\StoryAi\Pass\StoryAiPass;
use App\Service\Curation\StoryAi\StoryAiTask\StoryAiTaskInterface;
use Symfony\Component\Clock\MockClock;

/** A story AI task that records which stories the sweep ran, and is rate limited on the stories it is told. */
final class RecordingStoryAiTask implements StoryAiTaskInterface
{
    /** @var list<int> */
    public array $dueAskedFor = [];

    /** @var list<int> */
    public array $connectionAskedFor = [];

    /** @var list<array{int, int}> */
    public array $runs = [];

    /**
     * @param array<int, list<int>> $dueStoryIdsByUser
     * @param array<int, int> $rateLimitedStoryByUser
     */
    public function __construct(
        private readonly ?AiProviderSettings $connection,
        private readonly array $dueStoryIdsByUser,
        private readonly array $rateLimitedStoryByUser = [],
        private readonly ?MockClock $advancing = null,
        private readonly ?\DateTimeImmutable $dueSince = null,
    ) {
    }

    public function task(): StoryAiTask
    {
        return StoryAiTask::Title;
    }

    public function findConnection(User $user): ?AiProviderSettings
    {
        $this->connectionAskedFor[] = $user->requireId();

        return $this->connection;
    }

    public function findDueStories(User $user, \DateTimeImmutable $now): array
    {
        $this->dueAskedFor[] = $user->requireId();

        return array_fill_keys($this->dueStoryIdsByUser[$user->requireId()] ?? [], $this->dueSince ?? $now);
    }

    /** @return StoryAiOutcomeModel<mixed> */
    public function run(StoryAiPass $pass, int $storyId): StoryAiOutcomeModel
    {
        $userId = $pass->user->requireId();
        $this->runs[] = [$userId, $storyId];
        $this->advancing?->sleep(60);
        if (($this->rateLimitedStoryByUser[$userId] ?? null) === $storyId) {
            throw new ProviderRateLimitedException(20);
        }

        return StoryAiOutcomeModel::usable('written');
    }
}
