<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Service\Foundation\RunVerdict\Model\RunVerdict;
use App\Service\Foundation\RunVerdict\VerdictReport\VerdictReportInterface;

final readonly class RecordingSweepReport implements VerdictReportInterface
{
    public function __construct(public bool $ran)
    {
    }

    public function runVerdict(): RunVerdict
    {
        return $this->ran ? RunVerdict::Worked : RunVerdict::NothingDue;
    }
}
