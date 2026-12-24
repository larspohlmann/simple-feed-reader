<?php

declare(strict_types=1);

namespace App\Service\Library\Rule\Model;

use App\Service\Foundation\RunVerdict\Model\RunVerdict;
use App\Service\Foundation\RunVerdict\VerdictReport\VerdictReportInterface;

final readonly class RuleBackfillReportModel implements VerdictReportInterface
{
    public function __construct(
        public int $rulesSwept,
        public int $candidatesScanned,
        public int $resultsStored,
        public bool $caughtUp,
    ) {
    }

    public static function none(): self
    {
        return new self(0, 0, 0, false);
    }

    /**
     * @return array{rulesSwept: int, candidatesScanned: int, resultsStored: int, caughtUp: bool}
     */
    public function toLogContext(): array
    {
        return [
            'rulesSwept' => $this->rulesSwept,
            'candidatesScanned' => $this->candidatesScanned,
            'resultsStored' => $this->resultsStored,
            'caughtUp' => $this->caughtUp,
        ];
    }

    public function runVerdict(): RunVerdict
    {
        return RunVerdict::fromWorkDone($this->rulesSwept);
    }
}
