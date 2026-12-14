<?php

declare(strict_types=1);

namespace App\Service\Outbound\Image\Model;

use App\Service\Foundation\RunVerdict\Model\RunVerdict;
use App\Service\Foundation\RunVerdict\VerdictReport\VerdictReportInterface;

final readonly class ImageVerificationReportModel implements VerdictReportInterface
{
    public function __construct(
        public int $measured,
        public int $kept,
        public int $dropped,
        public int $retried,
        public int $skippedForTime,
    ) {
    }

    public static function none(): self
    {
        return new self(0, 0, 0, 0, 0);
    }

    public function runVerdict(): RunVerdict
    {
        $processed = $this->measured + $this->kept + $this->dropped + $this->retried;
        if (0 === $processed && $this->skippedForTime > 0) {
            return RunVerdict::OutOfTime;
        }

        return RunVerdict::fromWorkDone($processed);
    }

    /** @return array{measured: int, kept: int, dropped: int, retried: int} */
    public function toLogContext(): array
    {
        return [
            'measured' => $this->measured,
            'kept' => $this->kept,
            'dropped' => $this->dropped,
            'retried' => $this->retried,
        ];
    }
}
