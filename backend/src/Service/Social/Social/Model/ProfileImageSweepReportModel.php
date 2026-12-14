<?php

declare(strict_types=1);

namespace App\Service\Social\Social\Model;

use App\Service\Foundation\RunVerdict\Model\RunVerdict;
use App\Service\Foundation\RunVerdict\VerdictReport\VerdictReportInterface;

final readonly class ProfileImageSweepReportModel implements VerdictReportInterface
{
    public function __construct(
        public int $checked,
        public int $changed,
        public int $calls = 0,
        public int $leftForTime = 0,
    ) {
    }

    public static function none(): self
    {
        return new self(0, 0, 0);
    }

    public static function outOfTime(): self
    {
        return new self(0, 0, 0, 1);
    }

    public function runVerdict(): RunVerdict
    {
        return RunVerdict::fromWorkDoneAndLeftForTime($this->checked, $this->leftForTime);
    }

    #[\NoDiscard]
    public function adding(self $other): self
    {
        return new self(
            $this->checked + $other->checked,
            $this->changed + $other->changed,
            $this->calls + $other->calls,
        );
    }

    /** @return array{checked: int, changed: int} */
    public function toLogContext(): array
    {
        return ['checked' => $this->checked, 'changed' => $this->changed];
    }
}
