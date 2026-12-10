<?php

declare(strict_types=1);

namespace App\Tests\Service\Operations\Backup;

use App\Entity\Entry;
use App\Entity\EntryChapters;
use App\Entity\EntryMedium;
use App\Entity\EntryOrigin;
use App\Entity\LinkCardContent;
use App\Entity\LinkLanguage;
use App\Entity\QuotedPostContent;
use App\Entity\QuotedPostReference;
use App\Entity\SharedLink;
use App\Enum\FeedLanguage;
use App\Service\Ingestion\Parser\Model\ParsedCategoryModel;
use App\Service\Operations\Backup\Dto\BackupLine\EntryLine;
use App\Service\Operations\Backup\EntryLineNormalizer;
use App\Service\Operations\Backup\Exception\InvalidBackupException;
use App\Service\Operations\Backup\Model\EntryCompanionsModel;
use App\Tests\Support\BackupLineRecords;
use App\Tests\Support\SerializesBackupLines;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class EntryLineNormalizerTest extends KernelTestCase
{
    use SerializesBackupLines;

    /** @return array<string, mixed> */
    private function baseLine(): array
    {
        return [
            'feedUrl' => 'https://f/feed', 'guid' => 'g', 'guidHash' => str_repeat('a', 64),
            'url' => 'https://f/one', 'title' => 'One', 'author' => null, 'summary' => null,
            'contentHtml' => null, 'imageUrl' => null, 'imageWidth' => null, 'imageHeight' => null,
            'publishedAt' => null, 'createdAt' => '2026-09-07T00:00:00+00:00',
            'effectiveDate' => '2026-09-07T00:00:00+00:00',
        ];
    }

    /** @param array<string, mixed> $line */
    private static function parseEntry(array $line): EntryLine
    {
        return self::lines()->requireLine(EntryLine::class, ['kind' => 'entry'] + $line);
    }

    public function testAnEntryLineReachesItsNormalizer(): void
    {
        $line = self::parseEntry(['url' => 'https://f/one?id=2&utm_source=rss'] + $this->baseLine());

        self::assertSame('https://f/one?id=2', $line->url);
    }

    public function testItNormalizesNothingButAnEntryLine(): void
    {
        $this->expectException(\LogicException::class);

        new EntryLineNormalizer()->normalize(new \stdClass());
    }

    public function testItDenormalizesNothingButAnArray(): void
    {
        $this->expectException(\LogicException::class);

        new EntryLineNormalizer()->denormalize('entry', EntryLine::class);
    }

    private static function formatEntry(Entry $entry, EntryCompanionsModel $companions): string
    {
        return self::lines()->formatLine(EntryLine::fromEntry($entry, 'https://one.example/rss', $companions));
    }

    public function testReadsMediaAndAttachments(): void
    {
        $line = self::parseEntry($this->baseLine() + [
            'media' => [['url' => 'https://i/lead.jpg', 'kind' => 'image', 'width' => 800]],
            'attachments' => [['url' => 'https://cdn/ep.mp3', 'mimeType' => 'audio/mpeg']],
        ]);

        self::assertSame([['url' => 'https://i/lead.jpg', 'kind' => 'image', 'width' => 800]], $line->media);
        self::assertSame([['url' => 'https://cdn/ep.mp3', 'mimeType' => 'audio/mpeg']], $line->attachments);
    }

    public function testARestoredUrlLosesItsTrackers(): void
    {
        $line = self::parseEntry(['url' => 'https://f/one?id=2&utm_source=rss#xtor=RSS-1'] + $this->baseLine());

        self::assertSame('https://f/one?id=2', $line->url);
    }

    public function testARestoredEntryWithoutUrlKeepsNone(): void
    {
        self::assertNull(self::parseEntry(['url' => null] + $this->baseLine())->url);
    }

    public function testDefaultsToEmptyWhenAnOlderFileOmitsTheKeys(): void
    {
        $line = self::parseEntry($this->baseLine());

        self::assertSame([], $line->media);
        self::assertSame([], $line->attachments);
    }

    public function testAChaptersFileUrlIsKeptForAnEpisodeWithoutChapters(): void
    {
        $line = self::parseEntry($this->baseLine() + ['chaptersUrl' => 'https://cdn.example/ch.json']);

        self::assertSame('https://cdn.example/ch.json', $line->chaptersUrl);
    }

    public function testAChaptersFileUrlIsDroppedOnceTheEpisodeHasChapters(): void
    {
        $line = self::parseEntry($this->baseLine() + [
            'chapters' => [['startSeconds' => 0, 'title' => 'Intro']],
            'chaptersUrl' => 'https://cdn.example/ch.json',
        ]);

        self::assertSame([['startSeconds' => 0, 'title' => 'Intro']], $line->chapters);
        self::assertNull($line->chaptersUrl);
    }

    /** @return iterable<string, array{string}> */
    public static function unusableChaptersUrls(): iterable
    {
        yield 'not http' => ['javascript:alert(1)'];
        yield 'relative' => ['/ch.json'];
        yield 'too long' => ['https://cdn.example/' . str_repeat('a', EntryChapters::URL_MAX_LENGTH)];
    }

    #[DataProvider('unusableChaptersUrls')]
    public function testAnUnusableChaptersFileUrlIsDropped(string $url): void
    {
        $line = self::parseEntry($this->baseLine() + ['chaptersUrl' => $url]);

        self::assertNull($line->chaptersUrl);
    }

    public function testAChaptersFileUrlAtTheLengthLimitIsKept(): void
    {
        $prefix = 'https://cdn.example/';
        $url = $prefix . str_repeat('a', EntryChapters::URL_MAX_LENGTH - \strlen($prefix));

        self::assertSame($url, self::parseEntry($this->baseLine() + ['chaptersUrl' => $url])->chaptersUrl);
    }

    public function testReadsTheOriginOfASavedCopy(): void
    {
        $line = self::parseEntry($this->baseLine() + ['origin' => [
            'title' => 'Heise',
            'faviconUrl' => 'https://heise.example/favicon.ico',
        ]]);

        self::assertEquals(new EntryOrigin('Heise', 'https://heise.example/favicon.ico'), $line->origin);
    }

    public function testAnOriginFaviconThatIsNotHttpIsDropped(): void
    {
        $line = self::parseEntry($this->baseLine() + ['origin' => [
            'title' => 'Heise',
            'faviconUrl' => 'javascript:alert(1)',
        ]]);

        self::assertEquals(new EntryOrigin('Heise', null), $line->origin);
    }

    public function testAnOriginTitleIsClippedByCharactersNotBytes(): void
    {
        $line = self::parseEntry($this->baseLine() + ['origin' => [
            'title' => str_repeat('é', 600),
            'faviconUrl' => null,
        ]]);

        self::assertSame(str_repeat('é', 512), $line->origin?->title);
    }

    public function testItNormalizesLinkCardsAndCategoriesToPlainArrays(): void
    {
        $line = EntryLine::fromEntry(BackupLineRecords::entry(), 'https://one.example/rss', new EntryCompanionsModel(
            [new LinkCardContent('https://card.example/x', 'Card', null, null, 'card.example')],
            null,
            [new ParsedCategoryModel('Tech', 'https://x.example/tax')],
        ));

        $normalized = new EntryLineNormalizer()->normalize($line);

        self::assertSame([[
            'url' => 'https://card.example/x',
            'title' => 'Card',
            'description' => null,
            'imageUrl' => null,
            'siteName' => 'card.example',
        ]], $normalized['linkCards']);
        self::assertSame([['label' => 'Tech', 'scheme' => 'https://x.example/tax']], $normalized['categories']);
    }

    public function testAnOriginTitleOverTheColumnIsClipped(): void
    {
        $line = self::parseEntry($this->baseLine() + ['origin' => [
            'title' => str_repeat('t', 600),
            'faviconUrl' => null,
        ]]);

        self::assertSame(str_repeat('t', 512), $line->origin?->title);
    }

    public function testAMissingOrNullOriginReadsAsNone(): void
    {
        self::assertNull(self::parseEntry($this->baseLine())->origin);
        self::assertNull(self::parseEntry($this->baseLine() + ['origin' => null])->origin);
    }

    public function testAnOriginThatIsNotAnObjectIsRefused(): void
    {
        $this->expectException(InvalidBackupException::class);

        self::parseEntry($this->baseLine() + ['origin' => 'Heise']);
    }

    public function testAnOlderFilesShareUrlIsIgnored(): void
    {
        $line = self::parseEntry($this->baseLine() + ['shareKind' => 'link', 'shareUrl' => 'https://f/one']);

        self::assertSame('link', $line->shareKind);
    }

    public function testReadsTheLinkCardsAndDropsOnesNoCardMayHold(): void
    {
        $line = self::parseEntry($this->baseLine() + ['linkCards' => [
            [
                'url' => 'https://example.com/a',
                'title' => 'A',
                'description' => 'About A',
                'imageUrl' => 'https://example.com/a.jpg',
                'siteName' => 'Example',
            ],
            ['url' => 'javascript:alert(1)', 'title' => 'X', 'siteName' => 'X'],
            ['url' => 'https://example.com/b', 'title' => 'B', 'imageUrl' => 'http://e.com/b.jpg', 'siteName' => 'E'],
        ]]);

        self::assertEquals([
            new LinkCardContent('https://example.com/a', 'A', 'About A', 'https://example.com/a.jpg', 'Example'),
            new LinkCardContent('https://example.com/b', 'B', null, null, 'E'),
        ], $line->linkCards);
    }

    public function testCategoriesRoundTripThroughTheLine(): void
    {
        $companions = new EntryCompanionsModel(categories: [
            new ParsedCategoryModel('Sponsored', null),
            new ParsedCategoryModel('Tech', 'https://x.example/tax'),
        ]);
        $json = self::formatEntry(BackupLineRecords::entry(), $companions);

        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($json, true, flags: \JSON_THROW_ON_ERROR);

        self::assertSame(
            [['label' => 'Sponsored', 'scheme' => null], ['label' => 'Tech', 'scheme' => 'https://x.example/tax']],
            $decoded['categories'],
        );
        self::assertEquals($companions->categories, self::parseEntry($decoded)->categories);
    }

    public function testALineWithoutCategoriesParsesToNone(): void
    {
        self::assertSame([], self::parseEntry($this->baseLine())->categories);
    }

    public function testAnEntryWithoutCategoriesWritesAnEmptyList(): void
    {
        $json = self::formatEntry(BackupLineRecords::entry(), new EntryCompanionsModel());

        self::assertStringContainsString('"categories":[]', $json);
    }

    public function testCategoriesSkipMalformedItems(): void
    {
        $line = self::parseEntry($this->baseLine() + ['categories' => [
            'x', ['scheme' => 's'], ['label' => 5], ['label' => '  '], ['label' => 'Ok', 'scheme' => 7],
        ]]);

        self::assertEquals([new ParsedCategoryModel('Ok', null)], $line->categories);
    }

    public function testCategoriesThatAreNotAListReadAsNone(): void
    {
        self::assertSame([], self::parseEntry($this->baseLine() + ['categories' => 'x'])->categories);
        self::assertSame(
            [],
            self::parseEntry($this->baseLine() + ['categories' => ['label' => 'Ok', 'scheme' => null]])->categories,
        );
    }

    public function testAnOlderFileWithoutLinkCardsReadsAsNone(): void
    {
        self::assertSame([], self::parseEntry($this->baseLine())->linkCards);
    }

    public function testReadsWhetherTheTitleWasDerived(): void
    {
        $line = self::parseEntry($this->baseLine() + ['titleDerived' => true]);

        self::assertTrue($line->titleDerived);
    }

    public function testAnOlderFileWithoutTitleDerivedReadsAsNotDerived(): void
    {
        self::assertFalse(self::parseEntry($this->baseLine())->titleDerived);
    }

    public function testAConstructedLineIsNotDerivedUnlessSaid(): void
    {
        $moment = new \DateTimeImmutable('2026-09-07T00:00:00+00:00');

        $line = new EntryLine(
            feedUrl: 'https://f/feed',
            guid: 'g',
            guidHash: str_repeat('a', 64),
            url: 'https://f/one',
            title: 'One',
            author: null,
            summary: null,
            contentHtml: null,
            imageUrl: null,
            imageWidth: null,
            imageHeight: null,
            publishedAt: null,
            createdAt: $moment,
            effectiveDate: $moment,
        );

        self::assertFalse($line->titleDerived);
    }

    public function testReadsTheLanguageTheTextIsIn(): void
    {
        $line = self::parseEntry($this->baseLine() + ['language' => 'es']);

        self::assertSame(FeedLanguage::Spanish, $line->language);
    }

    public function testALanguageOutsideTheFourOrMissingReadsAsNone(): void
    {
        self::assertNull(self::parseEntry($this->baseLine() + ['language' => 'it'])->language);
        self::assertNull(self::parseEntry($this->baseLine())->language);
    }

    public function testReadsTheImageRenditions(): void
    {
        $line = self::parseEntry($this->baseLine() + [
            'imageRenditions' => [['url' => 'https://i/lead-600.jpg', 'width' => 600]],
        ]);

        self::assertSame([['url' => 'https://i/lead-600.jpg', 'width' => 600]], $line->imageRenditions);
    }

    public function testAnOlderFileWithoutImageRenditionsReadsAsNone(): void
    {
        self::assertSame([], self::parseEntry($this->baseLine())->imageRenditions);
    }

    public function testReadsTheAuthorsProfileAndPicture(): void
    {
        $line = self::parseEntry($this->baseLine() + [
            'authorUrl' => 'https://www.youtube.com/channel/UC1',
            'authorAvatarUrl' => 'https://cdn.example/a.jpg',
        ]);

        self::assertSame('https://www.youtube.com/channel/UC1', $line->authorUrl);
        self::assertSame('https://cdn.example/a.jpg', $line->authorAvatarUrl);
    }

    public function testAnOlderFileWithoutTheAuthorsProfileReadsAsNone(): void
    {
        $line = self::parseEntry($this->baseLine());

        self::assertNull($line->authorUrl);
        self::assertNull($line->authorAvatarUrl);
    }

    public function testAnAuthorUrlNoEntryMayHoldIsDropped(): void
    {
        $line = self::parseEntry($this->baseLine() + [
            'authorUrl' => 'javascript:alert(1)',
            'authorAvatarUrl' => 'https://cdn.example/' . str_repeat('a', 2029),
        ]);

        self::assertNull($line->authorUrl);
        self::assertNull($line->authorAvatarUrl);
    }

    /** @return array<string, mixed> */
    private static function quoteFields(): array
    {
        return [
            'url' => 'https://bsky.app/profile/q.bsky.social/post/3k',
            'authorName' => 'Quoted Person',
            'authorHandle' => 'q.bsky.social',
            'authorAvatarUrl' => 'https://cdn.example/q.jpg',
            'postedAt' => '2026-10-13T21:07:00+00:00',
            'text' => 'quoted text',
            'media' => [['url' => 'https://cdn.example/1.jpg', 'kind' => 'image', 'width' => 1200, 'height' => 675]],
            'nestedQuote' => ['url' => 'https://bsky.app/profile/n/post/9', 'handle' => 'n.bsky.social'],
            'linkCard' => [
                'url' => 'https://news.example/s',
                'title' => 'Story',
                'description' => 'D',
                'imageUrl' => 'https://news.example/s.jpg',
                'siteName' => 'news.example',
            ],
        ];
    }

    public function testReadsTheQuotedPost(): void
    {
        $line = self::parseEntry($this->baseLine() + ['shareKind' => 'quote', 'quote' => self::quoteFields()]);

        self::assertEquals(
            new QuotedPostContent(
                'https://bsky.app/profile/q.bsky.social/post/3k',
                'Quoted Person',
                'q.bsky.social',
                'https://cdn.example/q.jpg',
                new \DateTimeImmutable('2026-10-13T21:07:00+00:00'),
                'quoted text',
                [new EntryMedium('https://cdn.example/1.jpg', 'image', 1200, 675)],
                new QuotedPostReference('https://bsky.app/profile/n/post/9', 'n.bsky.social'),
                new LinkCardContent(
                    'https://news.example/s',
                    'Story',
                    'D',
                    'https://news.example/s.jpg',
                    'news.example',
                ),
            ),
            $line->quote,
        );
        self::assertSame('quote', $line->shareKind);
    }

    public function testAnOlderFilesQuoteWithoutACardReadsWithNone(): void
    {
        $fields = self::quoteFields();
        unset($fields['linkCard']);

        $line = self::parseEntry($this->baseLine() + ['shareKind' => 'quote', 'quote' => $fields]);

        self::assertNotNull($line->quote);
        self::assertNull($line->quote->linkCard);
    }

    public function testAQuotesCardNoCardMayHoldIsDroppedAndTheQuoteKept(): void
    {
        $fields = self::quoteFields();
        $fields['linkCard'] = ['url' => 'javascript:alert(1)', 'title' => 'x', 'siteName' => 'x'];

        $line = self::parseEntry($this->baseLine() + ['shareKind' => 'quote', 'quote' => $fields]);

        self::assertNotNull($line->quote);
        self::assertNull($line->quote->linkCard);
    }

    public function testAnOlderFileWithoutAQuoteReadsAsNone(): void
    {
        $line = self::parseEntry($this->baseLine() + ['shareKind' => 'link']);

        self::assertNull($line->quote);
        self::assertSame('link', $line->shareKind);
    }

    public function testAQuoteShareWithoutAQuoteRestoresAsALink(): void
    {
        $line = self::parseEntry($this->baseLine() + ['shareKind' => 'quote']);

        self::assertNull($line->quote);
        self::assertSame('link', $line->shareKind);
    }

    public function testAQuoteUnderANonQuoteShareKindIsDropped(): void
    {
        $line = self::parseEntry($this->baseLine() + ['shareKind' => 'link', 'quote' => self::quoteFields()]);

        self::assertNull($line->quote);
        self::assertSame('link', $line->shareKind);
    }

    public function testAHostileQuoteIsDroppedAndTheShareBecomesALink(): void
    {
        $line = self::parseEntry($this->baseLine() + [
            'shareKind' => 'quote',
            'quote' => ['url' => 'javascript:alert(1)'] + self::quoteFields(),
        ]);

        self::assertNull($line->quote);
        self::assertSame('link', $line->shareKind);
    }

    public function testAQuotesMediaPassTheGateEveryMadeQuotePasses(): void
    {
        $fields = self::quoteFields();
        $fields['media'] = [
            ['url' => 'http://cdn.example/plain.jpg', 'kind' => 'image'],
            ['url' => 'https://cdn.example/clip.mp4', 'kind' => 'video', 'previewImageUrl' => 'javascript:alert(1)'],
            ['kind' => 'image'],
        ];

        $line = self::parseEntry($this->baseLine() + ['shareKind' => 'quote', 'quote' => $fields]);

        self::assertEquals([new EntryMedium('https://cdn.example/clip.mp4', 'video')], $line->quote?->media);
    }

    public function testAQuoteWithoutATimeOrANestedQuoteReadsAsNone(): void
    {
        $fields = ['postedAt' => null, 'nestedQuote' => null, 'media' => []] + self::quoteFields();

        $line = self::parseEntry($this->baseLine() + ['shareKind' => 'quote', 'quote' => $fields]);

        self::assertNull($line->quote?->postedAt);
        self::assertNull($line->quote?->nestedQuote);
        self::assertSame([], $line->quote?->media);
    }

    public function testItWritesItsLineInTheBackupFormat(): void
    {
        $entry = BackupLineRecords::entry();
        $entry->setPublishedAt(new \DateTimeImmutable('2026-08-01T14:00:00+02:00'));
        $companions = new EntryCompanionsModel(
            [new LinkCardContent('https://card.example/x', 'Card', null, null, 'card.example')],
            new EntryOrigin('One', 'https://one.example/favicon.ico'),
        );

        self::assertSame(
            sprintf(
                '{"kind":"entry","feedUrl":"https://one.example/rss","guid":"guid-1","guidHash":"%s",'
                . '"url":"https://one.example/a","discussionUrl":null,"commentsFeedUrl":null,"commentsLoad":null,'
                . '"title":"Article","titleDerived":false,"shareKind":null,"quote":null,"author":null,'
                . '"authorUrl":null,"authorAvatarUrl":null,"summary":null,"contentHtml":null,"language":null,'
                . '"imageUrl":null,'
                . '"imageWidth":null,"imageHeight":null,"imageRenditions":[],"media":[],"attachments":[],'
                . '"chapters":[],"chaptersUrl":null,"linkCards":[{"url":"https://card.example/x","title":"Card",'
                . '"description":null,"imageUrl":null,"siteName":"card.example"}],"categories":[],'
                . '"origin":{"title":"One","faviconUrl":"https://one.example/favicon.ico"},'
                . '"publishedAt":"2026-08-01T12:00:00+00:00","createdAt":"2026-08-02T00:00:00+00:00",'
                . '"effectiveDate":"2026-08-03T00:00:00+00:00"}',
                $entry->getGuidHash(),
            ),
            self::formatEntry($entry, $companions),
        );
    }

    public function testItWritesAQuotedPostsFieldsInOrder(): void
    {
        $entry = BackupLineRecords::entry();
        $entry->shareQuotedPost(new QuotedPostContent(
            'https://bsky.app/profile/q/post/3k',
            'Q',
            'q',
            null,
            new \DateTimeImmutable('2026-08-01T00:00:00Z'),
            'hi',
            [],
            new QuotedPostReference('https://bsky.app/profile/n/post/1', 'n'),
        ), null);

        self::assertStringContainsString(
            '"shareKind":"quote","quote":{"url":"https://bsky.app/profile/q/post/3k","authorName":"Q",'
            . '"authorHandle":"q","authorAvatarUrl":null,"postedAt":"2026-08-01T00:00:00+00:00","text":"hi",'
            . '"media":[],"nestedQuote":{"url":"https://bsky.app/profile/n/post/1","handle":"n"},"linkCard":null}',
            self::formatEntry($entry, new EntryCompanionsModel()),
        );
    }

    public function testAQuotedPostWithoutALinkCardIsWrittenWithNone(): void
    {
        $entry = BackupLineRecords::entry();
        $entry->shareQuotedPost(
            new QuotedPostContent('https://bsky.app/profile/q/post/3k', 'Q', 'q', null, null, 'hi', [], null),
            null,
        );

        $line = json_decode(
            self::formatEntry($entry, new EntryCompanionsModel()),
            true,
            flags: \JSON_THROW_ON_ERROR,
        );

        self::assertIsArray($line);
        self::assertIsArray($line['quote']);
        self::assertArrayHasKey('linkCard', $line['quote']);
        self::assertNull($line['quote']['linkCard']);
    }

    public function testTheExportedLineOfACardedQuotePostIsUnchanged(): void
    {
        $entry = BackupLineRecords::entry();
        $entry->shareQuotedPost(
            new QuotedPostContent('https://bsky.app/profile/q/post/3k', 'Q', 'q', null, null, 'hi', [], null),
            new SharedLink(
                'hash',
                new LinkCardContent('https://n.example/s', 'Story', 'D', 'https://n.example/s.jpg', 'n.example'),
                LinkLanguage::stated(FeedLanguage::French),
                new \DateTimeImmutable('2026-11-15 10:00:00'),
            ),
        );
        $companions = new EntryCompanionsModel(
            [new LinkCardContent('https://card.example/x', 'Card', null, null, 'card.example')],
        );

        self::assertStringContainsString(
            '"shareKind":"quote","quote":{"url":"https://bsky.app/profile/q/post/3k","authorName":"Q",'
            . '"authorHandle":"q","authorAvatarUrl":null,"postedAt":null,"text":"hi","media":[],"nestedQuote":null,'
            . '"linkCard":{"url":"https://n.example/s","title":"Story","description":"D",'
            . '"imageUrl":"https://n.example/s.jpg","siteName":"n.example"}},',
            self::formatEntry($entry, $companions),
        );
        self::assertStringContainsString(
            '"linkCards":[{"url":"https://card.example/x","title":"Card","description":null,"imageUrl":null,'
            . '"siteName":"card.example"}],',
            self::formatEntry($entry, $companions),
        );
    }
}
