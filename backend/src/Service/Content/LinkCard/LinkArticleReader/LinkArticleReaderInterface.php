<?php

declare(strict_types=1);

namespace App\Service\Content\LinkCard\LinkArticleReader;

use App\Entity\User;
use App\Service\Content\Reader\Model\ExtractionResultModel;

interface LinkArticleReaderInterface
{
    /** Always reads the page. */
    public function extract(User $user, string $url): ExtractionResultModel;

    /** May answer with what `extract()` read for this user within the last hour. */
    public function extractRecent(User $user, string $url): ExtractionResultModel;
}
