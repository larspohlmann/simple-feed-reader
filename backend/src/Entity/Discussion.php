<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\CommentsLoad;

final readonly class Discussion
{
    private function __construct(
        public ?string $url,
        public ?string $commentsFeedUrl,
        public ?CommentsLoad $commentsLoad,
        public ?string $homeUrl = null,
        public ?string $replyParent = null,
    ) {
    }

    public static function none(): self
    {
        return new self(null, null, null);
    }

    public static function withCommentsFeed(?string $pageUrl, string $commentsFeedUrl, CommentsLoad $load): self
    {
        return new self($pageUrl, $commentsFeedUrl, $load);
    }

    public static function fromPageAndFeed(?string $pageUrl, ?string $commentsFeedUrl, CommentsLoad $load): self
    {
        $keepsLoad = $commentsFeedUrl !== null || ($pageUrl !== null && $load !== CommentsLoad::Manual);

        return new self($pageUrl, $commentsFeedUrl, $keepsLoad ? $load : null);
    }

    public static function platformThread(string $pageUrl): self
    {
        return new self($pageUrl, null, CommentsLoad::Auto);
    }

    #[\NoDiscard]
    public function withHomeUrl(?string $homeUrl): self
    {
        return clone($this, ['homeUrl' => $homeUrl]);
    }

    /** The web address of the post this one answers, or the answering server's own id for it when unresolved. */
    #[\NoDiscard]
    public function withReplyParent(?string $replyParent): self
    {
        return clone($this, ['replyParent' => $replyParent]);
    }
}
