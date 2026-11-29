<?php

declare(strict_types=1);

namespace App\Service\Social\Bluesky\Model;

use App\Entity\SocialAccount;

/** A post the account's PDS took: its AT URI and the record as sent, createdAt included. */
final readonly class BlueskySentPostModel
{
    /**
     * @noinspection AutowireWrongClass Built with new, never autowired
     *
     * @param array<string, mixed> $record
     */
    public function __construct(public SocialAccount $account, public string $uri, public array $record)
    {
    }
}
