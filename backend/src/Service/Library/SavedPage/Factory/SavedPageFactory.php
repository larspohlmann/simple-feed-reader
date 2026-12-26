<?php

declare(strict_types=1);

namespace App\Service\Library\SavedPage\Factory;

use App\Entity\Entry;
use App\Entity\EntryAuthor;
use App\Entity\EntryOrigin;
use App\Entity\EntryText;
use App\Entity\Feed;
use App\Entity\SavedEntryOrigin;
use App\Service\Content\ArticleSite\SiteIcon\SiteIconInterface;
use App\Service\Content\Reader\Model\ExtractionResultModel;
use App\Service\Foundation\Clock\NaiveUtcClock;
use App\Service\Foundation\Url\Support\YouTubeUrl;
use App\Service\Foundation\Url\UrlNormalizer;
use App\Service\Ingestion\Ingest\EntryImageWriter;
use App\Service\Ingestion\Ingest\Support\EntrySnippet;
use App\Service\Ingestion\Language\PreviewLanguage;
use App\Service\Outbound\Image\Model\DeclaredImageModel;

/** Builds the article a page is saved as. Its URL stays as opened: without its parameters it can name another page. */
final readonly class SavedPageFactory
{
    private const int AUTHOR_MAX = 255;
    /** Feeds use plain addresses as guids, and the saved feed holds articles rescued from them. */
    private const string GUID_PREFIX = 'page:';

    public function __construct(
        private UrlNormalizer $urlNormalizer,
        private PreviewLanguage $previewLanguage,
        private EntryImageWriter $imageWriter,
        private SiteIconInterface $siteIcon,
        private NaiveUtcClock $clock,
    ) {
    }

    public function createEntry(Feed $savedFeed, string $url, ExtractionResultModel $page): Entry
    {
        $now = $this->clock->now();
        $title = trim((string) $page->title);
        $entry = new Entry(
            $savedFeed,
            self::GUID_PREFIX . $url,
            $url,
            $title === '' ? $page->siteName ?? $url : $title,
            $now,
            $now,
            $this->urlNormalizer->hash($url),
        );
        if (YouTubeUrl::isShort($entry->getUrl())) {
            $entry->getLocation()->markShort();
        }
        $entry->setAuthor(new EntryAuthor(self::cut($page->byline, self::AUTHOR_MAX)));
        $entry->setPublishedAt($page->publishedAt);
        $entry->recordText($this->buildText($page));
        $imageUrl = $page->preview?->imageUrl;
        $this->imageWriter->writeOrMarkNone($entry, $imageUrl === null ? null : new DeclaredImageModel($imageUrl));

        return $entry;
    }

    public function createOrigin(Entry $entry, string $url, ExtractionResultModel $page): SavedEntryOrigin
    {
        return new SavedEntryOrigin($entry, new EntryOrigin(
            self::cut($page->siteName ?? $page->preview?->siteName, SavedEntryOrigin::TITLE_MAX),
            $this->siteIcon->resolveIcon($url, $page->preview?->iconUrl),
        ));
    }

    private function buildText(ExtractionResultModel $page): EntryText
    {
        $preview = $page->preview;

        return new EntryText()
            ->withSummary(EntrySnippet::from($page->excerpt ?? $page->contentHtml))
            ->withContentHtml($page->contentHtml)
            ->withLanguage($preview === null
                ? null
                : $this->previewLanguage->resolveLanguage($preview->card(), $preview->language)?->language);
    }

    private static function cut(?string $value, int $maxLength): ?string
    {
        return $value === null ? null : mb_substr($value, 0, $maxLength);
    }
}
