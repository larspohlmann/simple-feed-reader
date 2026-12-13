<?php

declare(strict_types=1);

namespace App\Service\Library\EntryList;

use App\Entity\Entry;
use App\Entity\SocialAccount;
use App\Enum\CanonicalItemKind;
use App\Enum\SocialNetwork;
use App\Enum\VoteScore;
use App\Repository\DiscussionVoteRepository;
use App\Repository\EntryListRowLemmy;
use App\Repository\EntryListRowSocial;
use App\Repository\LemmyPostRepository;
use App\Repository\SocialAccountRepository;
use App\Repository\SocialLikeRepository;
use App\Service\Library\EntryList\Model\ConnectedAccountStatesModel;
use App\Service\Library\EntryList\Pass\LemmyPageFacts;
use App\Service\Social\Social\Model\SocialPostAddressModel;
use App\Service\Social\Social\ProfileFeeds;
use App\Service\Social\Social\SocialPostAddresses;

/** What a page of entries looks like to the reader's connected accounts: likes, own posts and Lemmy votes. */
final readonly class ConnectedAccountStates
{
    public function __construct(
        private SocialAccountRepository $socialAccounts,
        private SocialLikeRepository $socialLikes,
        private DiscussionVoteRepository $discussionVotes,
        private LemmyPostRepository $lemmyPosts,
        private SocialPostAddresses $postAddresses,
        private ProfileFeeds $profileFeeds,
    ) {
    }

    /** @param array<int, Entry> $entries by entry id */
    public function buildStates(array $entries, int $userId): ConnectedAccountStatesModel
    {
        $postAddresses = $this->collectPostAddresses($entries);
        $lemmyEntries = array_filter(
            $entries,
            static fn (Entry $entry): bool => CanonicalItemKind::Lemmy === $entry->getCanonicalItem()?->getKind(),
        );
        $lemmyItemIds = self::collectItemIds($lemmyEntries);
        $accountsByNetwork = $this->loadAccountsByNetwork($postAddresses, $lemmyItemIds, $userId);
        $socialStates = $this->buildSocialStates($entries, $postAddresses, $accountsByNetwork, $userId);
        $lemmyFacts = new LemmyPageFacts(
            $this->lemmyPosts->findByCanonicalItemIds($lemmyItemIds),
            $this->loadVotes($lemmyItemIds, $accountsByNetwork, $userId),
            $this->collectOwnEntryIds($lemmyEntries, $accountsByNetwork[SocialNetwork::Lemmy->value] ?? []),
        );

        $lemmyStates = [];
        foreach ($entries as $entryId => $entry) {
            $lemmy = $this->buildLemmyRow($entry, $lemmyFacts);
            if (null !== $lemmy) {
                $lemmyStates[$entryId] = $lemmy;
            }
        }

        return new ConnectedAccountStatesModel($socialStates, $lemmyStates);
    }

    /**
     * @param array<int, Entry> $entries
     *
     * @return list<int>
     */
    private static function collectItemIds(array $entries): array
    {
        $itemIds = [];
        foreach ($entries as $entry) {
            $itemId = $entry->getCanonicalItemId();
            if (null !== $itemId) {
                $itemIds[$itemId] = $itemId;
            }
        }

        return array_values($itemIds);
    }

    /**
     * @param array<int, SocialPostAddressModel> $postAddresses
     * @param list<int> $lemmyItemIds
     *
     * @return array<string, non-empty-list<SocialAccount>> by network value; read only when a post can use them
     */
    private function loadAccountsByNetwork(array $postAddresses, array $lemmyItemIds, int $userId): array
    {
        if ([] === $postAddresses && [] === $lemmyItemIds) {
            return [];
        }

        return self::accountsByNetwork($this->socialAccounts->findAllForUserIdInActingOrder($userId));
    }

    /**
     * @param list<int> $lemmyItemIds
     * @param array<string, non-empty-list<SocialAccount>> $accountsByNetwork
     *
     * @return array<int, VoteScore> by item id, for every Lemmy post of a reader with a Lemmy account in any status
     */
    private function loadVotes(array $lemmyItemIds, array $accountsByNetwork, int $userId): array
    {
        if (!isset($accountsByNetwork[SocialNetwork::Lemmy->value])) {
            return [];
        }

        $stored = $this->discussionVotes->findScores($userId, $lemmyItemIds);

        return $stored + array_fill_keys($lemmyItemIds, VoteScore::None);
    }

    /**
     * @param array<int, Entry> $entries
     * @param array<int, SocialPostAddressModel> $posts
     * @param array<string, non-empty-list<SocialAccount>> $accountsByNetwork
     *
     * @return array<int, EntryListRowSocial> by entry id, for every post
     */
    private function buildSocialStates(array $entries, array $posts, array $accountsByNetwork, int $userId): array
    {
        if ([] === $posts) {
            return [];
        }
        $likeable = array_filter(
            $posts,
            static fn (SocialPostAddressModel $post): bool
                => $post->allowsLikeFrom($accountsByNetwork[$post->network->value] ?? []),
        );
        $likedItemIds = $this->socialLikes->findLikedItemIds(
            $userId,
            self::collectItemIds(array_intersect_key($entries, $likeable)),
        );

        $states = [];
        foreach ($posts as $entryId => $post) {
            $networkAccounts = $accountsByNetwork[$post->network->value] ?? [];
            $canLike = $post->allowsLikeFrom($networkAccounts);
            $states[$entryId] = new EntryListRowSocial(
                $post->network,
                isLiked: self::isLikedAmong($entries[$entryId], $likedItemIds),
                canLike: $canLike,
                isOwn: $canLike && null !== $this->postAddresses->findAuthorAmong($entries[$entryId], $networkAccounts),
            );
        }

        return $states;
    }

    /** @param array<int, true> $likedItemIds */
    private static function isLikedAmong(Entry $entry, array $likedItemIds): bool
    {
        $itemId = $entry->getCanonicalItemId();

        return null !== $itemId && isset($likedItemIds[$itemId]);
    }

    /**
     * @param list<SocialAccount> $accounts
     *
     * @return array<string, non-empty-list<SocialAccount>> by network value
     */
    private static function accountsByNetwork(array $accounts): array
    {
        $byNetwork = [];
        foreach ($accounts as $account) {
            $byNetwork[$account->getNetwork()->value][] = $account;
        }

        return $byNetwork;
    }

    /**
     * @param array<int, Entry> $entries
     *
     * @return array<int, SocialPostAddressModel> the address of each social post, decided without a query
     */
    private function collectPostAddresses(array $entries): array
    {
        $addresses = [];
        foreach ($entries as $entryId => $entry) {
            $address = $this->postAddresses->findPost($entry);
            if (null !== $address) {
                $addresses[$entryId] = $address;
            }
        }

        return $addresses;
    }

    /**
     * @param array<int, Entry> $lemmyEntries by entry id
     * @param list<SocialAccount> $lemmyAccounts
     *
     * @return array<int, true> the ids of the entries one of the accounts wrote
     */
    private function collectOwnEntryIds(array $lemmyEntries, array $lemmyAccounts): array
    {
        if ([] === $lemmyAccounts) {
            return [];
        }

        return array_map(
            static fn (): bool => true,
            array_filter(
                $lemmyEntries,
                fn (Entry $entry): bool => null !== $this->postAddresses->findAuthorAmong($entry, $lemmyAccounts),
            ),
        );
    }

    private function buildLemmyRow(Entry $entry, LemmyPageFacts $lemmyFacts): ?EntryListRowLemmy
    {
        $item = $entry->getCanonicalItem();
        $score = CanonicalItemKind::Lemmy === $item?->getKind() ? $item->getScore() : null;
        $post = $lemmyFacts->findPost($entry);
        $myVote = $lemmyFacts->findVote($entry);
        $isOwn = $lemmyFacts->isOwn($entry);
        if (null === $post && null === $score && null === $myVote && !$isOwn) {
            return null;
        }
        $community = $post?->getCommunity();
        $feedUrl = $entry->getFeed()->getUrl();
        $feedIdentity = $this->profileFeeds->selectRule(SocialNetwork::Lemmy)->parseIdentity($feedUrl);
        $inOwnFeed = null !== $feedIdentity && strtolower($feedIdentity) === $community?->identity;

        return new EntryListRowLemmy($score, $inOwnFeed ? null : $community, $myVote, $isOwn);
    }
}
