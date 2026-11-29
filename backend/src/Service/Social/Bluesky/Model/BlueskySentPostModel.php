<?php

declare(strict_types=1);

namespace App\Service\Social\Bluesky\Model;

use App\Entity\SocialAccount;

/** The record carries the createdAt the PDS stored. */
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
