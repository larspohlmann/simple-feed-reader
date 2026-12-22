<?php

declare(strict_types=1);

namespace App\Service\Social\Lemmy;

use App\Entity\SocialAccount;
use App\Enum\SocialNetwork;
use App\Service\Content\Comments\CommentBodyRenderer;
use App\Service\Content\Comments\Model\LemmyPostModel;
use App\Service\Content\Comments\Pass\LemmyThread;
use App\Service\Foundation\Json\Model\JsonNodeModel;
use App\Service\Foundation\Url\Support\AbsoluteHttpUrl;
use App\Service\Foundation\Url\Support\LemmyPostUrl;
use App\Service\Social\Lemmy\Model\LemmyPostAttemptModel;
use App\Service\Social\Lemmy\Support\LemmyPostLimits;
use App\Service\Social\Publishing\Exception\SocialMediaRefusedException;
use App\Service\Social\Publishing\Exception\SocialPostCommunityMissingException;
use App\Service\Social\Publishing\Exception\SocialPostTitleTooShortException;
use App\Service\Social\Publishing\Exception\SocialPostTooLongException;
use App\Service\Social\Publishing\Model\PostDraftModel;
use App\Service\Social\Publishing\Model\PostEmbed\LinkEmbedModel;
use App\Service\Social\Publishing\Model\PostEmbed\PostEmbedModelInterface;
use App\Service\Social\Publishing\Model\PostEmbed\QuotedPostEmbedModel;
use App\Service\Social\Publishing\Model\PublicationModel;
use App\Service\Social\Publishing\Model\PublishedPostModel;
use App\Service\Social\Publishing\PostWriter\PostWriterInterface;
use App\Service\Social\Social\Exception\SocialNetworkUnreachableException;
use App\Service\Social\Social\Exception\SocialPostNotFoundException;
use App\Service\Social\Social\Exception\SocialPostRefusedException;
use App\Service\Social\Social\Exception\SocialWriteOutcomeUnknownException;
use App\Service\Social\Social\Model\PostDeletion;
use App\Service\Social\Social\Model\SocialPostModel;
use App\Service\Social\Social\PostDeleter\PostDeleterInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

