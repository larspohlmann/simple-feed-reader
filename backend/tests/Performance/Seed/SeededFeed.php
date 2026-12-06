<?php

declare(strict_types=1);

namespace App\Tests\Performance\Seed;

use App\Enum\SourceFormat;

final readonly class SeededFeed
{
    public function __construct(
        public int $id,
        public ?string $network,
        public string $sourceFormat,
        public ?string $platform = null,
    ) {
    }

    public function isOnNetwork(): bool
    {
        return $this->network !== null;
    }

    /** A home or list timeline read through an account, not one person's or one site's feed. */
    public function isTimeline(): bool
    {
        return SourceFormat::isSocial($this->sourceFormat);
    }

    public function host(): string
    {
        return match ($this->network) {
            'bluesky' => 'bsky.app',
            'mastodon' => 'mastodon.example',
            'lemmy' => 'lemmy.example',
            default => \sprintf('site%d.example', $this->id),
        };
    }
}
