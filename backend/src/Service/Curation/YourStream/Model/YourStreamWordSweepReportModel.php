<?php

declare(strict_types=1);

namespace App\Service\Curation\YourStream\Model;

use App\Service\Foundation\RunVerdict\Model\RunVerdict;
use App\Service\Foundation\RunVerdict\VerdictReport\VerdictReportInterface;

final readonly class YourStreamWordSweepReportModel implements VerdictReportInterface
{
    public function __construct(public int $due, public int $checked, public int $built, public int $failed)
    {
    }

    public static function none(): self
    {
        return new self(0, 0, 0, 0);
    }

    public static function forDue(int $due): self
    {
        return new self($due, 0, 0, 0);
    }

    #[\NoDiscard]
    public function withOneMoreChecked(): self
    {
        return clone($this, ['checked' => $this->checked + 1]);
    }

    #[\NoDiscard]
    public function withOneMoreBuilt(): self
    {
        return clone($this, ['built' => $this->built + 1]);
    }

    #[\NoDiscard]
    public function withOneMoreFailed(): self
    {
        return clone($this, ['failed' => $this->failed + 1]);
    }

    /** @return array{due: int, checked: int, built: int, failed: int} */
    public function toLogContext(): array
    {
        return ['due' => $this->due, 'checked' => $this->checked, 'built' => $this->built, 'failed' => $this->failed];
    }

    public function runVerdict(): RunVerdict
    {
        $touched = $this->checked + $this->built + $this->failed;
        if (0 === $touched && $this->due > 0) {
            return RunVerdict::OutOfTime;
        }

        return RunVerdict::fromWorkDone($touched);
    }
}
