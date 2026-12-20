<?php

declare(strict_types=1);

namespace App\Service\Social\Bluesky\Support;

/** The blob a Bluesky answer hands back for an upload, which a post then embeds. */
final class BlueskyBlob
{
    private function __construct()
    {
    }

    /** @return array<string, mixed>|null null when the value is no blob */
    public static function parse(mixed $value): ?array
    {
        return \is_array($value) ? array_filter($value, \is_string(...), ARRAY_FILTER_USE_KEY) : null;
    }
}
