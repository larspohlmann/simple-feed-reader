<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Entity\SocialAccount;
use App\Enum\SocialNetwork;
use App\Service\Content\Comments\Model\CommentAuthorModel;
use App\Service\Content\Comments\Model\CommentsAnswerModel;
use App\Service\Content\Comments\Model\EntryCommentModel;
use App\Service\Foundation\Json\Model\JsonNodeModel;
use App\Service\Social\Social\Pass\ReplyNode;
use App\Service\Social\Social\ReplyThreadSource\ReplyThreadSourceInterface;

/** A Mastodon reply thread source that answers or fails as told, per direction; it records each ask. */
final class FakeReplyThreadSource implements ReplyThreadSourceInterface
{
    /** @var list<string> */
    public array $calls = [];

    private CommentsAnswerModel $accountAnswer;

    private CommentsAnswerModel $publicAnswer;

    private ?\Throwable $accountFailure = null;

    private ?\Throwable $publicFailure = null;

    /** @var list<ReplyNode> */
    private array $replies = [];

    /** @var array<string, list<ReplyNode>> */
    private array $repliesByAddress = [];

    private int $publicThrottleSeconds = 0;

    private ?\Throwable $repliesFailure = null;

    private ?string $parent = null;

    /** @var \Closure(): void */
    private \Closure $duringPublicAsk;

    public function __construct()
    {
        $this->accountAnswer = CommentsAnswerModel::settled('account thread');
        $this->publicAnswer = CommentsAnswerModel::settled('public thread');
        $this->duringPublicAsk = static function (): void {
        };
    }

    public static function network(): string
    {
        return SocialNetwork::Mastodon->value;
    }

    public function answersAsAccount(CommentsAnswerModel $answer): void
    {
        $this->accountAnswer = $answer;
    }

    public function answersInPublic(CommentsAnswerModel $answer): void
    {
        $this->publicAnswer = $answer;
    }

    public function failAsAccountWith(\Throwable $failure): void
    {
        $this->accountFailure = $failure;
    }

    public function failInPublicWith(\Throwable $failure): void
    {
        $this->publicFailure = $failure;
    }

    public function throttlePublicThreadFor(int $seconds): void
    {
        $this->publicThrottleSeconds = $seconds;
    }

    public function failRepliesWith(\Throwable $failure): void
    {
        $this->repliesFailure = $failure;
    }

    /** @param \Closure(): void $sideEffect what else happens while a public thread is asked for, say time passing */
    public function duringEachPublicAsk(\Closure $sideEffect): void
    {
        $this->duringPublicAsk = $sideEffect;
    }

    /** @param list<ReplyNode> $replies */
    public function readsReplies(array $replies): void
    {
        $this->replies = $replies;
    }

    /** @param list<ReplyNode> $replies what the thread of this one post reads, over the replies every other reads */
    public function readsRepliesOf(string $address, array $replies): void
    {
        $this->repliesByAddress[$address] = $replies;
    }

    public function readsParent(string $parent): void
    {
        $this->parent = $parent;
    }

    public function asAccount(SocialAccount $account, string $address): CommentsAnswerModel
    {
        $this->calls[] = 'asAccount ' . $account->getHandle() . ' ' . $address;
        if (null !== $this->accountFailure) {
            throw $this->accountFailure;
        }

        return $this->accountAnswer;
    }

    public function inPublic(string $address): CommentsAnswerModel
    {
        $this->calls[] = 'inPublic ' . $address;
        ($this->duringPublicAsk)();
        if (null !== $this->publicFailure) {
            throw $this->publicFailure;
        }

        return $this->publicAnswer;
    }

    public function publicThreadThrottledForSeconds(): int
    {
        return $this->publicThrottleSeconds;
    }

    public function parseReplies(string $address, string $answer): array
    {
        $this->calls[] = 'parseReplies ' . $address . ' ' . $answer;
        if (null !== $this->repliesFailure) {
            throw $this->repliesFailure;
        }

        return $this->repliesByAddress[$address] ?? $this->replies;
    }

    public function parseParent(string $answer): ?string
    {
        return $this->parent;
    }

    public function buildSelfReply(JsonNodeModel $post): EntryCommentModel
    {
        return new EntryCommentModel(
            new CommentAuthorModel('Fake'),
            $post->string('uri'),
            null,
            '<p>' . $post->string('uri') . '</p>',
            true,
        );
    }
}
