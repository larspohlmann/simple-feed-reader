<?php

declare(strict_types=1);

namespace App\Service\Curation\Trending\Model;

/** An untitled story is retried once last tried at or before retryBefore; a titled one waits for retitleBefore. */
final readonly class StoryTitleCutoffsModel
{
    public \DateTimeImmutable $retryBefore;

    public \DateTimeImmutable $retitleBefore;

    public function __construct(
        \DateTimeImmutable $now,
        public \DateInterval $retryAfter,
        public \DateInterval $retitleAfter,
    ) {
        $this->retryBefore = $now->sub($retryAfter);
        $this->retitleBefore = $now->sub($retitleAfter);
    }
}
