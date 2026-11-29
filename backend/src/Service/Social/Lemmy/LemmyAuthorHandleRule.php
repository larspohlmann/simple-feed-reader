<?php

declare(strict_types=1);

namespace App\Service\Social\Lemmy;

use App\Enum\SocialNetwork;
use App\Service\Social\AuthorHandle\AuthorHandleRule\AuthorHandleRuleInterface;
use App\Service\Social\AuthorHandle\Model\AuthorHandleModel;
use App\Service\Social\Lemmy\Support\LemmyProfileUrl;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

#[AsTaggedItem(index: SocialNetwork::Lemmy->value)]
final readonly class LemmyAuthorHandleRule implements AuthorHandleRuleInterface
{
    public function parseHandle(string $authorUrl): ?AuthorHandleModel
    {
        $handle = LemmyProfileUrl::parseHandle($authorUrl);

        return null === $handle
            ? null
            : new AuthorHandleModel(mb_strtolower($handle->full), mb_strtolower($handle->name));
    }
}
