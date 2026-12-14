<?php

declare(strict_types=1);

namespace App\Service\Outbound\Mail\Digest\FeatureUse;

use App\Enum\PlannedTask;
use App\Repository\DigestSettingsRepository;
use App\Service\Foundation\Clock\NaiveUtcClock;
use App\Service\Foundation\FeatureUse\FeatureUseInterface;
use App\Service\Outbound\Mail\MailCapability;

final readonly class DigestsInUse implements FeatureUseInterface
{
    public function __construct(
        private MailCapability $mail,
        private DigestSettingsRepository $digests,
        private NaiveUtcClock $clock,
    ) {
    }

    public function plannedTasks(): array
    {
        return [PlannedTask::Digests];
    }

    public function isInUse(): bool
    {
        return $this->mail->isEnabled() && $this->digests->hasAnyDigestEnabled($this->clock->now());
    }
}
