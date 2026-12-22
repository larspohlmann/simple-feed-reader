<?php

declare(strict_types=1);

namespace App\Tests\Service\Social\Publishing;

use App\Entity\SocialAccount;
use App\Service\Social\Media\Exception\StagedMediaNotFoundException;
use App\Service\Social\Media\Model\MediaType;
use App\Service\Social\Media\Model\StagedMediaModel;
use App\Service\Social\Media\StagedMediaStore;
use App\Service\Social\Media\StagedVideoStore;
use App\Service\Social\Publishing\DraftMedia;
use App\Service\Social\Publishing\Model\MediaReferenceModel;
use App\Service\Social\Publishing\Model\PostDraftModel;
use App\Service\Social\Publishing\Model\PostEmbed\LinkEmbedModel;
use App\Service\Social\Publishing\Model\PublicationModel;
use App\Service\Social\Publishing\PostWriting;
use App\Service\Social\Social\ActingAccountGuard;
use App\Service\Social\Social\Exception\SocialAccountNeedsReconnectException;
use App\Tests\DbTestCase;
use App\Tests\Support\FakeMastodonNetwork;
use App\Tests\Support\SeedsUsers;
use App\Tests\Support\SocialAccounts;
use App\Tests\Support\SocialFeeds;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Filesystem\Filesystem;

final class PostWritingTest extends DbTestCase
{
    use SeedsUsers;

    private const string URL = 'https://example.com/article';

    private FakeMastodonNetwork $mastodon;
    private SocialAccount $account;
    private StagedMediaStore $stagedMedia;

    protected function setUp(): void
    {
        parent::setUp();
        $this->mastodon = new FakeMastodonNetwork();
        $this->stagedMedia = new StagedMediaStore(new ArrayAdapter());
        $this->account = SocialFeeds::persistedAccount(
            $this->entityManager,
            SocialAccounts::mastodonOf($this->user('post-writing@example.test')),
        );
    }

    public function testPublishesThroughTheWriterOfTheAccountsNetwork(): void
    {
        $published = $this->writing()->publish($this->account, self::linkPost());

        self::assertSame(['share ' . self::URL . ' Read this'], $this->mastodon->calls);
        self::assertSame(FakeMastodonNetwork::REPLY_URI, $published->address);
    }

    public function testAnAccountThatNeedsReconnectingSharesNothing(): void
    {
        $this->account->markNeedsReconnect();

        try {
            $this->writing()->publish($this->account, self::linkPost());
            self::fail('An account that needs reconnecting must not share.');
        } catch (SocialAccountNeedsReconnectException) {
            self::assertSame([], $this->mastodon->calls);
        }
    }

    private static function linkPost(): PublicationModel
    {
        return new PublicationModel(new PostDraftModel('Read this'))
            ->withEmbed(new LinkEmbedModel(self::URL, 'An article'));
    }

    public function testReferencesAreResolvedForTheAuthor(): void
    {
        $this->stagedMedia->saveMedia(self::stagedImage('staged-1', $this->account->getUser()->requireId()));

        $this->writing()->publish($this->account, self::postWithMedia('staged-1', 'A cat'));

        self::assertNotNull($this->mastodon->lastPublication);
        $media = $this->mastodon->lastPublication->media;
        self::assertCount(1, $media);
        self::assertSame('staged-1', $media[0]->media->id);
        self::assertSame('A cat', $media[0]->altText);
    }

    public function testAForeignStagedIdIsNotFound(): void
    {
        $this->stagedMedia->saveMedia(self::stagedImage('staged-2', $this->account->getUser()->requireId() + 1));

        try {
            $this->writing()->publish($this->account, self::postWithMedia('staged-2', ''));
            self::fail('Someone else\'s staged image must not be attached.');
        } catch (StagedMediaNotFoundException) {
            self::assertSame([], $this->mastodon->calls);
        }
    }

    private static function postWithMedia(string $stagedId, string $altText): PublicationModel
    {
        return new PublicationModel(
            new PostDraftModel('', media: [new MediaReferenceModel($stagedId, $altText)]),
        );
    }

    private static function stagedImage(string $id, int $ownerId): StagedMediaModel
    {
        return new StagedMediaModel($id, $ownerId, MediaType::Image, 'image/png', 'bytes', 10, 10, false, 'data:');
    }

    private function writing(): PostWriting
    {
        $mastodon = $this->mastodon;

        return new PostWriting(
            new ActingAccountGuard($this->entityManager),
            new ServiceLocator(['mastodon' => static fn (): FakeMastodonNetwork => $mastodon]),
            new DraftMedia(
                new StagedVideoStore(new Filesystem(), new MockClock(), sys_get_temp_dir() . '/no-staged-videos'),
                $this->stagedMedia,
            ),
        );
    }
}
