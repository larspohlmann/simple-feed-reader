<?php

declare(strict_types=1);

namespace App\Service\Social\Mastodon;

use App\Entity\SocialAccount;
use App\Enum\SocialNetwork;
use App\Service\Foundation\Json\Model\JsonNodeModel;
use App\Service\Foundation\Url\Support\AbsoluteHttpUrl;
use App\Service\Outbound\Fetch\Model\ApiRequestModel;
use App\Service\Outbound\Fetch\Model\ApiResponseModel;
use App\Service\Social\Mastodon\MastodonAccountApi;
use App\Service\Social\Mastodon\MastodonInstanceConfiguration\MastodonInstanceConfigurationInterface;
use App\Service\Social\Mastodon\Support\MastodonStatusAction;
use App\Service\Social\Mastodon\Support\MastodonTextLength;
use App\Service\Social\Publishing\Exception\SocialMediaRefusedException;
use App\Service\Social\Publishing\Exception\SocialPostTooLongException;
use App\Service\Social\Publishing\Model\MediaLimitsModel;
use App\Service\Social\Publishing\Model\PostEmbed\LinkEmbedModel;
use App\Service\Social\Publishing\Model\PostEmbed\PostEmbedModelInterface;
use App\Service\Social\Publishing\Model\PostEmbed\QuotedPostEmbedModel;
use App\Service\Social\Publishing\Model\PublicationModel;
use App\Service\Social\Publishing\Model\PublishedPostModel;
use App\Service\Social\Publishing\PostWriter\PostWriterInterface;
use App\Service\Social\Social\Exception\SocialNetworkUnreachableException;
use App\Service\Social\Social\Exception\SocialPostNotFoundException;
use App\Service\Social\Social\Exception\SocialPostRefusedException;
use App\Service\Social\Social\Model\PostDeletion;
use App\Service\Social\Social\PostDeleter\PostDeleterInterface;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

