<?php

declare(strict_types=1);

namespace App\Http;

use App\Entity\Feed;
use App\Entity\SocialAccount;
use App\Entity\Subscription;
use App\Enum\InclusionSurface;
use App\Enum\SocialFeedKind;
use App\Enum\SourceFormat;
use App\Repository\SubscriptionDisplayTitle;
use App\Repository\SubscriptionEntryTally;
use App\Service\Foundation\Text\Support\PlainText;
use App\Service\Foundation\Url\Support\FeedWebsite;
use App\Service\Library\Subscription\Model\SubscriptionTalliesModel;
use App\Service\Social\Social\Support\SocialFeedClassifier;

final class SubscriptionJson
{
    /**
     * The sidebar bootstrap returns every subscription in one payload, so a
     * feed that ships a whole About page as its <description> would weigh the
     * whole reader down for a block that shows a few lines.
     */
    private const int DESCRIPTION_MAX = 1000;

    private const string PROFILE_KIND = 'profile';

    private const string SAVED_KIND = 'saved';

    /**
     * @param list<Subscription>  $subscriptions
     * @param list<SocialAccount> $socialAccounts in acting order, with the handle, status and instance each shows
     * @param list<string>        $lemmyHosts
     *
     * @return array<string, mixed>
     */
    public static function list(
        array $subscriptions,
        SubscriptionTalliesModel $tallies,
        array $socialAccounts,
        array $lemmyHosts,
    ): array {
        return [
            'subscriptions' => array_map(
                static fn (Subscription $subscription): array => self::one(
                    $subscription,
                    $tallies->unreadCounts[$subscription->requireId()] ?? 0,
                    $tallies->entryTallies[$subscription->requireId()] ?? null,
                ),
                $subscriptions,
            ),
            ...SubscriptionCountsJson::sidebarTotals($tallies),
            'socialAccounts' => array_map(self::socialAccount(...), $socialAccounts),
            'lemmyHosts' => $lemmyHosts,
        ];
    }

    /**
     * An embedded tag's `position` is this feed's order within that tag, not the tag's sidebar order; the top-level
     * `position` is the feed's order in the untagged "Feeds" list.
     *
     * @return array{
     *   id: int|null, feedId: int|null, title: string, customTitle: string|null, feedUrl: string,
     *   siteUrl: string|null, faviconUrl: string|null, description: string|null, imageUrl: string|null,
     *   status: string, sourceFormat: string, language: string|null, languageEditable: bool,
     *   createdAt: string, lastFetchedAt: string|null,
     *   lastSuccessfulFetchAt: string|null, lastNewContentAt: string|null,
     *   nextFetchAt: string|null,
     *   consecutiveFailures: int, lastErrorMessage: string|null,
     *   position: int,
     *   tags: list<array{
     *     id: int|null, name: string, color: string|null, icon: string|null, position: int, parentId: int|null,
     *     includeInAllItems: bool, includeInForYou: bool, includeInSavedSearches: bool, includeInTrending: bool,
     *     includeInYourStream: bool
     *   }>,
     *   unreadCount: int, entryCount: int, newestEntryId: int|null, includeInAllItems: bool, includeInForYou: bool,
     *   includeInSavedSearches: bool, includeInTrending: bool, includeInYourStream: bool,
     *   social: array{network: string, accountId: int|null, kind: string, query?: string}|null
     * }
     */
    public static function one(
        Subscription $subscription,
        int $unreadCount = 0,
        ?SubscriptionEntryTally $entries = null,
    ): array {
        $feed = $subscription->getFeed();
        $title = SubscriptionDisplayTitle::fromSubscription($subscription);

        $tags = [];
        foreach ($subscription->getSubscriptionTags() as $subscriptionTag) {
            $tags[] = [...TagJson::one($subscriptionTag->getTag()), 'position' => $subscriptionTag->getPosition()];
        }

        return [
            'id' => $subscription->getId(),
            'feedId' => $feed->getId(),
            'title' => $title,
            'customTitle' => $subscription->getCustomTitle(),
            'feedUrl' => $feed->getUrl(),
            'siteUrl' => self::siteUrl($feed),
            'faviconUrl' => $feed->getFaviconUrl(),
            'description' => self::description($feed),
            'imageUrl' => $feed->getImageUrl(),
            'status' => $feed->getStatus()->value,
            // A SourceFormat value: lets the UI mark synthesized feeds and private social feeds.
            'sourceFormat' => $feed->getSourceFormat(),
            'language' => $feed->getLanguage()?->value,
            'languageEditable' => SourceFormat::carriesFeedLanguage($feed->getSourceFormat()),
            'createdAt' => $subscription->getCreatedAt()->format(\DateTimeInterface::ATOM),
            'lastFetchedAt' => $feed->getLastFetchedAt()?->format(\DateTimeInterface::ATOM),
            'lastSuccessfulFetchAt' => $feed->getLastSuccessfulFetchAt()?->format(\DateTimeInterface::ATOM),
            'lastNewContentAt' => $feed->getLastNewEntryAt()?->format(\DateTimeInterface::ATOM),
            'nextFetchAt' => $feed->getNextFetchAt()?->format(\DateTimeInterface::ATOM),
            'consecutiveFailures' => $feed->getConsecutiveFailures(),
            'lastErrorMessage' => $feed->getLastErrorMessage(),
            'position' => $subscription->getPosition(),
            'tags' => $tags,
            'unreadCount' => $unreadCount,
            'entryCount' => $entries->count ?? 0,
            'newestEntryId' => $entries?->newestEntryId,
            'includeInAllItems' => $subscription->isIncludedIn(InclusionSurface::AllItems),
            'includeInForYou' => $subscription->isIncludedIn(InclusionSurface::ForYou),
            'includeInSavedSearches' => $subscription->isIncludedIn(InclusionSurface::SavedSearches),
            'includeInTrending' => $subscription->isIncludedIn(InclusionSurface::Trending),
            'includeInYourStream' => $subscription->isIncludedIn(InclusionSurface::YourStream),
            'social' => self::social($feed),
        ];
    }

