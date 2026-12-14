<?php

declare(strict_types=1);

namespace App\Service\Foundation\RunVerdict\Model;

use App\Service\Foundation\RunVerdict\VerdictReport\VerdictReportInterface;

enum RunVerdict: string implements VerdictReportInterface
{
    case Worked = 'worked';
    case NothingDue = 'nothing_due';
    case OutOfTime = 'out_of_time';
    case Failed = 'failed';

    public static function fromWorkDone(int $items): self
    {
        return $items > 0 ? self::Worked : self::NothingDue;
    }

    public static function fromWorkDoneAndLeftForTime(int $workDone, int $leftForTime): self
    {
        return 0 === $workDone && $leftForTime > 0 ? self::OutOfTime : self::fromWorkDone($workDone);
    }

    public function isKeptUp(): bool
    {
        return $this === self::Worked || $this === self::NothingDue;
    }

    public function runVerdict(): self
    {
        return $this;
    }
}
