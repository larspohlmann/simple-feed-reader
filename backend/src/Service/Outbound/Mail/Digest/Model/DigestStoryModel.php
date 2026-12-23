<?php

declare(strict_types=1);

namespace App\Service\Outbound\Mail\Digest\Model;

final readonly class DigestStoryModel
{
    public function __construct(
        public int $storyId,
        public string $headline,
    ) {
    }
}