    /**
     * A private feed's synthetic URL also names its account and kind; a saved feed is `saved`; any other networked
     * feed is a profile feed, and so is an author feed, which follows one person. A search also names its query.
     *
     * @return array{network: string, accountId: int|null, kind: string, query?: string}|null
     */
    private static function social(Feed $feed): ?array
    {
        $network = $feed->getNetwork();
        if (null === $network) {
            return null;
        }
        if (SourceFormat::isSaved($feed->getSourceFormat())) {
            return ['network' => $network->value, 'accountId' => null, 'kind' => self::SAVED_KIND];
        }
        $address = SocialFeedClassifier::parsePrivateAddress($feed);
        if (null === $address || $address->kind->followsOnePerson()) {
            return ['network' => $network->value, 'accountId' => null, 'kind' => self::PROFILE_KIND];
        }

        $social = ['network' => $network->value, 'accountId' => $address->accountId, 'kind' => $address->kind->value];

        return SocialFeedKind::Search === $address->kind ? [...$social, 'query' => $address->remoteId] : $social;
    }

    /** @return array{id: int, network: string, handle: string, status: string, serviceUrl: string} */
    private static function socialAccount(SocialAccount $account): array
    {
        return [
            'id' => $account->requireId(),
            'network' => $account->getNetwork()->value,
            'handle' => $account->getHandle(),
            'status' => $account->getStatus()->value,
            'serviceUrl' => $account->getServiceUrl(),
        ];
    }

    private static function siteUrl(Feed $feed): ?string
    {
        return FeedWebsite::resolveWebsite($feed->getUrl(), $feed->getSiteUrl());
    }

    /**
     * Plain text, so the SPA never makes a sanitiser decision. A reduction with no letter or digit is dropped (a feed
     * describing itself as ">"); doing it here, not at ingest, also covers rows already stored.
     */
    private static function description(Feed $feed): ?string
    {
        $text = PlainText::fromHtmlBlocks($feed->getDescription());
        if ($text === null || preg_match('/[\p{L}\p{N}]/u', $text) !== 1) {
            return null;
        }

        return mb_substr($text, 0, self::DESCRIPTION_MAX);
    }
}
