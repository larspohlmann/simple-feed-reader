<?php

declare(strict_types=1);

namespace App\Service\Content\LinkResolution\Model;

use App\Enum\LinkResolution;
use App\Service\Foundation\RunVerdict\Model\RunVerdict;
use App\Service\Foundation\RunVerdict\VerdictReport\VerdictReportInterface;

final readonly class LinkResolutionReportModel implements VerdictReportInterface
{
    public function __construct(
        public int $considered,
        public int $resolved,
        public int $unchanged,
        public int $unresolved,
        public int $deferred,
        public float $seconds,
        public bool $stoppedForTime = false,
    ) {
    }

    public static function none(): self
    {
        return new self(0, 0, 0, 0, 0, 0.0);
    }

    public static function outOfTime(): self
    {
        return new self(0, 0, 0, 0, 0, 0.0, true);
    }

    public function runVerdict(): RunVerdict
    {
        if ($this->stoppedForTime) {
            return RunVerdict::OutOfTime;
        }

        return RunVerdict::fromWorkDone($this->considered);
    }

    #[\NoDiscard]
    public function counted(LinkLandingModel $landing, float $seconds): self
    {
        return $this->plus(new self(
            1,
            (int) ($landing->resolution === LinkResolution::Resolved),
            (int) ($landing->resolution === LinkResolution::Unchanged),
            (int) ($landing->resolution === LinkResolution::Unresolved),
            (int) $landing->isRetryable(),
            $seconds,
        ));
    }

    #[\NoDiscard]
    public function plus(self $other): self
    {
        return new self(
            $this->considered + $other->considered,
            $this->resolved + $other->resolved,
            $this->unchanged + $other->unchanged,
            $this->unresolved + $other->unresolved,
            $this->deferred + $other->deferred,
            $this->seconds + $other->seconds,
        );
    }

    /**
     * @return array{considered: int, resolved: int, unchanged: int, unresolved: int, deferred: int, seconds: float}
     */
    public function toLogContext(): array
    {
        return [
            'considered' => $this->considered,
            'resolved' => $this->resolved,
            'unchanged' => $this->unchanged,
            'unresolved' => $this->unresolved,
            'deferred' => $this->deferred,
            'seconds' => round($this->seconds, 3),
        ];
    }
}
