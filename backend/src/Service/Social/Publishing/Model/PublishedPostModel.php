<?php

declare(strict_types=1);

namespace App\Service\Social\Publishing\Model;

use App\Service\Content\Comments\Model\EntryCommentModel;

/** A post the network took: its address, where a browser shows it, and for a reply the comment the network shows. */
final readonly class PublishedPostModel
{
    /** @noinspection AutowireWrongClass Built with new, never autowired */
    public function __construct(public string $address, public ?string $url, public ?EntryCommentModel $comment = null)
    {
    }

    #[\NoDiscard]
    public function withComment(EntryCommentModel $comment): self
    {
        return clone($this, ['comment' => $comment]);
    }
}
