<?php

declare(strict_types=1);

namespace App\Service\Content\LinkCard\Support;

use App\Entity\LinkCardContent;
use App\Service\Foundation\Url\Support\AbsoluteHttpUrl;

final class ActivityPubLink
{
    private const string LINK_TYPE = 'Link';

    /** @param array<mixed> $object */
    public static function parseLinkedUrl(array $object): ?string
    {
        foreach (self::collectAttachments($object['attachment'] ?? null) as $attachment) {
            $url = self::parseLinkHref($attachment);
            if ($url !== null) {
                return $url;
            }
        }

        return null;
    }

    /** @return list<mixed> */
    private static function collectAttachments(mixed $attachment): array
    {
        if (!\is_array($attachment)) {
            return [];
        }

        return array_is_list($attachment) ? $attachment : [$attachment];
    }

    private static function parseLinkHref(mixed $attachment): ?string
    {
        if (!\is_array($attachment) || ($attachment['type'] ?? null) !== self::LINK_TYPE) {
            return null;
        }
        $href = $attachment['href'] ?? null;

        return \is_string($href) ? AbsoluteHttpUrl::keepIfAbsoluteWithin($href, LinkCardContent::URL_MAX) : null;
    }

    private function __construct()
    {
    }
}
