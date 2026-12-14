<?php

declare(strict_types=1);

namespace App\Service\Social\Social\Model;

use App\Service\Foundation\RunVerdict\Model\RunVerdict;
use App\Service\Foundation\RunVerdict\VerdictReport\VerdictReportInterface;

final readonly class PrivateFeedSyncReportModel implements VerdictReportInterface
{
    public function __construct(
        public int $checked,
        public int $skipped,
        public int $added,
        public int $removed,
        public int $leftForTime = 0,
    ) {
    }

    public static function none(): self
    {
        return new self(0, 0, 0, 0);
    }

    public static function outOfTime(): self
    {
        return new self(0, 0, 0, 0, 1);
    }

    public function runVerdict(): RunVerdict
    {
        return RunVerdict::fromWorkDoneAndLeftForTime($this->checked, $this->leftForTime);
    }

    #[\NoDiscard]
    public function adding(PrivateFeedSyncOutcomeModel $outcome): self
    {
        return new self(
            $this->checked + 1,
            $this->skipped + (null === $outcome->skip ? 0 : 1),
            $this->added + $outcome->added,
            $this->removed + $outcome->removed,
        );
    }

    /** @return array{checked: int, skipped: int, added: int, removed: int} */
    public function toLogContext(): array
    {
        return [
            'checked' => $this->checked,
            'skipped' => $this->skipped,
            'added' => $this->added,
            'removed' => $this->removed,
        ];
    }
}
