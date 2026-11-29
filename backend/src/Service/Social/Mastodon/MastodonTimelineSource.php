<?php

declare(strict_types=1);

namespace App\Service\Social\Mastodon;

use App\Entity\SocialAccount;
use App\Entity\SocialFeed;
use App\Enum\SocialFeedKind;
use App\Enum\SocialNetwork;
use App\Service\Foundation\Json\Model\JsonNodeModel;
use App\Service\Outbound\Fetch\Model\ApiResponseModel;
use App\Service\Outbound\Fetch\Model\FetchOutcomeModel;
use App\Service\Social\Mastodon\Support\MastodonFeedIds;
use App\Service\Social\Mastodon\Support\MastodonTimelinePage;
use App\Service\Social\Social\Exception\SocialNetworkUnreachableException;
use App\Service\Social\Social\Model\TimelinePageModel;
use App\Service\Social\Social\TimelineSource\TimelineSourceInterface;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

#[AsTaggedItem(index: SocialNetwork::Mastodon->value)]
final readonly class MastodonTimelineSource implements TimelineSourceInterface
{
    private const int PAGE_SIZE = 40;

    public function __construct(
        private MastodonAccountApi $mastodon,
        private MastodonSearchSource $search,
        private MastodonReplyParents $replyParents,
    ) {
    }

    public function requests(SocialFeed $socialFeed): array
    {
        $account = $socialFeed->getSocialAccount();

        if (SocialFeedKind::Search === $socialFeed->getKind()) {
            return $this->search->buildRequests($account, $socialFeed->getRemoteId(), $socialFeed->getNewestSeenId());
        }

        return [$this->mastodon->authorizedGet($account, self::buildPath($socialFeed))];
    }

    public function accepted(SocialFeed $socialFeed, FetchOutcomeModel $outcome): ApiResponseModel
    {
        return MastodonApiClient::accepted(MastodonApiClient::requireAnswer($outcome));
    }

    public function buildPage(SocialFeed $socialFeed, array $accepted): TimelinePageModel
    {
        if (SocialFeedKind::Search === $socialFeed->getKind()) {
            return $this->search->buildPage($accepted, $socialFeed->getRemoteId());
        }

        $answer = $accepted[0] ?? throw new \LogicException('A Mastodon timeline is read with one request.');

        $account = $socialFeed->getSocialAccount();

        return $this->replyParents->resolve($account, self::pageFrom($answer, $account->getIdentity()));
    }

    public function dropSession(SocialAccount $account): void
    {
    }

    private static function pageFrom(ApiResponseModel $accepted, string $accountIdentity): TimelinePageModel
    {
        $statuses = JsonNodeModel::parseNodes(json_decode($accepted->body, true))
            ?? throw new SocialNetworkUnreachableException('The Mastodon instance answered without a timeline.');

        return MastodonTimelinePage::fromTimelineStatuses($statuses, $accountIdentity);
    }

    private static function listId(SocialFeed $socialFeed): string
    {
        $listId = $socialFeed->getRemoteId();

        return MastodonFeedIds::isListId($listId)
            ? $listId
            : throw new SocialNetworkUnreachableException('The Mastodon list id is not a number.');
    }

    private static function tagName(SocialFeed $socialFeed): string
    {
        $tagName = $socialFeed->getRemoteId();

        return MastodonFeedIds::isTagName($tagName)
            ? $tagName
            : throw new SocialNetworkUnreachableException('The Mastodon tag name is not a hashtag.');
    }

    private static function buildPath(SocialFeed $socialFeed): string
    {
        return match ($socialFeed->getKind()) {
            SocialFeedKind::Home => self::timelinePath($socialFeed, 'home'),
            SocialFeedKind::UserList => self::timelinePath($socialFeed, 'list/' . self::listId($socialFeed)),
            SocialFeedKind::Tag => self::timelinePath($socialFeed, 'tag/' . rawurlencode(self::tagName($socialFeed))),
            SocialFeedKind::Trending => '/api/v1/trends/statuses?limit=' . self::PAGE_SIZE,
            SocialFeedKind::Search,
            SocialFeedKind::Author,
            SocialFeedKind::CustomFeed,
            SocialFeedKind::Local,
            SocialFeedKind::All => throw new SocialNetworkUnreachableException('Mastodon has no such timeline.'),
        };
    }

    private static function timelinePath(SocialFeed $socialFeed, string $timeline): string
    {
        $newestSeen = $socialFeed->getNewestSeenId();

        return '/api/v1/timelines/' . $timeline . '?limit=' . self::PAGE_SIZE
            . (null === $newestSeen ? '' : '&min_id=' . rawurlencode($newestSeen));
    }
}
