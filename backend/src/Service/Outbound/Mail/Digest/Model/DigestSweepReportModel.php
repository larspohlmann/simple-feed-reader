<?php

declare(strict_types=1);

namespace App\Service\Outbound\Mail\Digest\Model;

use App\Service\Foundation\RunVerdict\Model\RunVerdict;
use App\Service\Foundation\RunVerdict\VerdictReport\VerdictReportInterface;

/** The outcome of one SendDueDigests sweep, for the worker/tick log line. */
final readonly class DigestSweepReportModel implements VerdictReportInterface
{
    public function __construct(
        public int $considered,
        public int $sent,
        public int $skippedEmpty,
        private int $failed = 0,
    ) {
    }

    public static function none(): self
    {
        return new self(0, 0, 0);
    }

    #[\NoDiscard]
    public function counting(DigestAttempt $attempt): self
    {
        return new self(
            $this->considered + 1,
            $this->sent + (DigestAttempt::Sent === $attempt ? 1 : 0),
            $this->skippedEmpty + (DigestAttempt::NothingToReport === $attempt ? 1 : 0),
            $this->failed + (DigestAttempt::Errored === $attempt ? 1 : 0),
        );
    }

    /** @return array{considered: int, sent: int, skippedEmpty: int} */
    public function toLogContext(): array
    {
        return ['considered' => $this->considered, 'sent' => $this->sent, 'skippedEmpty' => $this->skippedEmpty];
    }

    public function runVerdict(): RunVerdict
    {
        return $this->failed > 0
            ? RunVerdict::Failed
            : RunVerdict::fromWorkDone($this->sent + $this->skippedEmpty);
    }
}
