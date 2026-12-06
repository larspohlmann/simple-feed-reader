<?php

declare(strict_types=1);

namespace App\Tests\Performance\Seed;

/** The entry whose URL an entry links to: itself, or an earlier copy in another feed. */
final readonly class EntryLink
{
    public function __construct(public SeededFeed $feed, public int $ordinal)
    {
    }

    public function url(): string
    {
        return match ($this->feed->network) {
            'bluesky' => \sprintf(
                'https://bsky.app/profile/user%d.bsky.social/post/%d',
                $this->feed->id,
                $this->ordinal,
            ),
            'mastodon' => \sprintf('https://mastodon.example/@user%d/%d', $this->feed->id, $this->ordinal),
            'lemmy' => \sprintf('https://lemmy.example/post/%d', $this->feed->id * 100_000 + $this->ordinal),
            default => \sprintf('https://%s/%d-perf-article', $this->feed->host(), $this->ordinal),
        };
    }
}
