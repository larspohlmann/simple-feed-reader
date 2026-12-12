<?php

declare(strict_types=1);

namespace App\Service\Content\LinkCard\Support;

use App\Entity\LinkCardContent;
use App\Service\Foundation\Json\Model\JsonNodeModel;
use App\Service\Foundation\Url\Support\AbsoluteHttpUrl;

final class ActivityPubLink
{
    private const string LINK_TYPE = 'Link';

    /** @param array<mixed> $object */
    public static function parseLinkedUrl(array $object): ?string
    {
        $post = JsonNodeModel::fromValue($object);

        foreach ($post->nodes('attachment') ?: [$post->node('attachment')] as $attachment) {
            if ($attachment->string('type') !== self::LINK_TYPE) {
                continue;
            }
            $url = AbsoluteHttpUrl::keepIfAbsoluteWithin($attachment->string('href'), LinkCardContent::URL_MAX);
            if ($url !== null) {
                return $url;
            }
        }

        return null;
    }

    private function __construct()
    {
    }
}
