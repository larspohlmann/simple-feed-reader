<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\SavedPage\Factory;

use App\Entity\Feed;
use App\Enum\EntryTrait;
use App\Service\Content\ArticleSite\SiteIcon\SiteIconInterface;
use App\Service\Content\Reader\Model\ExtractionResultModel;
use App\Service\Foundation\Clock\NaiveUtcClock;
use App\Service\Foundation\Url\UrlNormalizer;
use App\Service\Ingestion\Ingest\EntryImageWriter;
use App\Service\Ingestion\Language\Factory\LanguageDetectionFactory;
use App\Service\Ingestion\Language\LanguageGuess;
use App\Service\Ingestion\Language\PreviewLanguage;
use App\Service\Library\SavedPage\Factory\SavedPageFactory;
use App\Tests\Support\ShortAddresses;
use PHPUnit\Framework\Attributes\DataProviderExternal;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

final class SavedPageFactoryTest extends TestCase
{
    #[DataProviderExternal(ShortAddresses::class, 'provideAddresses')]
    public function testMarksASavedShort(string $url, bool $isShort): void
    {
        $page = ExtractionResultModel::ok($url, 'Title', null, null, '<p>Body</p>', null);

        $entry = $this->factory()->createEntry(new Feed('saved:1'), $url, $page);

        self::assertSame($isShort, $entry->getLocation()->getTraits()->has(EntryTrait::YouTubeShort));
    }

    private function factory(): SavedPageFactory
    {
        return new SavedPageFactory(
            new UrlNormalizer(),
            new PreviewLanguage(new LanguageGuess(new LanguageDetectionFactory()->createForFeedLanguages())),
            new EntryImageWriter(),
            $this->createStub(SiteIconInterface::class),
            new NaiveUtcClock(new MockClock('2026-09-21 12:00:00', 'UTC')),
        );
    }
}
