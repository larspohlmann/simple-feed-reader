<?php

declare(strict_types=1);

namespace App\Http;

use App\Service\Social\Publishing\Model\PublishedPostModel;

final readonly class PublishedReplyJson
{
    public function __construct(private CommentsJson $commentsJson)
    {
    }

    /** @return array{address: string, url: string|null, comment: array<string, mixed>|null} */
    public function from(PublishedPostModel $reply): array
    {
        return PublishedPostJson::from($reply) + [
            'comment' => null === $reply->comment ? null : $this->commentsJson->comment($reply->comment),
        ];
    }
}
