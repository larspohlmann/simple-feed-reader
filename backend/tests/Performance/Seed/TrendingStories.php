<?php

declare(strict_types=1);

namespace App\Tests\Performance\Seed;

/**
 * Builds one seeding pass's trending stories, their members and the placements of each user's last snapshot. A story
 * gathers roots fetched close together from the user's subscriptions; no root joins two of one user's stories.
 */
final class TrendingStories
{
    private const int HOUR = 3_600;

    private const int DAY = 86_400;

    /** How long before the snapshot a story was last seen, in days: [weight, from, until], dev's main user */
    private const array LAST_SEEN_DAYS = [
        [499, 0, 1], [1_173, 1, 2], [1_330, 2, 3], [3_106, 3, 7], [234, 7, 14], [638, 14, 30],
    ];

    /** Members of one story: [weight, fewest, most] */
    private const array MEMBERS = [
        [1_624, 1, 1], [3_127, 2, 2], [1_563, 3, 4], [487, 5, 9], [161, 10, 29], [11, 30, 60],
    ];

    /** Hours between a story's first and last member: [weight, fewest, most] */
    private const array SPAN_HOURS = [[2_899, 0, 0], [1_314, 1, 5], [1_440, 6, 23], [1_161, 24, 71], [166, 72, 120]];

    private const int WIDENING_HOURS = 48;

    /** Posts cluster into stories more than articles do: half of dev's members are posts, a fifth of its roots. */
    private const float POST_SHARE = 0.6;

    /** @var list<list<mixed>> */
    public private(set) array $storyRows = [];

    /** @var list<list<mixed>> */
    public private(set) array $memberRows = [];

    /** @var list<list<mixed>> */
    public private(set) array $placementRows = [];

    /** @var list<list<mixed>> */
    public private(set) array $snapshotRows = [];

    /** @var array<int, array<int, int>> hours before the seed date => entry id => entry id, the roots still free */
    private array $freeRootsByHour = [];

    /** Seconds before the seed date of the current user's last snapshot */
    private int $snapshotSecondsAgo = 0;

    /** @var array{day: int, week: int} the current user's placed stories per window */
    private array $placedStories = ['day' => 0, 'week' => 0];

    public function __construct(private readonly SeedContext $context)
    {
    }

    public function addUser(int $userId, int $stories, int $snapshotSecondsAgo): void
    {
        $this->snapshotSecondsAgo = $snapshotSecondsAgo;
        $this->placedStories = ['day' => 0, 'week' => 0];
        $this->collectFreeRoots($userId);
        $placed = ['day' => [], 'week' => []];
        for ($index = 0; $index < $stories; ++$index) {
            $members = $this->pickMembers();
            if ($members === []) {
                continue;
            }
            foreach ($this->addStory($userId, $members) as $window => $feedIdByEntry) {
                $placed[$window] += $feedIdByEntry;
                $this->placedStories[$window] += $feedIdByEntry === [] ? 0 : 1;
            }
        }
        foreach ($placed as $window => $feedIdByEntry) {
            $this->snapshotRows[] = $this->buildSnapshotRow($userId, $window, $feedIdByEntry);
        }
    }

    private function collectFreeRoots(int $userId): void
    {
        $this->freeRootsByHour = [];
        $roots = $this->context->collectEntryIdsAged(
            $this->context->collectSubscribedRootEntryIds($userId),
            $this->snapshotSecondsAgo,
            $this->snapshotSecondsAgo + 32 * self::DAY,
        );
        foreach ($roots as $entryId) {
            $hour = intdiv($this->context->secondsAgoByEntry[$entryId], self::HOUR);
            $this->freeRootsByHour[$hour][$entryId] = $entryId;
        }
    }

    /** @return list<int> fetched within the story's span, newest last-seen first */
    private function pickMembers(): array
    {
        $random = $this->context->random;
        [$fromDay, $untilDay] = $random->pickRange(self::LAST_SEEN_DAYS);
        $lastSeenSecondsAgo = $random->pickInt($fromDay * self::DAY, $untilDay * self::DAY - 1);
        $newestHour = intdiv($this->snapshotSecondsAgo + $lastSeenSecondsAgo, self::HOUR);
        $wanted = $random->pickInRanges(self::MEMBERS);
        $lastHour = $newestHour + $random->pickInRanges(self::SPAN_HOURS);

        $candidates = [];
        for ($hour = $newestHour; $hour <= $lastHour + self::WIDENING_HOURS; ++$hour) {
            array_push($candidates, ...array_values($this->freeRootsByHour[$hour] ?? []));
            if ($hour >= $lastHour && \count($candidates) >= $wanted) {
                break;
            }
        }
        $members = $this->pickPostsFirst($candidates, $wanted);
        foreach ($members as $entryId) {
            unset($this->freeRootsByHour[intdiv($this->context->secondsAgoByEntry[$entryId], self::HOUR)][$entryId]);
        }

        return $members;
    }

