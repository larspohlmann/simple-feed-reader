<?php

declare(strict_types=1);

namespace App\Dto\Summary;

use App\Service\Curation\Summary\Model\SummarySettingsChangeModel;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class SaveSummarySettingsRequest
{
    public function __construct(
        #[Assert\Positive]
        public ?int $connectionId,
        public bool $enabled,
    ) {
    }

    public function toChange(): SummarySettingsChangeModel
    {
        return new SummarySettingsChangeModel($this->connectionId, $this->enabled);
    }
}
