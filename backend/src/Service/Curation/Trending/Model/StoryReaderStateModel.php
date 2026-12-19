<?php

declare(strict_types=1);

namespace App\Service\Curation\Trending\Model;

/** Where one reader stands with a Trending story: whether they opened any of it, and whether they follow it. */
final readonly class StoryReaderStateModel
{
    public function __construct(public bool $viewed, public bool $followed)
    {
    }
}
