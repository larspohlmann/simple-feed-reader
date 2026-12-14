<?php

declare(strict_types=1);

namespace App\Service\Library\Mute\Model;

use App\Service\Foundation\RunVerdict\Model\RunVerdict;
use App\Service\Foundation\RunVerdict\VerdictReport\VerdictReportInterface;

final readonly class MutedTermBackfillReportModel implements VerdictReportInterface
{
    public function __construct(
        public int $termsSwept,
        public int $candidatesScanned,
        public int $entriesMuted,
        public bool $caughtUp,
    ) {
    }

    public static function none(): self
    {
        return new self(0, 0, 0, false);
    }

    /**
     * @return array{termsSwept: int, candidatesScanned: int, entriesMuted: int, caughtUp: bool}
     */
    public function toLogContext(): array
    {
        return [
            'termsSwept' => $this->termsSwept,
            'candidatesScanned' => $this->candidatesScanned,
            'entriesMuted' => $this->entriesMuted,
            'caughtUp' => $this->caughtUp,
        ];
    }

    public function runVerdict(): RunVerdict
    {
        return RunVerdict::fromWorkDone($this->termsSwept);
    }
}
