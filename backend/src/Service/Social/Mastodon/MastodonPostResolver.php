<?php

declare(strict_types=1);

namespace App\Service\Social\Mastodon;

use App\Entity\SocialAccount;
use App\Enum\SocialNetwork;
use App\Service\Foundation\Json\Model\JsonNodeModel;
use App\Service\Foundation\Text\Support\PlainText;
use App\Service\Foundation\Url\Support\UrlOrigin;
use App\Service\Social\Mastodon\MastodonAccountApi;
use App\Service\Social\Mastodon\Support\MastodonAuthor;
use App\Service\Social\Mastodon\Support\MastodonCard;
use App\Service\Social\Mastodon\Support\MastodonPostCounts;
use App\Service\Social\Mastodon\Support\MastodonQuoting;
use App\Service\Social\Mastodon\Support\MastodonVisibility;
use App\Service\Social\Social\Exception\SocialNetworkUnreachableException;
use App\Service\Social\Social\Exception\SocialPostNotFoundException;
use App\Service\Social\Social\Model\PostContextModel;
use App\Service\Social\Social\Model\PostPreviewModel;
use App\Service\Social\Social\Model\SocialPostModel;
use App\Service\Social\Social\PostResolver\PostResolverInterface;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/** Asks the account's own instance for the post, so a post from any server gets the id that instance acts on. */
#[AsTaggedItem(index: SocialNetwork::Mastodon->value)]
final readonly class MastodonPostResolver implements PostResolverInterface
{
    private const string SEARCH = '/api/v2/search?q=%s&resolve=true&type=statuses&limit=1';
    private const string STATUS_ID = '/^[A-Za-z0-9]{1,64}$/D';
    private const string ACCT = '/^[A-Za-z0-9_.-]+(?:@[A-Za-z0-9.-]+)?$/D';

    public function __construct(private MastodonAccountApi $mastodon)
    {
    }

    public function resolve(SocialAccount $account, string $address): SocialPostModel
    {
        $search = sprintf(self::SEARCH, rawurlencode($address));
        $status = JsonNodeModel::fromValue($this->mastodon->askAboutPost($account, $search)->json())->first('statuses');
        $statusId = $status->string('id')
            ?? throw new SocialPostNotFoundException('The post is no longer on Mastodon.');
        if (1 !== preg_match(self::STATUS_ID, $statusId)) {
            throw new SocialNetworkUnreachableException('The Mastodon instance named a status id it cannot mean.');
        }

        $post = SocialPostModel::onMastodon($account, $statusId)->withCounts(MastodonPostCounts::parseStatus($status));

        $homeUrl = self::buildHomeUrl($account, $status, $statusId);

        return self::withViewer($post, $status, $statusId)->withPostContext(self::buildPostContext($status, $homeUrl));
    }

    private static function buildHomeUrl(SocialAccount $account, JsonNodeModel $status, string $statusId): ?string
    {
        $acct = $status->node('account')->string('acct');
        $instance = UrlOrigin::canonical($account->getServiceUrl());
        if (null === $acct || null === $instance || 1 !== preg_match(self::ACCT, $acct)) {
            return null;
        }

        return sprintf('%s/@%s/%s', $instance, $acct, $statusId);
    }

    private static function buildPostContext(JsonNodeModel $status, ?string $homeUrl): PostContextModel
    {
        return new PostContextModel(
            authorIdentity: MastodonAuthor::identity($status->node('account')),
            visibility: $status->string('visibility'),
            canQuote: MastodonQuoting::allows($status),
            preview: self::buildPreview($status),
            homeUrl: $homeUrl,
        );
    }

    private static function buildPreview(JsonNodeModel $status): PostPreviewModel
    {
        $author = $status->node('account');
        return new PostPreviewModel(
            MastodonAuthor::name($author),
            MastodonAuthor::mention($author),
            PlainText::fromHtmlBlocks($status->string('content')) ?? '',
            MastodonCard::fromNode($status->node('card')),
        );
    }

    private static function withViewer(SocialPostModel $post, JsonNodeModel $status, string $statusId): SocialPostModel
    {
        $liked = $status->isTrue('favourited') ? $post->alreadyLikedAs($statusId) : $post;
        $reposted = $status->isTrue('reblogged') ? $liked->alreadyRepostedAs($statusId) : $liked;

        return MastodonVisibility::allowsReblog($status) ? $reposted : $reposted->notRepostable();
    }
}
