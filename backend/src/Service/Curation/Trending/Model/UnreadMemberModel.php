<?php

declare(strict_types=1);

namespace App\Service\Curation\Trending\Model;

final readonly class UnreadMemberModel
{
    public function __construct(public int $entryId, public \DateTimeImmutable $joinedAt)
    {
    }
}
