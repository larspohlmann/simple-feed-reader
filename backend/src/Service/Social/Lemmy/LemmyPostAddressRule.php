<?php

declare(strict_types=1);

namespace App\Service\Social\Lemmy;

use App\Entity\Entry;
use App\Entity\SocialAccount;
use App\Enum\SocialNetwork;
use App\Service\Content\Comments\Support\LemmyPostAddress;
use App\Service\Foundation\Url\Support\AbsoluteHttpUrl;
use App\Service\Foundation\Url\Support\LemmyPostUrl;
use App\Service\Social\Lemmy\Support\LemmyProfileUrl;
use App\Service\Social\Social\Exception\SocialPostRefusedException;
use App\Service\Social\Social\Model\SocialPostAddressModel;
use App\Service\Social\Social\PostAddressRule\PostAddressRuleInterface;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

#[AsTaggedItem(index: SocialNetwork::Lemmy->value)]
final readonly class LemmyPostAddressRule implements PostAddressRuleInterface
{
    private const string NOT_A_POST_PAGE = 'The post is no Lemmy post page.';
    private const string NO_THREAD_REPLIES = 'A Lemmy post has no thread replies to delete.';

    public function findPost(Entry $entry): ?SocialPostAddressModel
    {
        return null;
    }

    public function findDiscussionPost(Entry $entry): ?SocialPostAddressModel
    {
        $post = LemmyPostAddress::findPost($entry);

        return SocialPostAddressModel::fromNullable(SocialNetwork::Lemmy, $post?->pageUrl());
    }

    public function parseReply(string $address): ?SocialPostAddressModel
    {
        $comment = null === LemmyPostUrl::parse($address) ? AbsoluteHttpUrl::keepIfHttps($address) : null;

        return SocialPostAddressModel::fromNullable(SocialNetwork::Lemmy, $comment);
    }

    public function parsePostUrl(string $url): ?SocialPostAddressModel
    {
        return null;
    }

    public function findAuthorIdentity(Entry $entry, SocialPostAddressModel $post): ?string
    {
        $profileUrl = $entry->getAuthor()->getProfileUrl();
        $handle = null === $profileUrl ? null : LemmyProfileUrl::parseHandle($profileUrl);

        return null === $handle ? null : $handle->full;
    }

    public function requireOwnPostId(SocialPostAddressModel $post, SocialAccount $account): string
    {
        return null === LemmyPostUrl::parse($post->address)
            ? throw new SocialPostRefusedException(self::NOT_A_POST_PAGE)
            : $post->address;
    }

    public function requireOwnReplyId(string $url, SocialAccount $account): string
    {
        throw new SocialPostRefusedException(self::NO_THREAD_REPLIES);
    }

    public function requireOwnReplyGuids(string $url, SocialAccount $account): array
    {
        throw new SocialPostRefusedException(self::NO_THREAD_REPLIES);
    }
}