#[AsTaggedItem(index: SocialNetwork::Lemmy->value)]
final readonly class LemmyPostWriter implements PostWriterInterface, PostDeleterInterface
{
    private const string NO_QUOTES = 'Lemmy takes no quotes.';
    private const string NO_MEDIA = 'Lemmy takes no files here.';
    private const string UNREADABLE_DELETION = 'This is not a Lemmy post or comment this reader can delete.';
    private const int LANDING_WAIT_SECONDS = 30;
    private const int LANDING_POLL_SECONDS = 4;

    public function __construct(
        private LemmyAccountApi $lemmy,
        private LemmyPosts $posts,
        private LemmyOwnPosts $ownPosts,
        private CommentBodyRenderer $bodies,
        private ClockInterface $clock,
    ) {
    }

    public function publish(SocialAccount $account, PublicationModel $publication): PublishedPostModel
    {
        if ([] !== $publication->draft->media || null !== $publication->video) {
            throw new SocialMediaRefusedException(self::NO_MEDIA);
        }
        if ($publication->embed instanceof QuotedPostEmbedModel) {
            throw new SocialPostRefusedException(self::NO_QUOTES);
        }
        if (null !== $publication->inReplyTo) {
            return $this->publishComment($account, $publication, $publication->inReplyTo);
        }

        $payload = self::buildPostPayload($publication);
        $attempt = new LemmyPostAttemptModel($payload['name'], $payload['community_id'], $this->clock->now());

        try {
            $answer = $this->lemmy->publishPost($account, $payload);
        } catch (SocialWriteOutcomeUnknownException $unknown) {
            return $this->awaitLanded($account, $attempt) ?? throw $unknown;
        }

        return self::requirePublishedPost(JsonNodeModel::fromValue($answer->json()), 'post_view', 'post');
    }

    private function awaitLanded(SocialAccount $account, LemmyPostAttemptModel $attempt): ?PublishedPostModel
    {
        $deadline = $attempt->sentAt->modify(sprintf('+%d seconds', self::LANDING_WAIT_SECONDS));

        while (true) {
            $landed = $this->ownPosts->findJustPublished($account, $attempt);
            if (null !== $landed) {
                return $landed;
            }
            if ($this->clock->now()->modify(sprintf('+%d seconds', self::LANDING_POLL_SECONDS)) > $deadline) {
                return null;
            }
            $this->clock->sleep(self::LANDING_POLL_SECONDS);
        }
    }

    public function delete(SocialAccount $account, string $postId): PostDeletion
    {
        try {
            return str_starts_with($postId, SocialPostModel::COMMENT_DELETION_PREFIX)
                ? $this->deleteComment($account, $postId)
                : $this->deletePost($account, $postId);
        } catch (SocialPostNotFoundException) {
            return PostDeletion::AlreadyGone;
        }
    }

    private function deleteComment(SocialAccount $account, string $deletionId): PostDeletion
    {
        $commentId = substr($deletionId, strlen(SocialPostModel::COMMENT_DELETION_PREFIX));
        if (!ctype_digit($commentId)) {
            throw new SocialPostRefusedException(self::UNREADABLE_DELETION);
        }
        $this->lemmy->delete($account, '/api/v3/comment/delete', ['comment_id' => (int) $commentId, 'deleted' => true]);

        return PostDeletion::Deleted;
    }

    private function deletePost(SocialAccount $account, string $address): PostDeletion
    {
        $page = LemmyPostUrl::parse($address) ?? throw new SocialPostRefusedException(self::UNREADABLE_DELETION);
        $homePostId = $this->posts->resolveHomePostId($account, LemmyPostModel::fromPage($page));
        $this->lemmy->delete($account, '/api/v3/post/delete', ['post_id' => $homePostId, 'deleted' => true]);

        return PostDeletion::Deleted;
    }

    private function publishComment(
        SocialAccount $account,
        PublicationModel $publication,
        SocialPostModel $target,
    ): PublishedPostModel {
        $draft = $publication->draft;
        self::guardLength($draft->text, LemmyPostLimits::MAX_CHARACTERS, 'A Lemmy comment holds %d characters.');
        $answer = $this->lemmy->post($account, '/api/v3/comment', self::buildCommentPayload($target, $draft));
        $root = JsonNodeModel::fromValue($answer->json());
        $published = self::requirePublishedPost($root, 'comment_view', 'comment');
        if (null === $publication->thread) {
            return $published;
        }

        $comment = new LemmyThread($publication->thread->authorUrl, $this->bodies, $account)
            ->comments([$root->node('comment_view')])[0] ?? null;

        return null === $comment ? $published : $published->withComment($comment);
    }

    /** @return array{name: string, community_id: int, url?: string, body?: string} */
    private static function buildPostPayload(PublicationModel $publication): array
    {
        $text = $publication->draft->text;
        $communityId = $publication->lemmy->communityId
            ?? throw new SocialPostCommunityMissingException('A Lemmy post goes to a community.');
        $title = self::requireValidTitle($publication->lemmy->title);
        self::guardLength($text, LemmyPostLimits::MAX_CHARACTERS, 'A Lemmy post holds %d characters.');

        return ['name' => $title]
            + self::buildUrlField($publication->embed)
            + ('' === trim($text) ? [] : ['body' => $text])
            + ['community_id' => $communityId];
    }

    /** @return array{url?: string} */
    private static function buildUrlField(?PostEmbedModelInterface $embed): array
    {
        return $embed instanceof LinkEmbedModel ? ['url' => $embed->url] : [];
    }

    private static function requireValidTitle(?string $title): string
    {
        $title = trim($title ?? '');
        if (mb_strlen($title) < LemmyPostLimits::MIN_TITLE_CHARACTERS) {
            throw new SocialPostTitleTooShortException(
                sprintf('A Lemmy title needs at least %d characters.', LemmyPostLimits::MIN_TITLE_CHARACTERS),
            );
        }
        self::guardLength(
            $title,
            LemmyPostLimits::MAX_TITLE_CHARACTERS,
            'A Lemmy post title holds %d characters.',
        );

        return $title;
    }

    private static function guardLength(string $text, int $maxCharacters, string $limitMessage): void
    {
        if (mb_strlen($text) > $maxCharacters) {
            throw new SocialPostTooLongException(sprintf($limitMessage, $maxCharacters));
        }
    }

    private static function requirePublishedPost(
        JsonNodeModel $answer,
        string $view,
        string $object,
    ): PublishedPostModel {
        $address = AbsoluteHttpUrl::keepIfHttps(
            $answer->node($view)->node($object)->string('ap_id'),
        ) ?? throw new SocialNetworkUnreachableException(
            sprintf('Lemmy took the %s but named no address for it.', $object),
        );

        return new PublishedPostModel($address, $address);
    }

    /** @return array<string, string|int> */
    private static function buildCommentPayload(SocialPostModel $target, PostDraftModel $draft): array
    {
        $comment = ['content' => $draft->text, 'post_id' => (int) $target->postId];
        if (null !== $target->commentId) {
            $comment['parent_id'] = (int) $target->commentId;
        }

        return $comment;
    }
}
