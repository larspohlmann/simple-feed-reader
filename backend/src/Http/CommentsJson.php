<?php

declare(strict_types=1);

namespace App\Http;

use App\Entity\EntryMedia;
use App\Service\Content\Comments\Model\CommentPostModel;
use App\Service\Content\Comments\Model\CommentsResultModel;
use App\Service\Content\Comments\Model\CommentsStatus;
use App\Service\Content\Comments\Model\CommentVoteModel;
use App\Service\Content\Comments\Model\EntryCommentModel;
use App\Service\Foundation\Sanitize\ServedHtmlSanitizer;

final readonly class CommentsJson
{
    public function __construct(
        private LinkCardJson $linkCardJson,
        private QuotedPostJson $quotedPostJson,
        private ServedHtmlSanitizer $servedHtmlSanitizer,
    ) {
    }

    /** @return array<string, mixed> */
    public function one(CommentsResultModel $result): array
    {
        return ['status' => $result->status->value] + match ($result->status) {
            CommentsStatus::Ok => [
                'comments' => array_map($this->comment(...), $result->comments),
                'omitted' => $result->omitted,
                'fetchedAt' => $result->fetchedAt?->format(\DateTimeInterface::ATOM),
            ],
            CommentsStatus::Throttled => ['retryAfter' => $result->retryAfter],
            CommentsStatus::Failed => [],
        };
    }

    /** @return array<string, mixed> */
    public function comment(EntryCommentModel $comment): array
    {
        return [
            'author' => $comment->author->name,
            'authorHandle' => $comment->author->handle,
            'authorUrl' => $comment->author->profileUrl,
            'authorAvatarUrl' => $comment->author->avatarUrl,
            'url' => $comment->url,
            'publishedAt' => $comment->publishedAt?->format(\DateTimeInterface::ATOM),
            'html' => $this->servedHtmlSanitizer->sanitize($comment->html),
            'byEntryAuthor' => $comment->byEntryAuthor,
            'depth' => $comment->depth,
            'media' => EntryMedia::toJsonList($comment->embeds->media),
            'linkCard' => $this->linkCardJson->fromOptional($comment->embeds->linkCard),
            'quote' => $this->quotedPostJson->fromOptional($comment->embeds->quote),
            'score' => $comment->score,
            'vote' => null === $comment->vote ? null : self::vote($comment->vote),
            'post' => null === $comment->post ? null : self::post($comment->post),
        ];
    }

    /**
     * @return array{
     *     address: string,
     *     counts: array{likes: int, reposts: int, replies: int, quotes: int|null},
     *     isLiked: bool,
     *     isReposted: bool,
     *     canRepost: bool,
     *     canReply: bool,
     *     canQuote: bool,
     *     isOwn: bool,
     * }
     */
    private static function post(CommentPostModel $post): array
    {
        return [
            'address' => $post->address,
            'counts' => SocialCountsJson::fromReply($post->counts),
            'isLiked' => $post->viewer->isLiked,
            'isReposted' => $post->viewer->isReposted,
            'canRepost' => $post->viewer->canRepost,
            'canReply' => $post->viewer->canReply,
            'canQuote' => $post->viewer->canQuote,
            'isOwn' => $post->viewer->isOwn,
        ];
    }

    /** @return array{address: string, myVote: int, canReply: bool, isOwn: bool} */
    private static function vote(CommentVoteModel $vote): array
    {
        return [
            'address' => $vote->address,
            'myVote' => $vote->myVote->value,
            'canReply' => $vote->canReply,
            'isOwn' => $vote->isOwn,
        ];
    }
}
