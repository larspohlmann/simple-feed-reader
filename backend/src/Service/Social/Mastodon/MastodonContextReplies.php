<?php

declare(strict_types=1);

namespace App\Service\Social\Mastodon;

use App\Service\Content\Comments\CommentBodyRenderer;
use App\Service\Content\Comments\Exception\CommentsUnavailableException;
use App\Service\Content\Comments\Model\CommentAuthorModel;
use App\Service\Content\Comments\Model\CommentBodyModel;
use App\Service\Content\Comments\Model\CommentEmbedsModel;
use App\Service\Content\Comments\Model\EntryCommentModel;
use App\Service\Foundation\Json\Model\JsonNodeModel;
use App\Service\Foundation\Text\Support\HtmlEscape;
use App\Service\Ingestion\Parser\Support\DateParser;
use App\Service\Social\Mastodon\Pass\MastodonReplyThread;
use App\Service\Social\Mastodon\Support\MastodonAttachments;
use App\Service\Social\Mastodon\Support\MastodonAuthor;
use App\Service\Social\Mastodon\Support\MastodonCard;
use App\Service\Social\Mastodon\Support\MastodonCommentPost;
use App\Service\Social\Mastodon\Support\MastodonPostCounts;
use App\Service\Social\Mastodon\Support\MastodonQuotedStatus;
use App\Service\Social\Mastodon\Support\MastodonStatusAddress;
use App\Service\Social\Mastodon\Support\MastodonStatusUrl;
use App\Service\Social\Social\Pass\ReplyNode;

final readonly class MastodonContextReplies
{
    public function __construct(private CommentBodyRenderer $bodies)
    {
    }

    public static function buildEnvelope(string $postId, string $context): string
    {
        return sprintf(
            '{"postId":%s,"context":%s}',
            json_encode($postId, \JSON_THROW_ON_ERROR),
            json_validate($context) ? $context : 'null',
        );
    }

    /** The web address of the nearest ancestor in an envelope; null when the post answers none. */
    public function parseParent(string $answer): ?string
    {
        $ancestors = JsonNodeModel::fromValue(json_decode($answer, true))->node('context')->nodes('ancestors');
        $parent = end($ancestors);

        return false === $parent ? null : MastodonStatusUrl::resolveUrl($parent);
    }

    /**
     * @return list<ReplyNode>
     *
     * @throws CommentsUnavailableException when the answer holds no post id or no descendants list
     */
    public function parseReplies(string $postAddress, string $answer): array
    {
        $envelope = JsonNodeModel::fromValue(json_decode($answer, true));
        $postId = $envelope->string('postId')
            ?? throw new CommentsUnavailableException('The Mastodon answer names no post.');
        $descendants = $envelope->node('context')->listAt('descendants')
            ?? throw new CommentsUnavailableException('The Mastodon instance answered without the replies.');
        $thread = new MastodonReplyThread(
            $postId,
            MastodonStatusAddress::parseAddress($postAddress)?->authorPrefix,
            $descendants,
        );

        return $this->buildNodes($thread->topLevel(), $thread);
    }

    /**
     * @param list<JsonNodeModel> $statuses
     *
     * @return list<ReplyNode>
     */
    private function buildNodes(array $statuses, MastodonReplyThread $thread): array
    {
        return array_map(
            function (JsonNodeModel $status) use ($thread): ReplyNode {
                $byPostAuthor = $thread->isByPostAuthor($status->node('account'));

                return new ReplyNode(
                    self::parsePublishedAt($status),
                    fn (?\DateTimeImmutable $publishedAt): EntryCommentModel
                        => $this->buildComment($status, $publishedAt, $byPostAuthor),
                    $this->buildNodes($thread->answersTo($status), $thread),
                    url: MastodonStatusUrl::resolveUrl($status),
                    byEntryAuthor: $byPostAuthor,
                    counts: MastodonPostCounts::parseStatus($status),
                );
            },
            $statuses,
        );
    }

    private function buildComment(
        JsonNodeModel $status,
        ?\DateTimeImmutable $publishedAt,
        bool $byPostAuthor,
    ): EntryCommentModel {
        $account = $status->node('account');

        return new EntryCommentModel(
            self::buildAuthor($account),
            MastodonStatusUrl::resolveUrl($status),
            $publishedAt,
            $this->buildHtml($status),
            $byPostAuthor,
            self::buildEmbeds($status),
            post: MastodonCommentPost::parseStatus($status),
        );
    }

    public function buildSelfReply(JsonNodeModel $status): EntryCommentModel
    {
        return $this->buildComment($status, self::parsePublishedAt($status), true);
    }

    public function buildPublishedReply(JsonNodeModel $status, ?string $entryPostAddress): EntryCommentModel
    {
        $entryAuthor = null === $entryPostAddress
            ? null
            : MastodonStatusAddress::parseAddress($entryPostAddress)?->authorPrefix;

        return $this->buildComment(
            $status,
            self::parsePublishedAt($status),
            MastodonAuthor::isPostAuthor($status->node('account'), $entryAuthor),
        );
    }

    private static function parsePublishedAt(JsonNodeModel $status): ?\DateTimeImmutable
    {
        return DateParser::parse($status->string('created_at'));
    }

    private static function buildAuthor(JsonNodeModel $account): CommentAuthorModel
    {
        return new CommentAuthorModel(
            MastodonAuthor::name($account),
            MastodonAuthor::mention($account),
            MastodonAuthor::profile($account),
            MastodonAuthor::avatar($account),
        );
    }

    private function buildHtml(JsonNodeModel $status): string
    {
        $content = $status->string('content') ?? '';
        $warning = $status->string('spoiler_text');
        $folded = $warning === null
            ? $content
            : sprintf('<details><summary>CW: %s</summary>%s</details>', HtmlEscape::text($warning), $content);

        return $this->bodies->buildHtml(CommentBodyModel::fromHtml($folded)) ?? '';
    }

    private static function buildEmbeds(JsonNodeModel $status): CommentEmbedsModel
    {
        return new CommentEmbedsModel(
            MastodonAttachments::assembleEntryMedia($status),
            MastodonCard::fromNode($status->node('card')),
            MastodonQuotedStatus::fromQuote($status->node('quote')),
        );
    }
}
