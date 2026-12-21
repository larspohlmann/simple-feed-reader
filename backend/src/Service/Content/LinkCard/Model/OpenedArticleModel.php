<?php

declare(strict_types=1);

namespace App\Service\Content\LinkCard\Model;

use App\Service\Content\Reader\Model\ExtractionResultModel;

final readonly class OpenedArticleModel
{
    public function __construct(
        public string $url,
        public ExtractionResultModel $result,
    ) {
    }
}
