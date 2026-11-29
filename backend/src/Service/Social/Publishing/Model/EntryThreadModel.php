<?php

declare(strict_types=1);

namespace App\Service\Social\Publishing\Model;

/** The entry a reply joins: its post address (Mastodon, Bluesky) and its author's profile URL (Lemmy). */
final readonly class EntryThreadModel
{
    /** @noinspection AutowireWrongClass Built with new, never autowired */
    public function __construct(public ?string $postAddress, public ?string $authorUrl)
    {
    }
}
