<?php

declare(strict_types=1);

namespace App\Service\Social\Bluesky;

use App\Entity\SocialAccount;
use App\Enum\SocialNetwork;
use App\Service\Social\Bluesky\BlueskyExternalEmbeds;
use App\Service\Social\Bluesky\BlueskyFacets;
use App\Service\Social\Bluesky\BlueskyImageEmbeds;
use App\Service\Social\Bluesky\BlueskyPostKeys;
use App\Service\Social\Bluesky\BlueskyPublishedReplies;
use App\Service\Social\Bluesky\BlueskyRecords;
use App\Service\Social\Bluesky\Model\BlueskyPostKeyModel;
use App\Service\Social\Bluesky\Model\BlueskySentPostModel;
use App\Service\Social\Bluesky\Support\BlueskyRecordUri;
use App\Service\Social\Bluesky\Support\BlueskyStrongRef;
use App\Service\Social\BlueskyPost\Support\AtPostUri;
use App\Service\Social\Publishing\Exception\SocialPostTooLongException;
use App\Service\Social\Publishing\Model\MediaAttachmentModel;
use App\Service\Social\Publishing\Model\PostDraftModel;
use App\Service\Social\Publishing\Model\PostEmbed\LinkEmbedModel;
use App\Service\Social\Publishing\Model\PostEmbed\QuotedPostEmbedModel;
use App\Service\Social\Publishing\Model\PublicationModel;
use App\Service\Social\Publishing\Model\PublishedPostModel;
use App\Service\Social\Publishing\Model\VideoAttachmentModel;
use App\Service\Social\Publishing\PostWriter\PostWriterInterface;
use App\Service\Social\Social\Exception\SocialNetworkUnreachableException;
use App\Service\Social\Social\Model\PostDeletion;
use App\Service\Social\Social\Model\SocialPostModel;
use App\Service\Social\Social\PostDeleter\PostDeleterInterface;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

