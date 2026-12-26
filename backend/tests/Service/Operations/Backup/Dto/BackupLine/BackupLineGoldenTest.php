<?php

declare(strict_types=1);

namespace App\Tests\Service\Operations\Backup\Dto\BackupLine;

use App\Entity\EntryMedium;
use App\Entity\EntryOrigin;
use App\Entity\EntryTraits;
use App\Entity\InclusionSwitches;
use App\Entity\LinkCardContent;
use App\Entity\QuotedPostContent;
use App\Entity\QuotedPostReference;
use App\Enum\EntryTrait;
use App\Enum\FeedLanguage;
use App\Enum\Handedness;
use App\Enum\InclusionSurface;
use App\Enum\MagazineStyle;
use App\Enum\ReadingWidth;
use App\Enum\RuleAction;
use App\Enum\RuleConditionKind;
use App\Enum\SidebarStyle;
use App\Enum\SocialNetwork;
use App\Enum\Theme;
use App\Service\Ingestion\Parser\Model\ParsedCategoryModel;
use App\Service\Library\Rule\Model\RuleConditionModel;
use App\Service\Operations\Backup\Dto\BackupLine\AccountLine;
use App\Service\Operations\Backup\Dto\BackupLine\BackedUpLabel;
use App\Service\Operations\Backup\Dto\BackupLine\BackedUpMarks;
use App\Service\Operations\Backup\Dto\BackupLine\BackupHeader;
use App\Service\Operations\Backup\Dto\BackupLine\BackupLineInterface;
use App\Service\Operations\Backup\Dto\BackupLine\BackupTotals;
use App\Service\Operations\Backup\Dto\BackupLine\EntryLine;
use App\Service\Operations\Backup\Dto\BackupLine\EntryShareLine;
use App\Service\Operations\Backup\Dto\BackupLine\EntryStateLine;
use App\Service\Operations\Backup\Dto\BackupLine\FeedLine;
use App\Service\Operations\Backup\Dto\BackupLine\FooterLine;
use App\Service\Operations\Backup\Dto\BackupLine\LabelLine;
use App\Service\Operations\Backup\Dto\BackupLine\SavedSearchLine;
use App\Service\Operations\Backup\Dto\BackupLine\SubscriptionLine;
use App\Service\Operations\Backup\Dto\BackupLine\SubscriptionTagReference;
use App\Service\Operations\Backup\Dto\BackupLine\TagLine;
use App\Service\Operations\Backup\Model\AccountNetworkSwitchesModel;
use App\Service\Operations\Backup\Model\ReadingSettingsLineModel;
use App\Service\Operations\Backup\Model\RuleLineModel;
use App\Service\Operations\Backup\Support\BackupSchema;
use App\Service\Sourcing\FeedDirectory\Model\FeedDirectoryScopeModel;
use App\Tests\Support\SerializesBackupLines;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class BackupLineGoldenTest extends KernelTestCase
{
    use SerializesBackupLines;

    #[DataProvider('goldenLines')]
    public function testTheLineWritesTheseExactBytes(BackupLineInterface $line, string $expected): void
    {
        self::assertSame($expected, self::lines()->formatLine($line));
    }

    /** @return iterable<string, array{BackupLineInterface, string}> */
    public static function goldenLines(): iterable
    {
        yield from self::headerAndFooterLines();
        yield from self::organisingLines();
        yield from self::feedLines();
        yield from self::stateLines();
        yield from self::accountLines();
        yield from self::entryLines();
    }

    /** @return iterable<string, array{BackupLineInterface, string}> */
    private static function headerAndFooterLines(): iterable
    {
        yield 'header foundation' => [
            new BackupHeader(
                3,
                self::instant(),
                'https://reader.example',
                'me@example.com',
                'backup-1',
                0,
                3,
                new BackupTotals(10, 4),
            ),
            '{"kind":"header","schemaVersion":3,"createdAt":"2026-03-04T03:06:07+00:00",'
            . '"sourceUrl":"https://reader.example","sourceEmail":"me@example.com",'
            . '"backupId":"backup-1","part":0,"parts":3,"totals":{"entries":10,"entryStates":4}}',
        ];
        yield 'header entry part' => [
            new BackupHeader(3, self::instant(), null, null, 'backup-1', 2, null, null),
            '{"kind":"header","schemaVersion":3,"createdAt":"2026-03-04T03:06:07+00:00",'
            . '"sourceUrl":null,"sourceEmail":null,"backupId":"backup-1","part":2,"parts":null,'
            . '"totals":null}',
        ];
        yield 'footer' => [
            FooterLine::fromCounts([BackupSchema::KIND_TAG => 2]),
            '{"kind":"footer","counts":{"tag":2,"label":0,"savedSearch":0,"feed":0,'
            . '"subscription":0,"entry":0,"entryState":0,"entryShare":0}}',
        ];
    }

    /** @return iterable<string, array{BackupLineInterface, string}> */
    private static function organisingLines(): iterable
    {
        yield 'tag with parent, inclusions mixed' => [
            new TagLine(
                'News/Tech',
                '#aabbcc',
                'newspaper',
                3,
                'News',
                new InclusionSwitches(true, false, true, false, true),
            ),
            '{"kind":"tag","name":"News/Tech","color":"#aabbcc","icon":"newspaper","position":3,'
            . '"parent":"News","includeInAllItems":true,"includeInForYou":false,'
            . '"includeInSavedSearches":true,"includeInTrending":false,"includeInYourStream":true}',
        ];
        yield 'tag top level, color/icon null' => [
            new TagLine('Misc', null, null, 0),
            '{"kind":"tag","name":"Misc","color":null,"icon":null,"position":0,"parent":null,'
            . '"includeInAllItems":true,"includeInForYou":true,"includeInSavedSearches":true,'
            . '"includeInTrending":true,"includeInYourStream":true}',
        ];
        yield 'label styled' => [
            new LabelLine('Später lesen', 2, '#112233', 'bookmark', 0, 5),
            '{"kind":"label","name":"Später lesen","position":2,"color":"#112233",'
            . '"icon":"bookmark","favoritesPosition":0,"keptPosition":5}',
        ];
        yield 'label unstyled' => [
            new LabelLine('Plain', 0, null, null),
            '{"kind":"label","name":"Plain","position":0,"color":null,"icon":null,'
            . '"favoritesPosition":null,"keptPosition":null}',
        ];
        yield 'saved search' => [
            new SavedSearchLine('rust "lang"', true, false, 1),
            '{"kind":"savedSearch","term":"rust \"lang\"","wholeWord":true,"phrase":false,'
            . '"position":1}',
        ];
    }

    /** @return iterable<string, array{BackupLineInterface, string}> */
    private static function feedLines(): iterable
    {
        yield 'feed with language' => [
            new FeedLine(
                'https://example.com/feed.xml',
                'https://example.com/',
                'Example – Blog',
                'A blog',
                'https://example.com/favicon.ico',
                'https://example.com/image.png',
                'rss',
                FeedLanguage::German,
            ),
            '{"kind":"feed","url":"https://example.com/feed.xml","siteUrl":"https://example.com/",'
            . '"title":"Example – Blog","description":"A blog",'
            . '"faviconUrl":"https://example.com/favicon.ico",'
            . '"imageUrl":"https://example.com/image.png","sourceFormat":"rss","language":"de"}',
        ];
        yield 'feed all optionals null' => [
            new FeedLine('https://example.com/atom.xml', null, null, null, null, null, 'atom'),
            '{"kind":"feed","url":"https://example.com/atom.xml","siteUrl":null,"title":null,'
            . '"description":null,"faviconUrl":null,"imageUrl":null,"sourceFormat":"atom",'
            . '"language":null}',
        ];
        yield 'subscription with tags and markedReadUntil' => [
            new SubscriptionLine(
                'https://example.com/feed.xml',
                'My title',
                4,
                self::instant(),
                new \DateTimeImmutable('2025-12-31T23:59:59-05:00'),
                [new SubscriptionTagReference('News', 1), new SubscriptionTagReference('Tech', 2)],
                new InclusionSwitches(false, true, false, true, false),
            ),
            '{"kind":"subscription","feedUrl":"https://example.com/feed.xml",'
            . '"customTitle":"My title","position":4,"markedReadUntil":"2026-03-04T03:06:07+00:00",'
            . '"createdAt":"2026-01-01T04:59:59+00:00","tags":[{"name":"News",'
            . '"position":1},{"name":"Tech","position":2}],"includeInAllItems":false,'
            . '"includeInForYou":true,"includeInSavedSearches":false,"includeInTrending":true,'
            . '"includeInYourStream":false}',
        ];
        yield 'subscription no tags, markedReadUntil null, customTitle null' => [
            new SubscriptionLine(
                'https://example.com/feed.xml',
                null,
                0,
                null,
                self::instant(),
                [],
                new InclusionSwitches(),
            ),
            '{"kind":"subscription","feedUrl":"https://example.com/feed.xml","customTitle":null,'
            . '"position":0,"markedReadUntil":null,"createdAt":"2026-03-04T03:06:07+00:00",'
            . '"tags":[],"includeInAllItems":true,"includeInForYou":true,'
            . '"includeInSavedSearches":true,"includeInTrending":true,"includeInYourStream":true}',
        ];
    }

    /** @return iterable<string, array{BackupLineInterface, string}> */
    private static function stateLines(): iterable
    {
        yield 'entry state all dates set, two labels' => [
            new EntryStateLine(
                'https://example.com/feed.xml',
                'hash-1',
                true,
                self::instant(),
                true,
                new \DateTimeImmutable('2026-03-04T10:00:00+00:00'),
                new BackedUpMarks(
                    new \DateTimeImmutable('2026-03-06T12:00:00+01:00'),
                    new \DateTimeImmutable('2026-03-07T13:00:00Z'),
                    new \DateTimeImmutable('2026-03-05T11:00:00-08:00'),
                ),
                [
                    new BackedUpLabel('Später', new \DateTimeImmutable('2026-03-08T14:00:00+01:00')),
                    new BackedUpLabel('Read', null),
                ],
            ),
            '{"kind":"entryState","feedUrl":"https://example.com/feed.xml","guidHash":"hash-1",'
            . '"isHidden":true,"hiddenAt":"2026-03-04T03:06:07+00:00","isViewed":true,'
            . '"viewedAt":"2026-03-04T10:00:00+00:00","marks":{"favoritedAt":"2026-03-06T11:00:00+00:00",'
            . '"keptAt":"2026-03-07T13:00:00+00:00","likedAt":"2026-03-05T19:00:00+00:00"},'
            . '"datedLabels":[{"name":"Später","labeledAt":"2026-03-08T13:00:00+00:00"},'
            . '{"name":"Read","labeledAt":null}]}',
        ];
        yield 'entry state all dates null, no labels' => [
            new EntryStateLine(
                'https://example.com/feed.xml',
                'hash-2',
                false,
                null,
                false,
                null,
                new BackedUpMarks(),
                [],
            ),
            '{"kind":"entryState","feedUrl":"https://example.com/feed.xml","guidHash":"hash-2",'
            . '"isHidden":false,"hiddenAt":null,"isViewed":false,"viewedAt":null,'
            . '"marks":{"favoritedAt":null,"keptAt":null,"likedAt":null},"datedLabels":[]}',
        ];
        yield 'entry share' => [
            new EntryShareLine('https://example.com/feed.xml', 'hash-3', self::instant()),
            '{"kind":"entryShare","feedUrl":"https://example.com/feed.xml","guidHash":"hash-3",'
            . '"sharedAt":"2026-03-04T03:06:07+00:00"}',
        ];
    }

    /** @return iterable<string, array{BackupLineInterface, string}> */
    private static function accountLines(): iterable
    {
        yield 'account full' => [
            new AccountLine(
                'fr',
                new ReadingSettingsLineModel(
                    false,
                    MagazineStyle::Airy,
                    SidebarStyle::Airy,
                    Theme::Classic,
                    Handedness::Left,
                    ReadingWidth::Wide,
                    false,
                    false,
                    true,
                    EntryTraits::fromTraits(EntryTrait::YouTubeShort),
                ),
                false,
                ['mastodon', 'email'],
                false,
                new FeedDirectoryScopeModel(['DE', 'FR'], ['de', 'fr']),
                new AccountNetworkSwitchesModel(
                    [SocialNetwork::Bluesky, SocialNetwork::Lemmy],
                    [
                        InclusionSurface::ForYou->value => [SocialNetwork::Mastodon],
                        InclusionSurface::AllItems->value => [SocialNetwork::Lemmy, SocialNetwork::Bluesky],
                        InclusionSurface::Trending->value => [SocialNetwork::Bluesky],
                        InclusionSurface::YourStream->value => [SocialNetwork::Mastodon, SocialNetwork::Lemmy],
                    ],
                ),
                [
                    new RuleLineModel(
                        new RuleConditionModel(RuleConditionKind::Words, 'spoiler alert'),
                        ['https://example.com/feed.xml', 'https://example.org/feed.xml'],
                        RuleAction::Mute,
                    ),
                    new RuleLineModel(
                        new RuleConditionModel(RuleConditionKind::Account, '@troll@example.social'),
                        null,
                        RuleAction::Mute,
                    ),
                    new RuleLineModel(
                        new RuleConditionModel(RuleConditionKind::Title, 'Weekly Roundup'),
                        [],
                        RuleAction::Label,
                        'Später lesen',
                    ),
                ],
            ),
            '{"kind":"account","locale":"fr","scrapeFallbackEnabled":false,"magazineStyle":"airy",'
            . '"sidebarStyle":"airy","theme":"classic","handedness":"left","readingWidth":"wide",'
            . '"sharingEnabled":false,"hiddenShareTargets":["mastodon","email"],'
            . '"rememberShares":false,"trendingEnabled":false,"confirmMarkRead":false,"articleLinkMenu":true,'
            . '"hiddenTraits":["youtube_short"],'
            . '"feedDirectoryScope":{"countries":["DE","FR"],"languages":["de","fr"]},'
            . '"savedSearchIncludedNetworks":["bluesky","lemmy"],'
            . '"forYouExcludedNetworks":["mastodon"],"allItemsExcludedNetworks":["lemmy","bluesky"],'
            . '"trendingExcludedNetworks":["bluesky"],"yourStreamExcludedNetworks":["mastodon",'
            . '"lemmy"],"rules":[{"kind":"words","term":"spoiler alert",'
            . '"feeds":["https://example.com/feed.xml","https://example.org/feed.xml"],"action":"mute"},'
            . '{"kind":"account","term":"@troll@example.social","action":"mute"},'
            . '{"kind":"title","term":"Weekly Roundup","feeds":[],"action":"label","label":"Später lesen"}]}',
        ];
        yield 'account defaults' => [
            new AccountLine(
                'en',
                new ReadingSettingsLineModel(
                    true,
                    MagazineStyle::Boxed,
                    SidebarStyle::Boxed,
                    Theme::Graphite,
                    Handedness::Right,
                    ReadingWidth::Standard,
                    true,
                    true,
                    false,
                    new EntryTraits(),
                ),
                true,
                [],
                true,
                new FeedDirectoryScopeModel([], []),
                new AccountNetworkSwitchesModel([], []),
                [],
            ),
            '{"kind":"account","locale":"en","scrapeFallbackEnabled":true,"magazineStyle":"boxed",'
            . '"sidebarStyle":"boxed","theme":"graphite","handedness":"right",'
            . '"readingWidth":"standard","sharingEnabled":true,"hiddenShareTargets":[],'
            . '"rememberShares":true,"trendingEnabled":true,"confirmMarkRead":true,"articleLinkMenu":false,'
            . '"hiddenTraits":[],'
            . '"feedDirectoryScope":{"countries":[],"languages":[]},'
            . '"savedSearchIncludedNetworks":[],"forYouExcludedNetworks":[],'
            . '"allItemsExcludedNetworks":[],"trendingExcludedNetworks":[],'
            . '"yourStreamExcludedNetworks":[],"rules":[]}',
        ];
    }

    /** @return iterable<string, array{BackupLineInterface, string}> */
    private static function entryLines(): iterable
    {
        $card = new LinkCardContent(
            'https://example.com/card',
            'Card "title"',
            'Card description',
            'https://example.com/card.png',
            'Example',
        );
        $quote = new QuotedPostContent(
            'https://social.example/@a/1',
            'Ann',
            '@a@social.example',
            'https://social.example/a.png',
            self::instant(),
            'Quoted text with ünïcode',
            [new EntryMedium('https://social.example/m.jpg', 'image', 640, 480, null, 'alt text')],
            new QuotedPostReference('https://social.example/@b/2', '@b@social.example'),
            $card,
        );

        yield 'entry full' => [
            new EntryLine(
                feedUrl: 'https://example.com/feed.xml',
                guid: 'guid-1',
                guidHash: 'hash-1',
                url: 'https://example.com/a?x=1&y=2',
                title: 'Title / with slash',
                author: 'Jane',
                summary: 'Summary',
                contentHtml: '<p>Hello</p>',
                imageUrl: 'https://example.com/i.jpg',
                imageWidth: 800,
                imageHeight: 600,
                publishedAt: self::instant(),
                createdAt: new \DateTimeImmutable('2026-03-05T00:00:00+01:00'),
                effectiveDate: new \DateTimeImmutable('2026-03-06T12:00:00-03:00'),
                media: [['url' => 'https://example.com/m.mp4', 'kind' => 'video', 'width' => 1280]],
                attachments: [['url' => 'https://example.com/a.mp3', 'kind' => 'audio']],
                discussionUrl: 'https://example.com/discuss',
                commentsFeedUrl: 'https://example.com/comments.xml',
                commentsLoad: 'feed',
                imageRenditions: [['url' => 'https://example.com/i-320.jpg', 'width' => 320]],
                titleDerived: true,
                shareKind: 'quote',
                linkCards: [$card],
                authorUrl: 'https://example.com/jane',
                authorAvatarUrl: 'https://example.com/jane.png',
                quote: $quote,
                origin: new EntryOrigin('Origin feed', 'https://example.com/origin.ico'),
                chapters: [['title' => 'Intro', 'startTime' => 0]],
                chaptersUrl: 'https://example.com/chapters.json',
                language: FeedLanguage::French,
                categories: [
                    new ParsedCategoryModel('Tech', 'https://example.com/scheme'),
                    new ParsedCategoryModel('News'),
                ],
            ),
            '{"kind":"entry","feedUrl":"https://example.com/feed.xml","guid":"guid-1",'
            . '"guidHash":"hash-1","url":"https://example.com/a?x=1&y=2",'
            . '"discussionUrl":"https://example.com/discuss",'
            . '"commentsFeedUrl":"https://example.com/comments.xml","commentsLoad":"feed",'
            . '"title":"Title / with slash","titleDerived":true,"shareKind":"quote",'
            . '"quote":{"url":"https://social.example/@a/1","authorName":"Ann",'
            . '"authorHandle":"@a@social.example","authorAvatarUrl":"https://social.example/a.png",'
            . '"postedAt":"2026-03-04T03:06:07+00:00","text":"Quoted text with ünïcode",'
            . '"media":[{"url":"https://social.example/m.jpg","kind":"image","width":640,'
            . '"height":480,"alt":"alt text"}],"nestedQuote":{"url":"https://social.example/@b/2",'
            . '"handle":"@b@social.example"},"linkCard":{"url":"https://example.com/card",'
            . '"title":"Card \"title\"","description":"Card description",'
            . '"imageUrl":"https://example.com/card.png","siteName":"Example"}},"author":"Jane",'
            . '"authorUrl":"https://example.com/jane",'
            . '"authorAvatarUrl":"https://example.com/jane.png","summary":"Summary",'
            . '"contentHtml":"<p>Hello</p>","language":"fr","imageUrl":"https://example.com/i.jpg",'
            . '"imageWidth":800,"imageHeight":600,'
            . '"imageRenditions":[{"url":"https://example.com/i-320.jpg","width":320}],'
            . '"media":[{"url":"https://example.com/m.mp4","kind":"video","width":1280}],'
            . '"attachments":[{"url":"https://example.com/a.mp3","kind":"audio"}],'
            . '"chapters":[{"title":"Intro","startTime":0}],'
            . '"chaptersUrl":"https://example.com/chapters.json",'
            . '"linkCards":[{"url":"https://example.com/card","title":"Card \"title\"",'
            . '"description":"Card description","imageUrl":"https://example.com/card.png",'
            . '"siteName":"Example"}],"categories":[{"label":"Tech",'
            . '"scheme":"https://example.com/scheme"},{"label":"News","scheme":null}],'
            . '"origin":{"title":"Origin feed","faviconUrl":"https://example.com/origin.ico"},'
            . '"publishedAt":"2026-03-04T03:06:07+00:00","createdAt":"2026-03-04T23:00:00+00:00",'
            . '"effectiveDate":"2026-03-06T15:00:00+00:00"}',
        ];
        yield 'entry quote sparse' => [
            new EntryLine(
                feedUrl: 'https://example.com/feed.xml',
                guid: 'guid-3',
                guidHash: 'hash-3',
                url: null,
                title: 'Sparse quote',
                author: null,
                summary: null,
                contentHtml: null,
                imageUrl: null,
                imageWidth: null,
                imageHeight: null,
                publishedAt: null,
                createdAt: self::instant(),
                effectiveDate: self::instant(),
                shareKind: 'quote',
                linkCards: [new LinkCardContent('https://example.com/bare', 'Bare card', null, null, 'Example')],
                quote: new QuotedPostContent(
                    'https://social.example/@c/3',
                    'Cy',
                    '@c@social.example',
                    null,
                    null,
                    'Short',
                    [],
                    null,
                ),
                origin: new EntryOrigin(null, null),
            ),
            '{"kind":"entry","feedUrl":"https://example.com/feed.xml","guid":"guid-3","guidHash":"hash-3",'
            . '"url":null,"discussionUrl":null,"commentsFeedUrl":null,"commentsLoad":null,'
            . '"title":"Sparse quote","titleDerived":false,"shareKind":"quote",'
            . '"quote":{"url":"https://social.example/@c/3","authorName":"Cy","authorHandle":"@c@social.example",'
            . '"authorAvatarUrl":null,"postedAt":null,"text":"Short","media":[],"nestedQuote":null,"linkCard":null},'
            . '"author":null,"authorUrl":null,"authorAvatarUrl":null,"summary":null,"contentHtml":null,'
            . '"language":null,"imageUrl":null,"imageWidth":null,"imageHeight":null,"imageRenditions":[],'
            . '"media":[],"attachments":[],"chapters":[],"chaptersUrl":null,'
            . '"linkCards":[{"url":"https://example.com/bare","title":"Bare card","description":null,'
            . '"imageUrl":null,"siteName":"Example"}],"categories":[],'
            . '"origin":{"title":null,"faviconUrl":null},"publishedAt":null,'
            . '"createdAt":"2026-03-04T03:06:07+00:00","effectiveDate":"2026-03-04T03:06:07+00:00"}',
        ];
        yield 'entry minimal' => [
            new EntryLine(
                'https://example.com/feed.xml',
                'guid-2',
                'hash-2',
                null,
                'Bare',
                null,
                null,
                null,
                null,
                null,
                null,
                null,
                self::instant(),
                self::instant(),
            ),
            '{"kind":"entry","feedUrl":"https://example.com/feed.xml","guid":"guid-2",'
            . '"guidHash":"hash-2","url":null,"discussionUrl":null,"commentsFeedUrl":null,'
            . '"commentsLoad":null,"title":"Bare","titleDerived":false,"shareKind":null,'
            . '"quote":null,"author":null,"authorUrl":null,"authorAvatarUrl":null,"summary":null,'
            . '"contentHtml":null,"language":null,"imageUrl":null,"imageWidth":null,'
            . '"imageHeight":null,"imageRenditions":[],"media":[],"attachments":[],"chapters":[],'
            . '"chaptersUrl":null,"linkCards":[],"categories":[],"origin":null,"publishedAt":null,'
            . '"createdAt":"2026-03-04T03:06:07+00:00","effectiveDate":"2026-03-04T03:06:07+00:00"}',
        ];
    }

    private static function instant(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('2026-03-04T05:06:07+02:00');
    }
}
