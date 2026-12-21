<?php

declare(strict_types=1);

namespace App\Service\Content\LinkCard\LinkArticleReader;

use App\Entity\User;
use App\Service\Content\Reader\Model\ExtractionResultModel;

interface LinkArticleReaderInterface
{
    public function extract(User $user, string $url): ExtractionResultModel;

    public function extractRecent(User $user, string $url): ExtractionResultModel;
}
