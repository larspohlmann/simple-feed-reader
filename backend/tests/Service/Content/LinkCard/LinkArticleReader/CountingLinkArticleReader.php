<?php

declare(strict_types=1);

namespace App\Tests\Service\Content\LinkCard\LinkArticleReader;

use App\Entity\User;
use App\Service\Content\LinkCard\LinkArticleReader\LinkArticleReaderInterface;
use App\Service\Content\Reader\Model\ExtractionFailure;
use App\Service\Content\Reader\Model\ExtractionResultModel;
use App\Service\Content\Reader\Model\PagePreviewModel;

final class CountingLinkArticleReader implements LinkArticleReaderInterface
{
    public int $reads = 0;
    public bool $failing = false;
    public string $nextTitle = 'First reading';

    public function extract(User $user, string $url): ExtractionResultModel
    {
        ++$this->reads;
        if ($this->failing) {
            return ExtractionResultModel::failed($url, ExtractionFailure::Fetch);
        }

        return ExtractionResultModel::ok(
            url: $url,
            title: $this->nextTitle,
            byline: null,
            siteName: 'Example',
            contentHtml: '<p>Body</p>',
            excerpt: null,
            preview: new PagePreviewModel($url, $this->nextTitle, 'Said', null, 'Example', null),
        )->withPublishedAt(new \DateTimeImmutable('2026-12-01 08:00:00'));
    }

    public function extractRecent(User $user, string $url): ExtractionResultModel
    {
        return $this->extract($user, $url);
    }
}
