<?php

declare(strict_types=1);

namespace App\Service\Content\Transcript;

use App\Repository\EntryTranscriptRepository;
use App\Service\Content\Transcript\Model\TranscriptBudgetModel;
use App\Service\Content\Transcript\Model\TranscriptSweepReportModel;
use App\Service\Foundation\Clock\NaiveUtcClock;

/** Completes the newest queued transcripts that are due. */
final readonly class TranscriptSweep
{
    public function __construct(
        private EntryTranscriptRepository $transcripts,
        private TranscriptCompletion $completion,
        private NaiveUtcClock $clock,
    ) {
    }

    public function sweep(TranscriptBudgetModel $budget): TranscriptSweepReportModel
    {
        $now = $this->clock->now();
        if ($budget->isEmpty()) {
            return $this->transcripts->hasClaimable($now)
                ? TranscriptSweepReportModel::outOfTime()
                : TranscriptSweepReportModel::none();
        }

        $claimed = $this->transcripts->claim($this->transcripts->findClaimable($now, $budget->fetches), $now);
        $filled = $this->completion->complete($claimed, TranscriptBudgetModel::FETCH_SECONDS);

        return new TranscriptSweepReportModel(\count($claimed), \count($filled));
    }
}