#[AsTaggedItem(index: SocialNetwork::Mastodon->value)]
final readonly class MastodonPostWriter implements PostWriterInterface, PostDeleterInterface
{
    private const string STATUSES = '/api/v1/statuses';
    private const int BLANK_LINE_LENGTH = 2;
    /** What a link post sets aside for the blank line and the link this writer appends. */
    public const int LINK_ROOM = self::BLANK_LINE_LENGTH + MastodonTextLength::LINK_LENGTH;

    public function __construct(
        private MastodonAccountApi $mastodon,
        private MastodonInstanceConfigurationInterface $instanceConfiguration,
        private MastodonContextReplies $replies,
        private MastodonMediaUploads $mediaUploads,
        private MastodonVideoUploads $videoUploads,
    ) {
    }

    public function publish(SocialAccount $account, PublicationModel $publication): PublishedPostModel
    {
        $statusText = self::buildStatusText($publication);
        $limits = $this->instanceConfiguration->readLimits($account);
        $this->guardLength($limits->declaredMaxCharacters, $publication->draft->contentWarning ?? '', $statusText);
        $this->guardMedia($limits->media, $publication);
        $idempotencyKey = $publication->draft->idempotencyKey;
        $request = ApiRequestModel::postJson(
            $account->getServiceUrl() . self::STATUSES,
            [
                ...self::buildStatusPayload($publication, $statusText),
                ...$this->buildMediaPayload($account, $publication, $limits->media),
            ],
            null === $idempotencyKey ? [] : ['Idempotency-Key' => $idempotencyKey],
        );
        $answer = $this->postStatus($account, $publication, $request);
        $this->mediaUploads->forgetAll($account, $publication->media);
        $this->forgetVideo($account, $publication);
        $status = JsonNodeModel::fromValue($answer->json());
        $address = AbsoluteHttpUrl::keepIfAbsolute($status->string('uri'))
            ?? AbsoluteHttpUrl::keepIfAbsolute($status->string('url'))
            ?? throw new SocialNetworkUnreachableException('Mastodon took the post but named no address for it.');

        $published = new PublishedPostModel($address, AbsoluteHttpUrl::keepIfAbsolute($status->string('url')));

        return null === $publication->thread
            ? $published
            : $published->withComment($this->replies->buildPublishedReply($status, $publication->thread->postAddress));
    }

    public function delete(SocialAccount $account, string $postId): PostDeletion
    {
        $url = $account->getServiceUrl() . MastodonStatusAction::statusPath($postId);
        try {
            $this->mastodon->writeAs($account, ApiRequestModel::delete($url), MastodonAccountApi::STATUSES_SCOPE);
        } catch (SocialPostNotFoundException) {
            return PostDeletion::AlreadyGone;
        }

        return PostDeletion::Deleted;
    }

    /** A refusal may mean Mastodon no longer knows the video's media id, so the next send uploads it anew. */
    private function postStatus(
        SocialAccount $account,
        PublicationModel $publication,
        ApiRequestModel $request,
    ): ApiResponseModel {
        try {
            return $this->mastodon->writeAs($account, $request, MastodonAccountApi::STATUSES_SCOPE);
        } catch (SocialPostRefusedException $exception) {
            $this->forgetVideo($account, $publication);

            throw $exception;
        }
    }

    private function forgetVideo(SocialAccount $account, PublicationModel $publication): void
    {
        if (null !== $publication->video) {
            $this->videoUploads->forget($account, $publication->video);
        }
    }

    private function guardMedia(MediaLimitsModel $limits, PublicationModel $publication): void
    {
        if ([] === $publication->media && null === $publication->video) {
            return;
        }
        if ($publication->embed instanceof QuotedPostEmbedModel) {
            throw new SocialMediaRefusedException('A post that quotes another takes no files.');
        }
        if ($publication->embed instanceof LinkEmbedModel) {
            throw new SocialMediaRefusedException('A post that shares a link takes no files.');
        }
        if (null !== $publication->video) {
            $limits->assertAllowsVideo($publication->video);
        }
        $limits->assertAllowsMedia($publication->media);
    }

    /** @return array{media_ids?: list<string>} */
    private function buildMediaPayload(
        SocialAccount $account,
        PublicationModel $publication,
        MediaLimitsModel $limits,
    ): array {
        if (null !== $publication->video) {
            return ['media_ids' => [$this->videoUploads->ensureUploaded($account, $publication->video)]];
        }

        return [] === $publication->media
            ? []
            : ['media_ids' => $this->mediaUploads->uploadAll($account, $publication->media, $limits)];
    }

    private function guardLength(?int $maxCharacters, string $contentWarning, string $statusText): void
    {
        if (null === $maxCharacters) {
            return;
        }
        if (MastodonTextLength::measureLength($contentWarning, $statusText) > $maxCharacters) {
            throw new SocialPostTooLongException(
                sprintf('A Mastodon post on this server holds %d characters.', $maxCharacters),
            );
        }
    }

    /** @return array<string, string> */
    private static function buildStatusPayload(PublicationModel $publication, string $status): array
    {
        $draft = $publication->draft;

        return array_filter([
            'status' => $status,
            'in_reply_to_id' => $publication->inReplyTo?->postId,
            'quoted_status_id' => self::readQuotedStatusId($publication->embed),
            'visibility' => $draft->visibility,
            'spoiler_text' => $draft->contentWarning,
            'language' => $draft->language,
        ], static fn (?string $value): bool => null !== $value && '' !== $value);
    }

    private static function buildStatusText(PublicationModel $publication): string
    {
        $embed = $publication->embed;

        return $embed instanceof LinkEmbedModel
            ? self::textCarrying($embed->url, $publication->draft->text)
            : $publication->draft->text;
    }

    private static function readQuotedStatusId(?PostEmbedModelInterface $embed): ?string
    {
        return $embed instanceof QuotedPostEmbedModel ? $embed->post->postId : null;
    }

    private static function textCarrying(string $url, string $text): string
    {
        return match (true) {
            '' === trim($text) => $url,
            str_contains($text, $url) => $text,
            default => $text . "\n\n" . $url,
        };
    }
}
