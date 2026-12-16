<?php

declare(strict_types=1);

namespace App\Service\Content\Reader;

use App\Entity\Entry;
use App\Enum\SourceFormat;
use App\Service\Content\ArticleSite\SiteIcon\SiteIconInterface;
use App\Service\Content\Reader\ArticleExtractor\ArticleExtractorInterface;
use App\Service\Content\Reader\Model\EntryHintsModel;
use App\Service\Content\Reader\Model\ExtractionFailure;
use App\Service\Content\Reader\Model\ExtractionResultModel;
use App\Service\Content\Reader\Model\FeedMediaModel;

final readonly class EntryArticleReader
{
    public function __construct(
        private ArticleExtractorInterface $extractor,
        private ExtractionCoverageGate $coverageGate,
        private SiteIconInterface $siteIcon,
    ) {
    }

    public function hasPageToFetch(Entry $entry): bool
    {
        return $this->pageUrl($entry) !== null;
    }

    public function read(Entry $entry): ExtractionResultModel
    {
        $url = $this->pageUrl($entry);
        if ($url === null) {
            return ExtractionResultModel::failed(null, $this->missingPageReason($entry));
        }

        $result = $this->extractor->extract($url, $this->hints($entry));
        if ($result->preview !== null && !SourceFormat::isSaved($entry->getFeed()->getSourceFormat())) {
            $this->siteIcon->rememberIcon($result->preview->url, $result->preview->iconUrl);
        }

        return $this->coverageGate->verify($result, $entry->getText()->getContentHtml());
    }

    private function pageUrl(Entry $entry): ?string
    {
        $url = $entry->getUrl();

        return $entry->isTitleDerived() || $url === '' ? null : $url;
    }

    private function missingPageReason(Entry $entry): ExtractionFailure
    {
        return $entry->isTitleDerived() ? ExtractionFailure::FeedBodyIsPost : ExtractionFailure::NoUrl;
    }

    private function hints(Entry $entry): EntryHintsModel
    {
        return new EntryHintsModel(
            title: $entry->getTitle(),
            author: $entry->getAuthor()->getName(),
            feedMedia: FeedMediaModel::fromEntry($entry),
        );
    }
}