    /**
     * @param list<int> $candidates
     * @return list<int>
     */
    private function pickPostsFirst(array $candidates, int $wanted): array
    {
        $random = $this->context->random;
        $posts = [];
        $articles = [];
        foreach ($candidates as $entryId) {
            if ($this->context->requireEntryFeed($entryId)->isOnNetwork()) {
                $posts[] = $entryId;
            } else {
                $articles[] = $entryId;
            }
        }
        $wantedPosts = 0;
        for ($index = 0; $index < $wanted; ++$index) {
            $wantedPosts += $random->isChance(self::POST_SHARE) ? 1 : 0;
        }
        $pickedPosts = $random->pickSome($posts, $wantedPosts);

        return [...$pickedPosts, ...$random->pickSome($articles, $wanted - \count($pickedPosts))];
    }

    /**
     * @param non-empty-list<int> $members
     * @return array{day: array<int, int>, week: array<int, int>} the placed members' feeds by entry
     */
    private function addStory(int $userId, array $members): array
    {
        $random = $this->context->random;
        $storyId = \count($this->storyRows) + 1;
        $joinedSecondsAgo = [];
        foreach ($members as $entryId) {
            $joinedSecondsAgo[$entryId] = max(
                $this->snapshotSecondsAgo,
                $this->context->secondsAgoByEntry[$entryId] - $random->pickInt(0, 6 * self::HOUR),
            );
            $this->memberRows[] = $this->buildMemberRow($storyId, $entryId, $joinedSecondsAgo[$entryId]);
        }
        $this->storyRows[] = $this->buildStoryRow($storyId, $userId, $members, $joinedSecondsAgo);

        $placed = ['day' => [], 'week' => []];
        $lastSeenAge = min($joinedSecondsAgo) - $this->snapshotSecondsAgo;
        foreach (['day' => [self::DAY, 0.7], 'week' => [7 * self::DAY, 0.8]] as $window => [$length, $share]) {
            if ($lastSeenAge >= $length || !$random->isChance($share)) {
                continue;
            }
            foreach ($joinedSecondsAgo as $entryId => $secondsAgo) {
                if ($secondsAgo - $this->snapshotSecondsAgo < $length) {
                    $this->placementRows[] = [$window, $entryId, $storyId, $userId];
                    $placed[$window][$entryId] = $this->context->feedIdByEntry[$entryId];
                }
            }
        }

        return $placed;
    }

    /** @return list<mixed> */
    private function buildMemberRow(int $storyId, int $entryId, int $joinedSecondsAgo): array
    {
        $feed = $this->context->requireEntryFeed($entryId);
        $sharedLinkId = $this->context->sharedLinkIdByEntry[$entryId] ?? null;
        $site = $feed->isOnNetwork()
            ? ($sharedLinkId === null ? null : $this->context->siteBySharedLink[$sharedLinkId])
            : $feed->host();

        return [
            $feed->id,
            $storyId,
            $entryId,
            $site,
            $sharedLinkId,
            $this->context->formatSecondsAgo($joinedSecondsAgo),
        ];
    }

    /**
     * @param non-empty-list<int> $members
     * @param non-empty-array<int, int> $joinedSecondsAgo entry id => seconds before the seed date it joined
     * @return list<mixed>
     */
    private function buildStoryRow(int $storyId, int $userId, array $members, array $joinedSecondsAgo): array
    {
        $random = $this->context->random;
        $firstSeen = $this->context->formatSecondsAgo(max($joinedSecondsAgo));
        $lastSeen = $this->context->formatSecondsAgo(min($joinedSecondsAgo));
        $isTitled = $random->isChance(0.025);

        return [
            $storyId,
            $firstSeen,
            $lastSeen,
            $firstSeen,
            $lastSeen,
            $userId,
            $random->isChance(0.005) ? null : \sprintf('What story %d is about', $storyId),
            $random->isChance(0.26) ? null : $members[0],
            $isTitled ? \sprintf('A headline for story %d', $storyId) : null,
            $isTitled ? \count($members) : null,
            $isTitled ? $lastSeen : null,
            $isTitled ? 'Two sentences on what happened and why it matters to the reader.' : null,
        ];
    }

    /**
     * @param array<int, int> $feedIdByEntry the window's placed members
     * @return list<mixed>
     */
    private function buildSnapshotRow(int $userId, string $window, array $feedIdByEntry): array
    {
        $random = $this->context->random;

        return [
            $window,
            $this->context->formatSecondsAgo($this->snapshotSecondsAgo),
            (int) (\count($feedIdByEntry) * 2.5),
            $this->placedStories[$window],
            $random->pickInt(200, 9_000),
            $random->pickInt(20_000_000, 90_000_000),
            \count(array_unique($feedIdByEntry)),
            $userId,
        ];
    }
}
