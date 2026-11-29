<?php

declare(strict_types=1);

namespace App\Tests\Service\Social\Mastodon\Support;

use App\Entity\LinkCardContent;
use App\Service\Foundation\Json\Model\JsonNodeModel;
use App\Service\Ingestion\Parser\Model\ParsedEntryModel;
use App\Service\Ingestion\Parser\Model\ParsedMediumModel;
use App\Service\Ingestion\Parser\Model\VisualMediaKind;
use App\Service\Ingestion\Parser\Support\EntryTitle;
use App\Service\Outbound\Image\Model\DeclaredImageModel;
use App\Service\Social\Mastodon\Support\MastodonTimelinePage;
use App\Service\Social\Social\Model\TimelineSelfReplyModel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MastodonTimelinePageTest extends TestCase
{
    private const string URI = 'https://mastodon.example/users/bob/statuses/109';
    private const string CONTENT = '<p>Hello <a href="https://example.com/story">example.com/story</a></p>';

    public function testAStatusBecomesAnEntryWithItsUriUrlAuthorAndUtcDate(): void
    {
        $page = MastodonTimelinePage::fromStatuses([self::timelineStatus()]);
        $entry = $page->parsed->entries[0];

        self::assertSame(self::URI, $entry->guid);
        self::assertSame('https://mastodon.example/@bob/109', $entry->url);
        self::assertSame('Bob', $entry->author);
        self::assertSame('https://mastodon.example/@bob', $entry->authorUrl);
        self::assertSame('https://files.mastodon.example/avatars/bob.png', $entry->authorAvatarUrl);
        self::assertSame(self::CONTENT, $entry->contentHtml);
        self::assertEquals(EntryTitle::buildHeadline(null, self::CONTENT), $entry->headline);
        self::assertSame('2026-10-12 08:00:00', $entry->publishedAt?->format('Y-m-d H:i:s'));
        self::assertSame('109', $page->newestId);
    }

    public function testAStatusStatesItsLanguage(): void
    {
        $entry = MastodonTimelinePage::fromStatuses([self::timelineStatus(['language' => 'fr'])])->parsed->entries[0];

        self::assertSame('fr', $entry->statedLanguage);
    }

    public function testAStatusWithoutALanguageStatesNone(): void
    {
        $entry = MastodonTimelinePage::fromStatuses([self::timelineStatus(['language' => null])])->parsed->entries[0];

        self::assertNull($entry->statedLanguage);
    }

    public function testABoostStatesTheLanguageOfTheOriginal(): void
    {
        $boost = self::timelineStatus([
            'id' => '200',
            'uri' => 'https://mastodon.example/users/carol/statuses/200/activity',
            'language' => 'en',
            'reblog' => self::statusFields(['language' => 'es']),
        ]);

        $entry = MastodonTimelinePage::fromStatuses([$boost])->parsed->entries[0];

        self::assertSame('es', $entry->statedLanguage);
    }

    public function testAContentWarningLeadsTheBody(): void
    {
        $status = self::timelineStatus(['spoiler_text' => 'Spoilers <3']);

        $entry = MastodonTimelinePage::fromStatuses([$status])->parsed->entries[0];

        self::assertSame('<p><strong>CW: Spoilers &lt;3</strong></p>' . self::CONTENT, $entry->contentHtml);
    }

    public function testABoostShowsTheOriginalWithATrailingAttributionAtTheBoostTime(): void
    {
        $boost = self::timelineStatus([
            'id' => '200',
            'uri' => 'https://mastodon.example/users/carol/statuses/200/activity',
            'created_at' => '2026-10-12T09:30:00Z',
            'content' => '',
            'account' => ['acct' => 'carol', 'display_name' => 'Carol', 'url' => 'https://mastodon.example/@carol'],
            'reblog' => self::statusFields([]),
        ]);

        $page = MastodonTimelinePage::fromStatuses([$boost]);
        $entry = $page->parsed->entries[0];

        self::assertSame(self::URI, $entry->guid);
        self::assertSame(
            self::CONTENT . '<p>Boosted by <a href="https://mastodon.example/@carol">@carol@mastodon.example</a></p>',
            $entry->contentHtml,
        );
        self::assertEquals(EntryTitle::buildHeadline(null, self::CONTENT), $entry->headline);
        self::assertSame('2026-10-12 09:30:00', $entry->publishedAt?->format('Y-m-d H:i:s'));
        self::assertSame('200', $page->newestId);
    }

    public function testImagesAndGifsBecomeMediaAndTheFirstImageLeads(): void
    {
        $entry = MastodonTimelinePage::fromStatuses([self::timelineStatus(['media_attachments' => [
            [
                'type' => 'gifv',
                'url' => 'https://files.mastodon.example/b.mp4',
                'preview_url' => 'https://files.mastodon.example/b.jpg',
                'meta' => ['original' => ['width' => 640, 'height' => 360]],
            ],
            [
                'type' => 'image',
                'url' => 'https://files.mastodon.example/a.jpg',
                'meta' => ['original' => ['width' => 800, 'height' => 600]],
            ],
            ['type' => 'audio', 'url' => 'https://files.mastodon.example/c.mp3'],
        ]])])->parsed->entries[0];

        self::assertEquals(
            new DeclaredImageModel('https://files.mastodon.example/a.jpg', 800, 600),
            $entry->media->image,
        );
        self::assertEquals(
            [
                new ParsedMediumModel(
                    'https://files.mastodon.example/b.mp4',
                    VisualMediaKind::Video,
                    640,
                    360,
                    'https://files.mastodon.example/b.jpg',
                    isAnimated: true,
                ),
                new ParsedMediumModel('https://files.mastodon.example/a.jpg', VisualMediaKind::Image, 800, 600),
            ],
            $entry->media->mediaBundle?->media,
        );
    }

    public function testAPreviewCardIsKeptAsTheLinksCard(): void
    {
        $page = MastodonTimelinePage::fromStatuses([self::timelineStatus(['card' => [
            'url' => 'https://example.com/story',
            'title' => 'The story',
            'description' => 'What happened.',
            'image' => 'https://files.mastodon.example/card.jpg',
            'provider_name' => 'Example News',
        ]])]);

        self::assertEquals(
            new LinkCardContent(
                'https://example.com/story',
                'The story',
                'What happened.',
                'https://files.mastodon.example/card.jpg',
                'Example News',
            ),
            $page->knownShares->findLinkCard(self::URI),
        );
    }

    /** @param array<string, mixed> $card */
    #[DataProvider('unusableCards')]
    public function testACardLinkCardsCannotStoreFallsBackToThePageFetch(array $card): void
    {
        $page = MastodonTimelinePage::fromStatuses([self::timelineStatus(['card' => $card])]);

        self::assertNull($page->knownShares->findLinkCard(self::URI));
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function unusableCards(): iterable
    {
        yield 'blank title' => [['url' => 'https://example.com/story', 'title' => ' ']];
        yield 'not a web page' => [['url' => 'ftp://example.com/story', 'title' => 'The story']];
        yield 'no url' => [['title' => 'The story']];
    }

    public function testTheNewestIdIsTheHighestIdWhateverTheOrder(): void
    {
        $page = MastodonTimelinePage::fromStatuses([
            self::timelineStatus(['id' => '99', 'uri' => 'https://mastodon.example/users/bob/statuses/99']),
            self::timelineStatus(['id' => '1000', 'uri' => 'https://mastodon.example/users/bob/statuses/1000']),
            self::timelineStatus(['id' => '998', 'uri' => 'https://mastodon.example/users/bob/statuses/998']),
        ]);

        self::assertSame('1000', $page->newestId);
    }

    /** @param list<string> $ids */
    #[DataProvider('idsOfEqualLength')]
    public function testIdsOfEqualLengthCompareDigitByDigit(array $ids): void
    {
        $page = MastodonTimelinePage::fromStatuses(array_map(
            static fn (string $id): JsonNodeModel => self::timelineStatus([
                'id' => $id,
                'uri' => 'https://mastodon.example/users/bob/statuses/' . $id,
            ]),
            $ids,
        ));

        self::assertSame('109', $page->newestId);
    }

    /** @return iterable<string, array{list<string>}> */
    public static function idsOfEqualLength(): iterable
    {
        yield 'newest first' => [['109', '105']];
        yield 'oldest first' => [['105', '109']];
    }

    public function testAnAuthorUrlThatIsNoWebPageIsDropped(): void
    {
        $status = self::timelineStatus(['account' => ['display_name' => 'Bob', 'url' => 'javascript:alert(1)']]);

        self::assertNull(MastodonTimelinePage::fromStatuses([$status])->parsed->entries[0]->authorUrl);
    }

    public function testAnEntryUrlThatIsNoWebPageFallsBackToTheUri(): void
    {
        $status = self::timelineStatus(['url' => 'javascript:alert(1)']);

        self::assertSame(self::URI, MastodonTimelinePage::fromStatuses([$status])->parsed->entries[0]->url);
    }

    public function testAStatusWithNoWebPageAtAllIsSkipped(): void
    {
        $status = self::timelineStatus(['url' => 'javascript:alert(1)', 'uri' => 'tag:mastodon.example,2026:109']);

        self::assertSame([], MastodonTimelinePage::fromStatuses([$status])->parsed->entries);
    }

    public function testAnAttachmentWithoutAnHttpsUrlIsLeftOut(): void
    {
        $entry = MastodonTimelinePage::fromStatuses([self::timelineStatus(['media_attachments' => [
            ['type' => 'image', 'url' => 'http://files.mastodon.example/a.jpg'],
        ]])])->parsed->entries[0];

        self::assertNull($entry->media->image);
    }

    public function testAStatusWithoutAWebPageDoesNotEndThePage(): void
    {
        $page = MastodonTimelinePage::fromStatuses([
            self::timelineStatus(['uri' => 'tag:x', 'url' => null]),
            self::timelineStatus(),
        ]);

        self::assertCount(1, $page->parsed->entries);
    }

    public function testTheStillAvatarIsPreferred(): void
    {
        $status = self::timelineStatus(['account' => [
            'display_name' => 'Bob',
            'avatar' => 'https://files.mastodon.example/avatars/bob.gif',
            'avatar_static' => 'https://files.mastodon.example/avatars/bob.png',
        ]]);

        self::assertSame(
            'https://files.mastodon.example/avatars/bob.png',
            MastodonTimelinePage::fromStatuses([$status])->parsed->entries[0]->authorAvatarUrl,
        );
    }

    public function testAnAvatarThatIsNoWebImageIsDropped(): void
    {
        $status = self::timelineStatus(['account' => ['display_name' => 'Bob', 'avatar' => 'javascript:alert(1)']]);

        self::assertNull(MastodonTimelinePage::fromStatuses([$status])->parsed->entries[0]->authorAvatarUrl);
    }

    /** @param array<string, string> $booster */
    #[DataProvider('malformedBoosters')]
    public function testABoosterWithoutANameOrAWebPageIsAttributedAsFarAsItCanBe(array $booster, string $expected): void
    {
        $boost = self::timelineStatus(['content' => '', 'account' => $booster, 'reblog' => self::statusFields([])]);

        self::assertSame($expected, MastodonTimelinePage::fromStatuses([$boost])->parsed->entries[0]->contentHtml);
    }

    /** @return iterable<string, array{array<string, string>, string}> */
    public static function malformedBoosters(): iterable
    {
        yield 'no name' => [['display_name' => ' ', 'url' => 'https://mastodon.example/@carol'], self::CONTENT];
        yield 'a name but no web page' => [
            ['display_name' => 'Carol <3', 'url' => 'javascript:alert(1)'],
            self::CONTENT . '<p>Boosted by Carol &lt;3</p>',
        ];
        yield 'a remote handle' => [
            ['acct' => 'carol@other.example', 'display_name' => 'Carol', 'url' => 'https://other.example/@carol'],
            self::CONTENT . '<p>Boosted by <a href="https://other.example/@carol">@carol@other.example</a></p>',
        ];
        yield 'a handle but no web page' => [
            ['acct' => 'carol', 'display_name' => 'Carol', 'url' => 'javascript:alert(1)'],
            self::CONTENT . '<p>Boosted by @carol</p>',
        ];
    }

    public function testAnEmptyPageNamesNoNewestId(): void
    {
        self::assertNull(MastodonTimelinePage::fromStatuses([])->newestId);
    }

    public function testAnAcceptedNativeQuoteIsKnownByTheStatusGuid(): void
    {
        $page = MastodonTimelinePage::fromStatuses([self::timelineStatus(['quote' => self::acceptedQuote()])]);

        self::assertSame('carol@third.example', $page->knownShares->findQuotedPost(self::URI)?->authorHandle);
    }

    public function testABoostedStatusesQuoteIsReadOffTheReblog(): void
    {
        $boost = self::timelineStatus([
            'id' => '200',
            'uri' => 'https://mastodon.example/users/carol/statuses/200/activity',
            'content' => '',
            'account' => ['acct' => 'carol', 'display_name' => 'Carol', 'url' => 'https://mastodon.example/@carol'],
            'reblog' => self::statusFields(['quote' => self::acceptedQuote()]),
        ]);

        $page = MastodonTimelinePage::fromStatuses([$boost]);

        self::assertSame(
            'carol@third.example',
            $page->knownShares->findQuotedPost(self::URI)?->authorHandle,
        );
    }

    public function testAStatusWithoutAQuoteKnowsNone(): void
    {
        $page = MastodonTimelinePage::fromStatuses([self::timelineStatus()]);

        self::assertNull($page->knownShares->findQuotedPost(self::URI));
    }

    public function testAStatusTheInstanceCountsRepliesForIsKnownAsReplied(): void
    {
        $page = MastodonTimelinePage::fromStatuses([self::timelineStatus(['replies_count' => 2])]);

        self::assertTrue($page->knownShares->hasRepliesFor(self::URI));
    }

    public function testAStatusWithoutRepliesIsNotKnownAsReplied(): void
    {
        $unreplied = MastodonTimelinePage::fromStatuses([self::timelineStatus(['replies_count' => 0])]);
        $uncounted = MastodonTimelinePage::fromStatuses([self::timelineStatus()]);

        self::assertFalse($unreplied->knownShares->hasRepliesFor(self::URI));
        self::assertFalse($uncounted->knownShares->hasRepliesFor(self::URI));
    }

    public function testABoostIsKnownAsRepliedByItsOriginalsCount(): void
    {
        $page = MastodonTimelinePage::fromStatuses([self::boostOfAStatusRepliedTo(3)]);

        self::assertTrue($page->knownShares->hasRepliesFor(self::URI));
    }

    public function testAStatusCarriesItsReplyCountAsItsCommentCountAndNoScore(): void
    {
        $counts = MastodonTimelinePage::fromStatuses([self::timelineStatus(['replies_count' => 5])])
            ->parsed->entries[0]->discussionCounts;

        self::assertSame(5, $counts->commentCount);
        self::assertNull($counts->score);
    }

    public function testAStatusWithoutAReplyCountHasNoCommentCount(): void
    {
        $entry = MastodonTimelinePage::fromStatuses([self::timelineStatus()])->parsed->entries[0];

        self::assertNull($entry->discussionCounts->commentCount);
    }

    public function testABoostCarriesItsOriginalsReplyCount(): void
    {
        $page = MastodonTimelinePage::fromStatuses([self::boostOfAStatusRepliedTo(3)]);

        self::assertSame(3, $page->parsed->entries[0]->discussionCounts->commentCount);
    }

    public function testAStatusCarriesItsFavouritesAsItsLikeCount(): void
    {
        $counts = MastodonTimelinePage::fromStatuses([self::timelineStatus(['favourites_count' => 8])])
            ->parsed->entries[0]->discussionCounts;

        self::assertSame(8, $counts->likeCount);
    }

    public function testABoostCarriesItsOriginalsLikeCount(): void
    {
        $boost = self::timelineStatus([
            'id' => '200',
            'uri' => 'https://mastodon.example/users/carol/statuses/200/activity',
            'content' => '',
            'account' => ['acct' => 'carol', 'display_name' => 'Carol', 'url' => 'https://mastodon.example/@carol'],
            'favourites_count' => 0,
            'reblog' => self::statusFields(['favourites_count' => 6]),
        ]);

        $page = MastodonTimelinePage::fromStatuses([$boost]);

        self::assertSame(6, $page->parsed->entries[0]->discussionCounts->likeCount);
    }

    public function testAThreadOnThePageFoldsIntoItsRoot(): void
    {
        $root = self::timelineStatus([
            'id' => '100',
            'uri' => 'https://mastodon.example/users/bob/statuses/100',
            'url' => 'https://mastodon.example/@bob/100',
        ]);
        $first = self::selfReply('101', '100');
        $second = self::selfReply('102', '101');

        $page = MastodonTimelinePage::fromStatuses([$second, $first, $root]);

        self::assertSame(['https://mastodon.example/users/bob/statuses/100'], array_map(
            static fn (ParsedEntryModel $entry): string => $entry->guid,
            $page->parsed->entries,
        ));
        self::assertSame(
            [
                ['https://mastodon.example/users/bob/statuses/100', 'https://mastodon.example/@bob/101'],
                ['https://mastodon.example/users/bob/statuses/100', 'https://mastodon.example/@bob/100'],
            ],
            array_map(
                static fn (TimelineSelfReplyModel $reply): array => [$reply->rootGuid, $reply->parentUrl],
                $page->selfReplies,
            ),
        );
    }

    public function testASelfReplyWhoseParentIsNotOnThePageStaysAnEntry(): void
    {
        $page = MastodonTimelinePage::fromStatuses([self::selfReply('101', '99')]);

        self::assertCount(1, $page->parsed->entries);
        self::assertSame([], $page->selfReplies);
    }

    public function testAReplyToSomeoneElseStaysAnEntry(): void
    {
        $root = self::timelineStatus(['id' => '100']);
        $reply = self::timelineStatus([
            'id' => '101',
            'uri' => 'https://mastodon.example/users/bob/statuses/101',
            'in_reply_to_id' => '100',
            'in_reply_to_account_id' => '8',
        ]);

        self::assertSame([], MastodonTimelinePage::fromStatuses([$reply, $root])->selfReplies);
    }

    public function testAStatusRepliedToItselfStaysAnEntry(): void
    {
        $page = MastodonTimelinePage::fromStatuses([self::selfReply('101', '101')]);

        self::assertCount(1, $page->parsed->entries);
        self::assertSame([], $page->selfReplies);
    }

    public function testStatusesRepliedToEachOtherStayEntries(): void
    {
        $page = MastodonTimelinePage::fromStatuses([self::selfReply('101', '102'), self::selfReply('102', '101')]);

        self::assertCount(2, $page->parsed->entries);
        self::assertSame([], $page->selfReplies);
    }

    public function testASelfReplyUnderARootThatRepliesToSomeoneElseStaysAnEntry(): void
    {
        $root = self::timelineStatus(['id' => '100', 'in_reply_to_id' => '50', 'in_reply_to_account_id' => '8']);

        $page = MastodonTimelinePage::fromStatuses([self::selfReply('101', '100'), $root]);

        self::assertCount(2, $page->parsed->entries);
        self::assertSame([], $page->selfReplies);
    }

    public function testAReplyWhoseParentIsOnThePageNamesTheParentsWebAddress(): void
    {
        $root = self::timelineStatus(['id' => '100', 'url' => 'https://mastodon.example/@bob/100']);
        $reply = self::timelineStatus([
            'id' => '101',
            'uri' => 'https://mastodon.example/users/bob/statuses/101',
            'in_reply_to_id' => '100',
            'in_reply_to_account_id' => '8',
        ]);

        $page = MastodonTimelinePage::fromStatuses([$reply, $root]);

        self::assertSame('https://mastodon.example/@bob/100', $page->parsed->entries[0]->discussion->replyParent);
        self::assertSame([], $page->unresolvedReplyParents);
    }

    public function testAReplyWhoseParentIsOffThePageKeepsTheServersIdAndIsLeftToResolve(): void
    {
        $page = MastodonTimelinePage::fromStatuses([self::selfReply('101', '99')]);

        self::assertSame('99', $page->parsed->entries[0]->discussion->replyParent);
        self::assertSame(['https://mastodon.example/users/bob/statuses/101' => '99'], $page->unresolvedReplyParents);
    }

    public function testAStatusThatAnswersNoneNamesNoParent(): void
    {
        $page = MastodonTimelinePage::fromStatuses([self::timelineStatus()]);

        self::assertNull($page->parsed->entries[0]->discussion->replyParent);
        self::assertSame([], $page->unresolvedReplyParents);
    }

    public function testABoostOfAReplyNamesTheOriginalsParent(): void
    {
        $boost = self::timelineStatus([
            'id' => '103',
            'uri' => 'https://mastodon.example/users/carol/statuses/103',
            'url' => 'https://mastodon.example/@carol/103',
            'account' => ['id' => '9', 'acct' => 'carol', 'url' => 'https://mastodon.example/@carol'],
            'reblog' => self::selfReplyFields('101', '99'),
        ]);

        $entry = MastodonTimelinePage::fromStatuses([$boost])->parsed->entries[0];

        self::assertSame('99', $entry->discussion->replyParent);
    }

    public function testABoostedSelfReplyStaysAnEntry(): void
    {
        $boost = self::timelineStatus([
            'id' => '103',
            'uri' => 'https://mastodon.example/users/carol/statuses/103',
            'url' => 'https://mastodon.example/@carol/103',
            'account' => ['id' => '9', 'acct' => 'carol', 'url' => 'https://mastodon.example/@carol'],
            'reblog' => self::selfReplyFields('101', '100'),
        ]);

        $page = MastodonTimelinePage::fromStatuses([$boost, self::timelineStatus(['id' => '100'])]);

        self::assertCount(2, $page->parsed->entries);
        self::assertSame([], $page->selfReplies);
    }

    public function testASelfRepliesCardIsStillKnown(): void
    {
        $withCard = self::timelineStatus(
            ['card' => ['url' => 'https://example.com/story', 'title' => 'The story']]
            + self::selfReplyFields('101', '100'),
        );

        $page = MastodonTimelinePage::fromStatuses([$withCard, self::timelineStatus(['id' => '100'])]);

        self::assertCount(1, $page->selfReplies);
        self::assertInstanceOf(
            LinkCardContent::class,
            $page->knownShares->findLinkCard('https://mastodon.example/users/bob/statuses/101'),
        );
    }

    /** @param array<string, mixed> $reply */
    #[DataProvider('timelineReplies')]
    public function testATimelineListsAReplyOnlyWhenItAnswersTheAccountOrItsAuthor(array $reply, int $listed): void
    {
        $page = MastodonTimelinePage::fromTimelineStatuses(
            [self::timelineStatus(['in_reply_to_id' => '50'] + $reply)],
            'alice@mastodon.example',
        );

        self::assertCount($listed, $page->parsed->entries);
    }

    /** @return iterable<string, array{array<string, mixed>, int}> */
    public static function timelineReplies(): iterable
    {
        $alice = ['id' => '5', 'acct' => 'alice', 'url' => 'https://mastodon.example/@alice'];
        $dan = ['id' => '8', 'acct' => 'dan@other.example', 'url' => 'https://other.example/@dan'];

        yield 'to the account' => [['in_reply_to_account_id' => '5', 'mentions' => [$dan, $alice]], 1];
        yield 'to its author' => [['in_reply_to_account_id' => '7', 'mentions' => []], 1];
        yield 'to a followed account' => [['in_reply_to_account_id' => '8', 'mentions' => [$dan, $alice]], 0];
        yield 'to an account it does not mention' => [['in_reply_to_account_id' => '9', 'mentions' => [$alice]], 0];
    }

    public function testATimelineListsPostsAndBoostsOfReplies(): void
    {
        $boostOfAReply = self::timelineStatus([
            'id' => '103',
            'uri' => 'https://mastodon.example/users/carol/statuses/103',
            'account' => ['id' => '9', 'acct' => 'carol', 'url' => 'https://mastodon.example/@carol'],
            'reblog' => self::statusFields(['in_reply_to_id' => '50', 'in_reply_to_account_id' => '8']),
        ]);

        $page = MastodonTimelinePage::fromTimelineStatuses(
            [$boostOfAReply, self::timelineStatus()],
            'alice@mastodon.example',
        );

        self::assertCount(2, $page->parsed->entries);
    }

    public function testATimelineCountsADroppedReplyTowardsItsNewestId(): void
    {
        $page = MastodonTimelinePage::fromTimelineStatuses([
            self::timelineStatus(),
            self::timelineStatus([
                'id' => '110',
                'uri' => 'https://mastodon.example/users/bob/statuses/110',
                'in_reply_to_id' => '50',
                'in_reply_to_account_id' => '8',
            ]),
        ], 'alice@mastodon.example');

        self::assertCount(1, $page->parsed->entries);
        self::assertSame('110', $page->newestId);
    }

    private static function boostOfAStatusRepliedTo(int $replies): JsonNodeModel
    {
        return self::timelineStatus([
            'id' => '200',
            'uri' => 'https://mastodon.example/users/carol/statuses/200/activity',
            'created_at' => '2026-10-12T09:30:00Z',
            'content' => '',
            'account' => ['acct' => 'carol', 'display_name' => 'Carol', 'url' => 'https://mastodon.example/@carol'],
            'replies_count' => 0,
            'reblog' => self::statusFields(['replies_count' => $replies]),
        ]);
    }

    private static function selfReply(string $id, string $parentId): JsonNodeModel
    {
        return self::timelineStatus(self::selfReplyFields($id, $parentId));
    }

    /** @return array<string, mixed> */
    private static function selfReplyFields(string $id, string $parentId): array
    {
        return [
            'id' => $id,
            'uri' => 'https://mastodon.example/users/bob/statuses/' . $id,
            'url' => 'https://mastodon.example/@bob/' . $id,
            'in_reply_to_id' => $parentId,
            'in_reply_to_account_id' => '7',
        ];
    }

    /** @return array<string, mixed> */
    private static function acceptedQuote(): array
    {
        return ['state' => 'accepted', 'quoted_status' => self::statusFields([
            'uri' => 'https://third.example/users/carol/statuses/7',
            'url' => 'https://third.example/@carol/7',
            'account' => ['acct' => 'carol@third.example', 'url' => 'https://third.example/@carol'],
        ])];
    }

    /** @param array<string, mixed> $overrides */
    private static function timelineStatus(array $overrides = []): JsonNodeModel
    {
        return JsonNodeModel::fromValue(self::statusFields($overrides));
    }

    /**
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>
     */
    private static function statusFields(array $overrides): array
    {
        return $overrides + [
            'id' => '109',
            'uri' => self::URI,
            'url' => 'https://mastodon.example/@bob/109',
            'created_at' => '2026-10-12T10:00:00.000+02:00',
            'content' => self::CONTENT,
            'spoiler_text' => '',
            'in_reply_to_id' => null,
            'in_reply_to_account_id' => null,
            'account' => [
                'id' => '7',
                'acct' => 'bob',
                'display_name' => 'Bob',
                'url' => 'https://mastodon.example/@bob',
                'avatar' => 'https://files.mastodon.example/avatars/bob.png',
            ],
            'media_attachments' => [],
            'reblog' => null,
            'card' => null,
        ];
    }
}
