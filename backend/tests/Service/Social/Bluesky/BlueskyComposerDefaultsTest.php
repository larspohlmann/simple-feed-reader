<?php

declare(strict_types=1);

namespace App\Tests\Service\Social\Bluesky;

use App\Service\Social\Bluesky\BlueskyComposerDefaults;
use App\Service\Social\Media\MediaStaging;
use App\Service\Social\Publishing\Model\MediaLimitsModel;
use App\Service\Social\Publishing\Model\PostDraftModel;
use App\Service\Social\Publishing\Model\PostEmbed\LinkEmbedModel;
use App\Service\Social\Publishing\Model\PublicationModel;
use App\Service\Social\Publishing\Model\VideoLimitsModel;
use App\Service\Social\Social\Model\SocialPostModel;
use App\Tests\Support\SocialApiWiring;
use PHPUnit\Framework\TestCase;

final class BlueskyComposerDefaultsTest extends TestCase
{
    public function testEveryPublicationHolds300Graphemes(): void
    {
        $account = SocialApiWiring::blueskyAccount();
        $standalone = new PublicationModel(new PostDraftModel(''));
        $post = SocialPostModel::onBluesky($account, 'at://did:plc:ann/app.bsky.feed.post/1', 'cid');
        $publications = [
            $standalone,
            $standalone->withEmbed(new LinkEmbedModel('https://example.com', 'A title')),
            $standalone->withReplyTo($post),
        ];

        foreach ($publications as $publication) {
            self::assertSame(
                300,
                (new BlueskyComposerDefaults())
                    ->resolveDefaults($account, $publication, static fn (): ?SocialPostModel => null)->maxCharacters,
            );
        }
    }

    public function testBlueskyOffersFourImagesOfTwoMegabytesAndAnAnimatedGifOfTwentyMegabytes(): void
    {
        $account = SocialApiWiring::blueskyAccount();

        $defaults = (new BlueskyComposerDefaults())->resolveDefaults(
            $account,
            new PublicationModel(new PostDraftModel('')),
            static fn (): ?SocialPostModel => null,
        );

        self::assertEquals(
            new MediaLimitsModel(
                4,
                MediaStaging::ACCEPTED_TYPES,
                2_000_000,
                null,
                null,
                true,
                20_000_000,
                new VideoLimitsModel(['video/mp4', 'video/quicktime', 'video/webm'], 300_000_000, 600_000, null),
            ),
            $defaults->media,
        );
    }

    public function testLinkPostsOfferNoMedia(): void
    {
        $account = SocialApiWiring::blueskyAccount();
        $link = (new PublicationModel(new PostDraftModel('')))
            ->withEmbed(new LinkEmbedModel('https://example.com', 'A title'));

        $defaults = (new BlueskyComposerDefaults())
            ->resolveDefaults($account, $link, static fn (): ?SocialPostModel => null);

        self::assertNull($defaults->media);
    }
}
