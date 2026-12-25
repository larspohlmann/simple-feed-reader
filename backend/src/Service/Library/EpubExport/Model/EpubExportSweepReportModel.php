<?php

declare(strict_types=1);

namespace App\Service\Library\EpubExport\Model;

use App\Service\Foundation\RunVerdict\Model\RunVerdict;
use App\Service\Foundation\RunVerdict\VerdictReport\VerdictReportInterface;

/** Counts the steps started, a crashed one included, and the exports that ended ready or failed. */
final readonly class EpubExportSweepReportModel implements VerdictReportInterface
{
    public function __construct(
        public int $steps,
        public int $finished,
        public int $leftForTime = 0,
        public bool $failed = false,
    ) {
    }

    public static function none(): self
    {
        return new self(0, 0);
    }

    #[\NoDiscard]
    public function addingStep(): self
    {
        return clone($this, ['steps' => $this->steps + 1]);
    }

    #[\NoDiscard]
    public function addingFinished(): self
    {
        return clone($this, ['finished' => $this->finished + 1]);
    }

    #[\NoDiscard]
    public function addingLeftForTime(int $leftForTime): self
    {
        return clone($this, ['leftForTime' => $this->leftForTime + $leftForTime]);
    }

    #[\NoDiscard]
    public function withFailure(): self
    {
        return clone($this, ['failed' => true]);
    }

    public function runVerdict(): RunVerdict
    {
        return $this->failed
            ? RunVerdict::Failed
            : RunVerdict::fromWorkDoneAndLeftForTime($this->steps, $this->leftForTime);
    }

    /** @return array{steps: int, finished: int} */
    public function toLogContext(): array
    {
        return ['steps' => $this->steps, 'finished' => $this->finished];
    }
}
