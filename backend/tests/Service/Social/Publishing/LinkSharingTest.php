<?php

declare(strict_types=1);

namespace App\Tests\Service\Social\Publishing;

use App\Entity\LinkCardContent;
use App\Entity\SocialAccount;
use App\Entity\User;
use App\Enum\SocialNetwork;
use App\Repository\SocialAccountRepository;
use App\Service\Content\LinkCard\PageCardReader\PageCardReaderInterface;
use App\Service\Foundation\Url\UrlNormalizer;
use App\Service\Outbound\Image\ImageFitter\ImageFitterInterface;
use App\Service\Outbound\Image\ImageResizer\ImageResizerInterface;
use App\Service\Social\Bluesky\BlueskyExternalEmbeds;
use App\Service\Social\Bluesky\BlueskyFacets;
use App\Service\Social\Bluesky\BlueskyImageEmbeds;
use App\Service\Social\Bluesky\BlueskyPostResolver;
use App\Service\Social\Bluesky\BlueskyPostWriter;
use App\Service\Social\Media\MediaUploadMemory;
use App\Service\Social\Media\StagedMediaStore;
use App\Service\Social\Media\StagedVideoStore;
use App\Service\Social\Publishing\ComposerContexts;
use App\Service\Social\Publishing\DraftMedia;
use App\Service\Social\Publishing\Exception\SocialPostTextMissingException;
use App\Service\Social\Publishing\LinkSharing;
use App\Service\Social\Publishing\Model\ComposerDefaultsModel;
use App\Service\Social\Publishing\Model\ComposerKind;
use App\Service\Social\Publishing\Model\LinkTargetModel;
use App\Service\Social\Publishing\Model\PostDraftModel;
use App\Service\Social\Publishing\Model\PublicationModel;
use App\Service\Social\Publishing\Model\PublishedPostModel;
use App\Service\Social\Publishing\PostWriter\PostWriterInterface;
use App\Service\Social\Publishing\PostWriting;
use App\Service\Social\Publishing\SharedPostQuoteFinder;
use App\Service\Social\Social\ActingAccountGuard;
use App\Service\Social\Social\Exception\NoSocialAccountForNetworkException;
use App\Service\Social\Social\Exception\SocialAccountNotFoundException;
use App\Service\Social\Social\Exception\SocialNetworkUnreachableException;
use App\Service\Social\Social\Exception\SocialPostNotFoundException;
use App\Service\Social\Social\Exception\SocialPostRefusedException;
use App\Service\Social\Social\Model\PostContextModel;
use App\Service\Social\Social\Model\PostPreviewModel;
use App\Service\Social\Social\SharedPageCards;
use App\Service\Social\Social\SocialPostFinder;
use App\Tests\DbTestCase;
use App\Tests\Support\AssertsRefusal;
use App\Tests\Support\FakeComposerDefaults;
use App\Tests\Support\FakeLemmyComposerDefaults;
use App\Tests\Support\FakeMastodonNetwork;
use App\Tests\Support\RoutedHttpClient;
use App\Tests\Support\SeedsUsers;
use App\Tests\Support\SocialAccounts;
use App\Tests\Support\SocialApiWiring;
use App\Tests\Support\SocialFeeds;
use App\Tests\Support\SocialRuleWiring;
use App\Tests\Support\StubFeedFetcher;
use App\Tests\Support\StubGuardedImageDownloader;
use App\Tests\Support\StubPageCardReader;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Container\ContainerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\Response\MockResponse;

final class LinkSharingTest extends DbTestCase
{
    use AssertsRefusal;
    use SeedsUsers;

