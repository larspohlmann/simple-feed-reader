<?php

declare(strict_types=1);

namespace App\Service\Outbound\Mail\Digest\DigestFollowedStories;

use App\Service\Outbound\Mail\Digest\Model\DigestStoryModel;

interface DigestFollowedStoriesInterface
{
    /** @return list<DigestStoryModel> newest joined first */
    public function findIncludedInDigestForUser(int $userId): array;
}
