<?php

declare(strict_types=1);

namespace App\Service\Library\Mute\Model;

final readonly class MutedTermBackfillReportModel
{
    public function __construct(
        public int $termsSwept,
        public int $entriesScanned,
        public int $entriesMuted,
        public bool $caughtUp,
    ) {
    }

    public static function none(): self
    {
        return new self(0, 0, 0, false);
    }

    /**
     * @return array{termsSwept: int, entriesScanned: int, entriesMuted: int, caughtUp: bool}
     */
    public function toLogContext(): array
    {
        return [
            'termsSwept' => $this->termsSwept,
            'entriesScanned' => $this->entriesScanned,
            'entriesMuted' => $this->entriesMuted,
            'caughtUp' => $this->caughtUp,
        ];
    }
}