    private const string ARTICLE_URL = 'https://news.example/article?id=7';
    private const string STATUS_URL = 'https://mastodon.social/@Gargron/110';
    private const string BLUESKY_POST_URL = 'https://bsky.app/profile/bob.test/post/3abc';
    private const string BOB_POST = 'at://did:plc:bob/app.bsky.feed.post/3abc';
    private const string RESOLVE_HANDLE = 'GET https://public.api.bsky.app/xrpc/com.atproto.identity.resolveHandle'
        . '?handle=bob.test';
    private const string SESSION = 'POST https://pds.example.test/xrpc/com.atproto.server.createSession';
    private const string GET_BOB_POST = 'GET https://pds.example.test/xrpc/app.bsky.feed.getPosts?uris='
        . 'at%3A%2F%2Fdid%3Aplc%3Abob%2Fapp.bsky.feed.post%2F3abc';
    private const string CREATE_RECORD = 'POST https://pds.example.test/xrpc/com.atproto.repo.createRecord';

    private FakeMastodonNetwork $mastodon;
    private StubPageCardReader $pages;
    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->mastodon = new FakeMastodonNetwork();
        $this->pages = new StubPageCardReader();
        $this->owner = $this->user('link-posts@example.test');
    }

    public function testTheComposerWritesAsTheNetworksDefaultAccountWithItsOwnDefaults(): void
    {
        $first = SocialFeeds::persistedAccount($this->entityManager, SocialAccounts::mastodonOf($this->owner));
        $default = SocialFeeds::persistedAccount(
            $this->entityManager,
            SocialAccounts::mastodonAs($this->owner, 'bea@mastodon.example'),
        );
        $default->becomeDefault();
        SocialFeeds::persistedAccount($this->entityManager, SocialAccounts::blueskyOf($this->owner));
        $this->entityManager->flush();

        $context = $this->linkSharing()->prepareContext($this->owner, self::target(null));

        self::assertSame([$default, $first], $context->accounts);
        self::assertSame($default, $context->account);
        self::assertTrue($context->canSend);
        self::assertEquals(new ComposerDefaultsModel(475, 'public'), $context->defaults);
        self::assertSame([], $this->mastodon->calls);
    }

    public function testTheLinkComposerStartsWithTheTitleAlone(): void
    {
        SocialFeeds::persistedAccount($this->entityManager, SocialAccounts::mastodonOf($this->owner));
        $target = new LinkTargetModel(SocialNetwork::Mastodon, null, self::ARTICLE_URL . '&utm_source=x', 'A story');

        $context = $this->linkSharing()->prepareContext($this->owner, $target);

        self::assertSame(ComposerKind::Link, $context->kind);
        self::assertSame('A story', $context->text);
    }

    public function testTheSharedAddressKeepsItsFragment(): void
    {
        SocialFeeds::persistedAccount($this->entityManager, SocialAccounts::mastodonOf($this->owner));
        $page = 'https://news.example/page';
        $target = new LinkTargetModel(SocialNetwork::Mastodon, null, $page . '?utm_source=x#comment-5', 'A story');

        $context = $this->linkSharing()->prepareContext($this->owner, $target);

        self::assertSame('A story', $context->text);
        self::assertSame([$page . '#comment-5'], $this->pages->readUrls());
    }

    public function testTheComposerShowsTheCardOfThePageTheLinkPostShares(): void
    {
        SocialFeeds::persistedAccount($this->entityManager, SocialAccounts::mastodonOf($this->owner));

        $context = $this->linkSharing()->prepareContext($this->owner, self::target(null));

        self::assertEquals(
            new LinkCardContent(self::ARTICLE_URL, 'Card for ' . self::ARTICLE_URL, null, null, 'example.com'),
            $context->subject,
        );
        self::assertSame([self::ARTICLE_URL], $this->pages->readUrls());
    }

    public function testTheComposerShowsAPageThatCannotBeReadByItsHost(): void
    {
        SocialFeeds::persistedAccount($this->entityManager, SocialAccounts::mastodonOf($this->owner));
        $missing = 'https://news.example/missing';

        $context = $this->linkSharing()->prepareContext($this->owner, self::target(null, $missing));

        self::assertEquals(
            new LinkCardContent($missing, 'news.example', null, null, 'news.example'),
            $context->subject,
        );
    }

    public function testTheComposerWritesAsTheChosenAccount(): void
    {
        SocialFeeds::persistedAccount($this->entityManager, SocialAccounts::mastodonOf($this->owner));
        $chosen = SocialFeeds::persistedAccount(
            $this->entityManager,
            SocialAccounts::mastodonAs($this->owner, 'bea@mastodon.example'),
        );

        $context = $this->linkSharing()->prepareContext($this->owner, self::target($chosen->requireId()));

        self::assertSame($chosen, $context->account);
    }

    public function testALinkPostSharesTheNormalisedAddressAsTheDefaultAccount(): void
    {
        SocialFeeds::persistedAccount($this->entityManager, SocialAccounts::mastodonOf($this->owner));

        $published = $this->linkSharing()->publish(
            $this->owner,
            self::target(null, self::ARTICLE_URL . '&utm_source=x'),
            new PublicationModel(new PostDraftModel('Worth reading')),
        );

        self::assertSame(['share ' . self::ARTICLE_URL . ' Worth reading'], $this->mastodon->calls);
        self::assertSame([], $this->pages->readUrls());
        self::assertEquals(
            new PublishedPostModel(FakeMastodonNetwork::REPLY_URI, FakeMastodonNetwork::REPLY_URI),
            $published,
        );
    }

    public function testTheComposerForAStatusOnTheAccountsNetworkShowsTheStatusItQuotes(): void
    {
        SocialFeeds::persistedAccount($this->entityManager, SocialAccounts::mastodonOf($this->owner));
        $preview = new PostPreviewModel('Eugen', '@Gargron@mastodon.social', 'Hello');
        $this->mastodon->knowsThePostContext(new PostContextModel(preview: $preview));

        $context = $this->linkSharing()->prepareContext($this->owner, self::target(null, self::STATUS_URL));

        self::assertSame($preview, $context->subject);
        self::assertSame(ComposerKind::Quote, $context->kind);
        self::assertSame('', $context->text);
        self::assertSame(['resolve ' . self::STATUS_URL], $this->mastodon->calls);
        self::assertSame([], $this->pages->readUrls());
    }

    public function testTheLinkComposerStartsWithTheSelectedQuoteAlone(): void
    {
        SocialFeeds::persistedAccount($this->entityManager, SocialAccounts::mastodonOf($this->owner));
        $target = new LinkTargetModel(
            SocialNetwork::Mastodon,
            null,
            self::ARTICLE_URL,
            'A story',
            'A line worth sharing',
        );

        $context = $this->linkSharing()->prepareContext($this->owner, $target);

        self::assertSame(ComposerKind::Link, $context->kind);
        self::assertSame('“A line worth sharing”', $context->text);
    }

    public function testALemmyLinkStartsFromTheQuoteAloneNotTheTitle(): void
    {
        SocialFeeds::persistedAccount($this->entityManager, SocialAccounts::lemmyOf($this->owner));
        $withoutQuote = new LinkTargetModel(SocialNetwork::Lemmy, null, self::ARTICLE_URL, 'A story');
        $withQuote = new LinkTargetModel(SocialNetwork::Lemmy, null, self::ARTICLE_URL, 'A story', 'foo');

        $plain = $this->linkSharing()->prepareContext($this->owner, $withoutQuote);
        $quoting = $this->linkSharing()->prepareContext($this->owner, $withQuote);

        self::assertSame('', $plain->text);
        self::assertSame('“foo”', $quoting->text);
        self::assertSame('A story', $quoting->defaults->lemmyPost?->title);
    }

    public function testTheSharedAddressKeepsTheTextFragmentThatPointsAtTheQuote(): void
    {
        SocialFeeds::persistedAccount($this->entityManager, SocialAccounts::mastodonOf($this->owner));
        $page = 'https://news.example/page#:~:text=A%20line%20worth%20sharing';
        $target = new LinkTargetModel(SocialNetwork::Mastodon, null, $page, 'A story', 'A line worth sharing');

        $context = $this->linkSharing()->prepareContext($this->owner, $target);

        self::assertSame('“A line worth sharing”', $context->text);
    }

    public function testTheComposerForAQuotedStatusStartsWithTheSelectedQuote(): void
    {
        SocialFeeds::persistedAccount($this->entityManager, SocialAccounts::mastodonOf($this->owner));
        $preview = new PostPreviewModel('Eugen', '@Gargron@mastodon.social', 'Hello');
        $this->mastodon->knowsThePostContext(new PostContextModel(preview: $preview));
        $target = new LinkTargetModel(SocialNetwork::Mastodon, null, self::STATUS_URL, '', 'A line worth sharing');

        $context = $this->linkSharing()->prepareContext($this->owner, $target);

        self::assertSame(ComposerKind::Quote, $context->kind);
        self::assertSame($preview, $context->subject);
        self::assertSame('“A line worth sharing”', $context->text);
    }

    public function testTheComposerForAStatusThatTakesNoQuoteShowsItsPageCard(): void
    {
        SocialFeeds::persistedAccount($this->entityManager, SocialAccounts::mastodonOf($this->owner));
        $this->mastodon->knowsThePostContext(new PostContextModel(canQuote: false));

        $context = $this->linkSharing()->prepareContext($this->owner, self::target(null, self::STATUS_URL));

        self::assertInstanceOf(LinkCardContent::class, $context->subject);
        self::assertSame(self::STATUS_URL, $context->subject->url);
    }

    public function testAStatusSharedOnItsOwnNetworkIsQuoted(): void
    {
        SocialFeeds::persistedAccount($this->entityManager, SocialAccounts::mastodonOf($this->owner));

        $published = $this->linkSharing()->publish(
            $this->owner,
            self::target(null, self::STATUS_URL),
            new PublicationModel(new PostDraftModel('Look')),
        );

        self::assertSame(
            ['resolve ' . self::STATUS_URL, 'quote ' . FakeMastodonNetwork::STATUS_ID . ' Look'],
            $this->mastodon->calls,
        );
        self::assertEquals(
            new PublishedPostModel(FakeMastodonNetwork::REPLY_URI, FakeMastodonNetwork::REPLY_URI),
            $published,
        );
    }

    public function testBlankTextQuoteThrows(): void
    {
        SocialFeeds::persistedAccount($this->entityManager, SocialAccounts::mastodonOf($this->owner));

        $this->assertRefused(
            fn () => $this->linkSharing()->publish(
                $this->owner,
                self::target(null, self::STATUS_URL),
                new PublicationModel(new PostDraftModel('  ')),
            ),
            SocialPostTextMissingException::class,
            'A quote of a post needs some text of its own.',
        );
        self::assertSame(['resolve ' . self::STATUS_URL], $this->mastodon->calls);
    }

    public function testAStatusWhoseAuthorForbidsQuotingIsSharedAsALink(): void
    {
        SocialFeeds::persistedAccount($this->entityManager, SocialAccounts::mastodonOf($this->owner));
        $this->mastodon->knowsThePostContext(new PostContextModel(canQuote: false));

        $this->linkSharing()->publish(
            $this->owner,
            self::target(null, self::STATUS_URL),
            new PublicationModel(new PostDraftModel('Look')),
        );

        self::assertSame(
            ['resolve ' . self::STATUS_URL, 'share ' . self::STATUS_URL . ' Look'],
            $this->mastodon->calls,
        );
    }

    /** @return iterable<string, array{\Throwable}> */
    public static function unresolvedStatuses(): iterable
    {
        yield 'gone' => [new SocialPostNotFoundException('The post is no longer on Mastodon.')];
        yield 'unreachable' => [new SocialNetworkUnreachableException('The instance did not answer.')];
    }

    #[DataProvider('unresolvedStatuses')]
    public function testAStatusTheAccountCannotFindIsSharedAsALink(\Throwable $failure): void
    {
        SocialFeeds::persistedAccount($this->entityManager, SocialAccounts::mastodonOf($this->owner));
        $this->mastodon->onResolve(static fn () => throw $failure);

        $this->linkSharing()->publish(
            $this->owner,
            self::target(null, self::STATUS_URL),
            new PublicationModel(new PostDraftModel('Look')),
        );

        self::assertSame(
            ['resolve ' . self::STATUS_URL, 'share ' . self::STATUS_URL . ' Look'],
            $this->mastodon->calls,
        );
    }

    public function testABlueskyPostSharedOnMastodonIsALinkPost(): void
    {
        SocialFeeds::persistedAccount($this->entityManager, SocialAccounts::mastodonOf($this->owner));

        $this->linkSharing()->publish(
            $this->owner,
            self::target(null, self::BLUESKY_POST_URL),
            new PublicationModel(new PostDraftModel('Look')),
        );

        self::assertSame(['share ' . self::BLUESKY_POST_URL . ' Look'], $this->mastodon->calls);
    }

    public function testABlueskyPostSharedOnBlueskyIsQuotedByItsAuthorsDidWithoutReadingThePage(): void
    {
        SocialFeeds::persistedAccount($this->entityManager, SocialAccounts::blueskyOf($this->owner));
        $http = new RoutedHttpClient([
            self::RESOLVE_HANDLE => new MockResponse('{"did":"did:plc:bob"}'),
            self::SESSION => SocialApiWiring::blueskySessionAnswer('jwt-1'),
            self::GET_BOB_POST => new MockResponse(
                '{"posts":[{"uri":"' . self::BOB_POST . '","cid":"bafy-bob"}]}',
            ),
            self::CREATE_RECORD => new MockResponse(
                '{"uri":"at://did:plc:alice/app.bsky.feed.post/3new","cid":"bafy-new"}',
            ),
        ]);
        $pageCards = $this->createMock(PageCardReaderInterface::class);
        $pageCards->expects($this->never())->method('read');

        $this->blueskyLinkSharing($http, $pageCards)->publish(
            $this->owner,
            new LinkTargetModel(SocialNetwork::Bluesky, null, self::BLUESKY_POST_URL),
            new PublicationModel(new PostDraftModel('Look')),
        );

        $lastRequest = array_last($http->requests);
        self::assertIsArray($lastRequest);
        self::assertSame(self::CREATE_RECORD, $lastRequest['method'] . ' ' . $lastRequest['url']);
        $created = json_decode($lastRequest['body'], true);
        self::assertIsArray($created);
        self::assertIsArray($created['record']);
        self::assertSame(
            ['$type' => 'app.bsky.embed.record', 'record' => ['uri' => self::BOB_POST, 'cid' => 'bafy-bob']],
            $created['record']['embed'],
        );
    }

    public function testAnAccountOnAnotherNetworkOrOfAnotherUserCannotBeChosen(): void
    {
        SocialFeeds::persistedAccount($this->entityManager, SocialAccounts::mastodonOf($this->owner));
        $bluesky = SocialFeeds::persistedAccount($this->entityManager, SocialAccounts::blueskyOf($this->owner));
        $foreign = SocialFeeds::persistedAccount(
            $this->entityManager,
            SocialAccounts::mastodonOf($this->user('someone-else@example.test')),
        );

        foreach ([$bluesky, $foreign] as $account) {
            $this->assertRefused(
                fn (): mixed => $this->linkSharing()->publish(
                    $this->owner,
                    self::target($account->requireId()),
                    self::publication(),
                ),
                SocialAccountNotFoundException::class,
                'Only an account of the user on the asked network can post the link.',
            );
        }
        self::assertSame([], $this->mastodon->calls);
    }

    public function testAUserWithoutAnAccountOnTheNetworkCannotPostTheLink(): void
    {
        SocialFeeds::persistedAccount($this->entityManager, SocialAccounts::blueskyOf($this->owner));

        $this->expectException(NoSocialAccountForNetworkException::class);

        $this->linkSharing()->prepareContext($this->owner, self::target(null));
    }

    /** @return iterable<string, array{string}> */
    public static function noLinks(): iterable
    {
        yield 'a blank address' => [''];
        yield 'no address at all' => ['not a url'];
    }

    #[DataProvider('noLinks')]
    public function testAnAddressTheNormaliserRejectsIsRefusedBeforeAnyAccountIsLookedUp(string $url): void
    {
        $missingAccountId = 999999;

        $this->assertRefused(
            fn (): mixed => $this->linkSharing()->publish(
                $this->owner,
                self::target($missingAccountId, $url),
                self::publication(),
            ),
            SocialPostRefusedException::class,
            'An address that is no link is refused before the account is looked for.',
        );
        self::assertSame([], $this->mastodon->calls);
    }

    private static function target(?int $accountId, string $url = self::ARTICLE_URL): LinkTargetModel
    {
        return new LinkTargetModel(SocialNetwork::Mastodon, $accountId, $url);
    }

    private static function publication(): PublicationModel
    {
        return new PublicationModel(new PostDraftModel('Hi'));
    }

    private function linkSharing(): LinkSharing
    {
        $mastodon = $this->mastodon;
        $network = new ServiceLocator(['mastodon' => static fn (): FakeMastodonNetwork => $mastodon]);

        return $this->linkSharingOver($network, $network, $this->pages);
    }

    private function blueskyLinkSharing(RoutedHttpClient $http, PageCardReaderInterface $pageCards): LinkSharing
    {
        $client = $http->client();
        $resolver = new BlueskyPostResolver(
            SocialApiWiring::blueskySessions($client),
            SocialApiWiring::blueskyIdentityResolver($client),
        );
        $writer = new BlueskyPostWriter(
            SocialApiWiring::blueskyRecords($client),
            new BlueskyFacets(SocialApiWiring::blueskyIdentityResolver($client)),
            new BlueskyExternalEmbeds(
                new SharedPageCards($pageCards, new NullLogger()),
                new StubGuardedImageDownloader(),
                $this->createStub(ImageResizerInterface::class),
                SocialApiWiring::blueskySessions($client),
                new NullLogger(),
            ),
            new BlueskyImageEmbeds(
                SocialApiWiring::blueskySessions($client),
                $this->createStub(ImageFitterInterface::class),
                new MediaUploadMemory(new ArrayAdapter()),
            ),
            SocialApiWiring::blueskyVideoUploads($client, new MockClock('2026-12-20 12:00:00')),
            SocialApiWiring::blueskyPostKeys(new ArrayAdapter()),
            SocialApiWiring::blueskyPublishedReplies($client, new StubFeedFetcher()),
        );

        return $this->linkSharingOver(
            new ServiceLocator(['bluesky' => static fn (): BlueskyPostResolver => $resolver]),
            new ServiceLocator(['bluesky' => static fn (): BlueskyPostWriter => $writer]),
            $pageCards,
        );
    }

    /** @param ServiceLocator<PostWriterInterface> $writers */
    private function linkSharingOver(
        ContainerInterface $resolvers,
        ServiceLocator $writers,
        PageCardReaderInterface $pageCards,
    ): LinkSharing {
        /** @var SocialAccountRepository $accounts */
        $accounts = $this->entityManager->getRepository(SocialAccount::class);
        $guard = new ActingAccountGuard($this->entityManager);
        $fakeDefaults = static fn (): FakeComposerDefaults => new FakeComposerDefaults();
        $defaults = new ServiceLocator([
            'mastodon' => $fakeDefaults,
            'bluesky' => $fakeDefaults,
            'lemmy' => static fn (): FakeLemmyComposerDefaults => new FakeLemmyComposerDefaults(),
        ]);
        $chooser = SocialFeeds::actingAccountChooser($this->entityManager, $accounts);
        $postAddresses = SocialRuleWiring::postAddresses();
        $posts = new SocialPostFinder($chooser, $guard, $resolvers, $postAddresses);

        return new LinkSharing(
            $chooser,
            new UrlNormalizer(),
            new PostWriting($guard, $writers, new DraftMedia(
                new StagedVideoStore(new Filesystem(), new MockClock(), sys_get_temp_dir() . '/no-staged-videos'),
                new StagedMediaStore(new ArrayAdapter()),
            )),
            new SharedPostQuoteFinder($posts, $postAddresses),
            new ComposerContexts(
                $accounts,
                $posts,
                new SharedPageCards($pageCards, new NullLogger()),
                $defaults,
                $postAddresses,
            ),
        );
    }
}
