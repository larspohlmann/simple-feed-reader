<?php

declare(strict_types=1);

namespace App\Dto\Export;

use App\Service\Library\EpubExport\Model\EpubExportLimitsModel;
use Symfony\Component\Validator\Constraints as Assert;

/** $maxAgeDays has no default: null means any age and has to be said. */
final readonly class EpubExportRequest
{
    public function __construct(
        public string $view,
        #[Assert\Choice(choices: EpubExportLimitsModel::AGE_DAYS)]
        public ?int $maxAgeDays,
        #[Assert\Choice(choices: EpubExportLimitsModel::ARTICLE_COUNTS)]
        public int $maxArticles,
        public ?string $label = null,
    ) {
    }

    public function toLimits(): EpubExportLimitsModel
    {
        return new EpubExportLimitsModel($this->maxAgeDays, $this->maxArticles);
    }
}