#[AsTaggedItem(index: SocialNetwork::Bluesky->value)]
final readonly class BlueskyPostWriter implements PostWriterInterface, PostDeleterInterface
{
    public const int MAX_GRAPHEMES = 300;
    private const string QUOTE_EMBED = 'app.bsky.embed.record';
    private const string VIDEO_EMBED = 'app.bsky.embed.video';
    private const string RECORD_WITH_MEDIA_EMBED = 'app.bsky.embed.recordWithMedia';

    public function __construct(
        private BlueskyRecords $records,
        private BlueskyFacets $facets,
        private BlueskyExternalEmbeds $externalEmbeds,
        private BlueskyImageEmbeds $imageEmbeds,
        private BlueskyVideoUploads $videoUploads,
        private BlueskyPostKeys $postKeys,
        private BlueskyPublishedReplies $publishedReplies,
    ) {
    }

    public function publish(SocialAccount $account, PublicationModel $publication): PublishedPostModel
    {
        $draft = $publication->draft;
        self::guardLength($draft);
        $this->imageEmbeds->assertMediaAllowed($publication);

        // Built only when a post is created, so a resend that finds its post uploads no thumbnail or image.
        $fields = fn (): array => [
            'text' => $draft->text,
            ...self::buildReplyField($publication->inReplyTo),
            ...$this->buildEmbedField($account, $publication),
            ...$this->buildFacetsField($draft->text),
            ...(null === $draft->language ? [] : ['langs' => [$draft->language]]),
        ];
        $sent = null === $draft->idempotencyKey
            ? $this->records->createPost($account, $fields(), null)
            : $this->publishedOnce(
                $account,
                $fields,
                $this->postKeys->ensureRecordKey($account, $draft->idempotencyKey),
            );
        $published = new PublishedPostModel($sent->uri, AtPostUri::webUrl($sent->uri));
        if (null === $publication->thread) {
            return $published;
        }
        $comment = $this->publishedReplies->findComment($sent, $publication->thread->postAddress);

        return null === $comment ? $published : $published->withComment($comment);
    }

    public function delete(SocialAccount $account, string $postId): PostDeletion
    {
        return $this->records->delete($account, BlueskyRecordUri::POST, $postId);
    }

    /**
     * The reference PDS answers a create on a record key already taken with a bare 500, so a failed create is looked
     * up before it counts as failed.
     *
     * @param \Closure(): array<string, mixed> $fields
     */
    private function publishedOnce(
        SocialAccount $account,
        \Closure $fields,
        BlueskyPostKeyModel $postKey,
    ): BlueskySentPostModel {
        $existing = $postKey->seenBefore ? $this->records->findPost($account, $postKey->recordKey) : null;
        if (null !== $existing) {
            return $existing;
        }

        try {
            return $this->records->createPost($account, $fields(), $postKey->recordKey);
        } catch (SocialNetworkUnreachableException $exception) {
            try {
                $existing = $this->records->findPost($account, $postKey->recordKey);
            } catch (SocialNetworkUnreachableException) {
                $existing = null;
            }

            return $existing ?? throw $exception;
        }
    }

    /** @throws SocialPostTooLongException */
    private static function guardLength(PostDraftModel $draft): void
    {
        if (grapheme_strlen($draft->text) > self::MAX_GRAPHEMES) {
            throw new SocialPostTooLongException(sprintf('A Bluesky post holds %d characters.', self::MAX_GRAPHEMES));
        }
    }

    /**
     * @return array{reply?: array{
     *     root: array{uri: string, cid: ?string},
     *     parent: array{uri: string, cid: ?string},
     * }}
     */
    private static function buildReplyField(?SocialPostModel $target): array
    {
        if (null === $target) {
            return [];
        }
        $parent = BlueskyStrongRef::fromPost($target);
        $root = $target->postContext->threadRoot;

        return ['reply' => [
            'root' => null === $root ? $parent : ['uri' => $root->uri, 'cid' => $root->contentId],
            'parent' => $parent,
        ]];
    }

    /** @return array{embed?: array<string, mixed>} */
    private function buildEmbedField(SocialAccount $account, PublicationModel $publication): array
    {
        $embed = $publication->embed;
        $media = $this->findMediaEmbed($account, $publication);
        if (null !== $media) {
            return ['embed' => $embed instanceof QuotedPostEmbedModel
                ? self::buildQuoteWithMedia($embed, $media)
                : $media];
        }

        return match (true) {
            $embed instanceof QuotedPostEmbedModel => ['embed' => self::buildQuoteEmbed($embed)],
            $embed instanceof LinkEmbedModel => ['embed' => $this->externalEmbeds->prepareEmbed($account, $embed->url)],
            default => [],
        };
    }

    /** @return array<string, mixed>|null the embed for the publication's files, which this uploads */
    private function findMediaEmbed(SocialAccount $account, PublicationModel $publication): ?array
    {
        if (null !== $publication->video) {
            return $this->buildVideoEmbed($account, $publication->video);
        }
        $media = $publication->media;
        if ([] === $media) {
            return null;
        }

        return $media[0]->media->animated
            ? $this->buildGifEmbed($account, $media[0])
            : $this->imageEmbeds->prepareImages($account, $media);
    }

    /**
     * @param array<string, mixed> $media
     *
     * @return array<string, mixed>
     */
    private static function buildQuoteWithMedia(QuotedPostEmbedModel $quote, array $media): array
    {
        return ['$type' => self::RECORD_WITH_MEDIA_EMBED, 'record' => self::buildQuoteEmbed($quote), 'media' => $media];
    }

    /** @return array<string, mixed> */
    private function buildVideoEmbed(SocialAccount $account, VideoAttachmentModel $video): array
    {
        $dimensions = $video->video->facts->dimensions();

        return [
            '$type' => self::VIDEO_EMBED,
            'video' => $this->videoUploads->uploadVideo($account, $video),
            'alt' => $video->altText,
            ...(null === $dimensions ? [] : ['aspectRatio' => $dimensions]),
            'presentation' => 'default',
        ];
    }

    /** @return array<string, mixed> */
    private function buildGifEmbed(SocialAccount $account, MediaAttachmentModel $gif): array
    {
        return [
            '$type' => self::VIDEO_EMBED,
            'video' => $this->videoUploads->uploadGif($account, $gif),
            'alt' => $gif->altText,
            'aspectRatio' => ['width' => $gif->media->width, 'height' => $gif->media->height],
            'presentation' => 'gif',
        ];
    }

    /** @return array{'$type': string, record: array{uri: string, cid: ?string}} */
    private static function buildQuoteEmbed(QuotedPostEmbedModel $quote): array
    {
        return ['$type' => self::QUOTE_EMBED, 'record' => BlueskyStrongRef::fromPost($quote->post)];
    }

    /** @return array{facets?: non-empty-list<mixed>} */
    private function buildFacetsField(string $text): array
    {
        $facets = $this->facets->buildFacets($text);

        return [] === $facets ? [] : ['facets' => $facets];
    }
}
