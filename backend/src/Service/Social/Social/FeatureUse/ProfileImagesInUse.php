<?php

declare(strict_types=1);

namespace App\Service\Social\Social\FeatureUse;

use App\Enum\PlannedTask;
use App\Service\Foundation\Clock\NaiveUtcClock;
use App\Service\Foundation\FeatureUse\FeatureUseInterface;
use App\Service\Social\Social\ProfilePictureSource\ProfilePictureSourceInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

final readonly class ProfileImagesInUse implements FeatureUseInterface
{
    /** @param iterable<ProfilePictureSourceInterface> $sources */
    public function __construct(
        #[AutowireIterator('app.profile_picture_source')]
        private iterable $sources,
        private NaiveUtcClock $clock,
    ) {
    }

    public function plannedTasks(): array
    {
        return [PlannedTask::ProfileImages];
    }

    public function isInUse(): bool
    {
        $now = $this->clock->now();
        foreach ($this->sources as $source) {
            if ($source->hasDue($now)) {
                return true;
            }
        }

        return false;
    }
}
