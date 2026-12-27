<?php

declare(strict_types=1);

namespace App\Service\Library\EpubExport;

use App\Entity\Entry;
use App\Enum\FeedLanguage;
use App\Repository\EntryListRow;
use App\Service\Content\Reader\EntryArticleReader;
use App\Service\Content\Reader\Model\ExtractionFailure;
use App\Service\Foundation\Url\Support\AbsoluteHttpUrl;
use App\Service\Library\EpubExport\Model\EpubChapterModel;
use App\Service\Library\EpubExport\Model\EpubNote;

final readonly class EpubChapterReader
{
    public function __construct(
        private EntryArticleReader $articleReader,
        private EpubFeedTextComposer $feedText,
    ) {
    }

    /** Fetches the article's page; the feed's text stands in when that gives none. */
    public function read(EntryListRow $row, string $locale): EpubChapterModel
    {
        $result = $this->articleReader->read($row->entry);
        if ($result->contentHtml !== null) {
            return $this->buildChapter($row, $result->paywalled ? EpubNote::Preview : null, $result->contentHtml);
        }

        $note = match ($result->reason) {
            ExtractionFailure::Fetch,
            ExtractionFailure::Unextractable,
            ExtractionFailure::Empty,
            ExtractionFailure::Mismatch => EpubNote::Unreadable,
            ExtractionFailure::NoUrl,
            ExtractionFailure::PlayerPage,
            ExtractionFailure::FeedBodyIsPost,
            null => null,
        };

        return $this->buildFeedTextChapter($row, $note, $locale);
    }

    public function readFeedText(EntryListRow $row, string $locale): EpubChapterModel
    {
        $note = $this->articleReader->hasPageToFetch($row->entry) ? EpubNote::Unreadable : null;

        return $this->buildFeedTextChapter($row, $note, $locale);
    }

    private function buildFeedTextChapter(EntryListRow $row, ?EpubNote $note, string $locale): EpubChapterModel
    {
        $html = $this->feedText->buildHtml($row->entry, $locale, $this->resolveLanguage($row->entry));

        return $this->buildChapter($row, $note, $html);
    }

    private function resolveLanguage(Entry $entry): ?FeedLanguage
    {
        return $entry->getText()->getLanguage() ?? $entry->getFeed()->getLanguage();
    }

    private function buildChapter(EntryListRow $row, ?EpubNote $note, string $html): EpubChapterModel
    {
        $entry = $row->entry;

        return new EpubChapterModel(
            $entry->getTitle(),
            $row->subscription->title,
            $entry->getAuthor()->getName(),
            $entry->getEffectiveDate(),
            AbsoluteHttpUrl::keepIfAbsolute($entry->getUrl())
                ?? AbsoluteHttpUrl::keepIfAbsolute($entry->getDiscussion()->url),
            $note,
            $html,
            $this->resolveLanguage($entry),
        );
    }
}
