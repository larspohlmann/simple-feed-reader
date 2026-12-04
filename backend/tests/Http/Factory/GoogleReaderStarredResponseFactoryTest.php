<?php

declare(strict_types=1);

namespace App\Tests\Http\Factory;

use App\Enum\EntryView;
use App\Enum\ListOrder;
use App\Http\Factory\GoogleReaderStarredResponseFactory;
use App\Service\Foundation\Sanitize\ServedHtmlSanitizer;
use App\Service\Library\SavedListExport\Model\SavedListEntryModel;
use App\Service\Library\SavedListExport\Model\SavedListOriginModel;
use App\Service\Library\SavedListExport\Model\SavedListScopeModel;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

final class GoogleReaderStarredResponseFactoryTest extends TestCase
{
    public function testServesTheContentSanitized(): void
    {
        self::assertSame('<p>kept</p>', $this->exportedContent('<p id="x">kept</p><script>x()</script>'));
    }

    public function testAnInvalidUtf8ByteKeepsTheRestOfTheContentAndTheDocumentParses(): void
    {
        $content = $this->exportedContent("ok \xB1 end");

        self::assertStringContainsString('ok ', $content);
        self::assertStringContainsString(' end', $content);
    }

    private function exportedContent(string $contentHtml): string
    {
        $scope = new SavedListScopeModel(EntryView::Kept, null, null, null, ListOrder::NewestFirst);
        $response = $this->buildFactory()->stream($scope, $this->batches($contentHtml));

        ob_start();
        $response->sendContent();
        /** @var array{items: list<array{content: array{content: string}}>} $document */
        $document = json_decode((string) ob_get_clean(), true, flags: JSON_THROW_ON_ERROR);

        return $document['items'][0]['content']['content'];
    }

    private function buildFactory(): GoogleReaderStarredResponseFactory
    {
        return new GoogleReaderStarredResponseFactory(new MockClock('2026-07-01 12:00:00'), new ServedHtmlSanitizer());
    }

    /** @return \Generator<int, list<SavedListEntryModel>> */
    private function batches(string $contentHtml): \Generator
    {
        yield [new SavedListEntryModel(
            'guid-1',
            'https://export.example/1',
            'Title',
            null,
            $contentHtml,
            new \DateTimeImmutable('2026-07-01T00:00:00Z'),
            new SavedListOriginModel('Feed', 'https://export.example/feed.xml', null),
            [],
        )];
    }
}
