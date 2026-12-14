<?php

declare(strict_types=1);

namespace App\Service\Operations\Maintenance\MaintenanceSweep;

use App\Enum\PlannedTask;
use App\Service\Social\Social\Model\ProfileCallBudgetModel;
use App\Service\Social\Social\Model\ProfileImageSweepReportModel;
use App\Service\Social\Social\ProfileImageSweep;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

#[AsTaggedItem(index: 'profileImages', priority: 50)]
final readonly class ProfileImagesTickSweep implements MaintenanceSweepInterface
{
    private const int MAX_CALLS = 1;

    public function __construct(
        private ProfileImageSweep $profileImageSweep,
        private ClockInterface $clock,
    ) {
    }

    public function run(\DateTimeImmutable $deadline): ProfileImageSweepReportModel
    {
        return $this->profileImageSweep->sweep(
            ProfileCallBudgetModel::fittingBefore($deadline, $this->clock->now(), self::MAX_CALLS),
        );
    }

    public function plannedTasks(): array
    {
        return [PlannedTask::ProfileImages];
    }

    public function idleReport(): ProfileImageSweepReportModel
    {
        return ProfileImageSweepReportModel::none();
    }
}
