<?php

declare(strict_types=1);

namespace App\Service\Curation\YourStream\Model;

use App\Service\Foundation\RunVerdict\Model\RunVerdict;
use App\Service\Foundation\RunVerdict\VerdictReport\VerdictReportInterface;
use App\Service\Library\Search\Membership\Model\MarkGroupWalkReportModel;

final readonly class YourStreamSweepReportModel implements VerdictReportInterface
{
    public function __construct(
        public int $usersSwept,
        public int $entriesScanned,
        public int $matchesInserted,
        public bool $caughtUp,
        public bool $stoppedForTime,
    ) {
    }

    public static function fromWalk(MarkGroupWalkReportModel $report): self
    {
        return new self(
            $report->membersSwept,
            $report->entriesScanned,
            $report->matchesInserted,
            $report->caughtUp,
            $report->stoppedForTime,
        );
    }

    public static function none(): self
    {
        return new self(0, 0, 0, false, false);
    }

    public function runVerdict(): RunVerdict
    {
        return $this->toWalkReport()->runVerdict();
    }

    private function toWalkReport(): MarkGroupWalkReportModel
    {
        return new MarkGroupWalkReportModel(
            $this->usersSwept,
            $this->entriesScanned,
            $this->matchesInserted,
            $this->caughtUp,
            $this->stoppedForTime,
        );
    }

    /** @return array{usersSwept: int, entriesScanned: int, matchesInserted: int, caughtUp: bool} */
    public function toLogContext(): array
    {
        return [
            'usersSwept' => $this->usersSwept,
            'entriesScanned' => $this->entriesScanned,
            'matchesInserted' => $this->matchesInserted,
            'caughtUp' => $this->caughtUp,
        ];
    }
}
