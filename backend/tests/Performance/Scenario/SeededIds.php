<?php

declare(strict_types=1);

namespace App\Tests\Performance\Scenario;

use App\Enum\SocialNetwork;
use Doctrine\DBAL\Connection;

/** Finds the rows a scenario aims at in the seeded dataset, so no scenario hard-codes an id. */
final readonly class SeededIds
{
    public function __construct(private Connection $connection)
    {
    }

    public function findBusiestSubscriptionId(int $userId): int
    {
        return $this->requireId(
            'SELECT subscription.id FROM subscription'
            . ' JOIN entry ON entry.feed_id = subscription.feed_id'
            . ' WHERE subscription.user_id = :userId'
            . ' GROUP BY subscription.id ORDER BY COUNT(entry.id) DESC, subscription.id LIMIT 1',
            ['userId' => $userId],
            'a busiest subscription',
        );
    }

    /** @return list<int> */
    public function findOtherUserIds(int $userId): array
    {
        return $this->requireIds(
            'SELECT id FROM app_user WHERE id <> :userId ORDER BY id',
            ['userId' => $userId],
            'other user',
        );
    }

    public function findParentTagId(int $userId): int
    {
        return $this->requireId(
            'SELECT parent.id FROM tag AS parent'
            . ' JOIN tag AS child ON child.parent_id = parent.id'
            . ' WHERE parent.user_id = :userId AND parent.parent_id IS NULL'
            . ' GROUP BY parent.id ORDER BY parent.id LIMIT 1',
            ['userId' => $userId],
            'a top-level tag with children',
        );
    }

    public function findBusiestLabelId(int $userId): int
    {
        return $this->requireId(
            'SELECT label.id FROM label JOIN entry_label ON entry_label.label_id = label.id'
            . ' WHERE label.user_id = :userId'
            . ' GROUP BY label.id ORDER BY COUNT(*) DESC, label.id LIMIT 1',
            ['userId' => $userId],
            'a label on an entry',
        );
    }

    public function findLabelRuleId(int $userId): int
    {
        return $this->requireId(
            'SELECT rule.id FROM rule JOIN entry_label_rule ON entry_label_rule.rule_id = rule.id'
            . ' WHERE rule.user_id = :userId'
            . ' GROUP BY rule.id ORDER BY COUNT(*) DESC, rule.id LIMIT 1',
            ['userId' => $userId],
            'a rule that labels posts',
        );
    }

    /** @return list<int> */
    public function findSavedSearchIds(int $userId): array
    {
        return $this->requireIds(
            'SELECT id FROM saved_search WHERE user_id = :userId ORDER BY id',
            ['userId' => $userId],
            'saved search',
        );
    }

    /** @return non-empty-list<int> */
    public function findBusiestStoryIds(int $userId, int $count): array
    {
        return $this->requireIds(
            'SELECT story.id FROM trending_story story'
            . ' JOIN trending_story_entry member ON member.story_id = story.id'
            . ' WHERE story.user_id = :userId'
            . ' GROUP BY story.id ORDER BY COUNT(*) DESC, story.id LIMIT ' . $count,
            ['userId' => $userId],
            'trending story',
        );
    }

    public function findFirstTrendingStoryId(int $userId): int
    {
        return $this->requireId(
            'SELECT id FROM trending_story WHERE user_id = :userId ORDER BY id LIMIT 1',
            ['userId' => $userId],
            'a trending story',
        );
    }

    public function findBusiestStoryEntryId(int $userId): int
    {
        return $this->requireId(
            'SELECT MIN(member.entry_id) FROM trending_story_entry member'
            . ' JOIN trending_story story ON story.id = member.story_id'
            . ' WHERE story.user_id = :userId'
            . ' GROUP BY member.story_id ORDER BY COUNT(*) DESC, member.story_id LIMIT 1',
            ['userId' => $userId],
            'a trending story member',
        );
    }

    /** @return list<int> members of the user's stories, the largest stories first */
    public function findBusiestStoryEntryIds(int $userId, int $count): array
    {
        $ids = $this->requireIds(
            'SELECT member.entry_id FROM trending_story_entry member'
            . ' JOIN trending_story story ON story.id = member.story_id'
            . ' JOIN (SELECT story_id, COUNT(*) AS member_count FROM trending_story_entry GROUP BY story_id) size'
            . ' ON size.story_id = member.story_id'
            . ' WHERE story.user_id = :userId'
            . ' GROUP BY member.entry_id ORDER BY MAX(size.member_count) DESC, member.entry_id LIMIT ' . $count,
            ['userId' => $userId],
            'trending story member',
        );

        return self::requireCount($ids, $count, 'story members for user ' . $userId);
    }

    public function findBusiestStoryLinkUrl(int $userId): string
    {
        $url = $this->connection->fetchOne(
            'SELECT link.url FROM trending_story_entry member'
            . ' JOIN trending_story story ON story.id = member.story_id'
            . ' JOIN shared_link link ON link.id = member.shared_link_id'
            . ' WHERE story.user_id = :userId'
            . ' GROUP BY member.story_id, link.url ORDER BY COUNT(*) DESC, member.story_id, link.url LIMIT 1',
            ['userId' => $userId],
        );

        return is_string($url)
            ? $url
            : throw new \LogicException('The dataset holds no shared link in a story of user ' . $userId . '.');
    }

    public function findBusiestNetwork(int $userId): SocialNetwork
    {
        $network = $this->connection->fetchOne(
            'SELECT feed.network FROM subscription JOIN feed ON feed.id = subscription.feed_id'
            . ' WHERE subscription.user_id = :userId AND feed.network IS NOT NULL'
            . ' GROUP BY feed.network ORDER BY COUNT(*) DESC, feed.network LIMIT 1',
            ['userId' => $userId],
        );

        return is_string($network)
            ? SocialNetwork::from($network)
            : throw new \LogicException('The dataset holds no network feed subscribed by user ' . $userId . '.');
    }

    public function findSubscribedEntryTitle(int $userId): string
    {
        $title = $this->connection->fetchOne(
            'SELECT entry.title FROM entry JOIN subscription ON subscription.feed_id = entry.feed_id'
            . ' WHERE subscription.user_id = :userId AND entry.title IS NOT NULL AND CHAR_LENGTH(entry.title) >= 3'
            . ' ORDER BY entry.id LIMIT 1',
            ['userId' => $userId],
        );

        return is_string($title)
            ? $title
            : throw new \LogicException('The dataset holds no titled entry subscribed by user ' . $userId . '.');
    }

    public function findBusiestFeedId(int $userId): int
    {
        return $this->requireId(
            'SELECT entry.feed_id FROM entry JOIN subscription ON subscription.feed_id = entry.feed_id'
            . ' WHERE subscription.user_id = :userId AND entry.url_hash IS NOT NULL'
            . ' GROUP BY entry.feed_id ORDER BY COUNT(entry.id) DESC, entry.feed_id LIMIT 1',
            ['userId' => $userId],
            'a subscribed feed with hashed entries',
        );
    }

    /** @return list<string> */
    public function findUrlHashes(int $feedId, int $count): array
    {
        $hashes = $this->connection->fetchFirstColumn(
            'SELECT url_hash FROM entry WHERE feed_id = :feedId AND url_hash IS NOT NULL ORDER BY id DESC LIMIT '
            . $count,
            ['feedId' => $feedId],
        );
        if ($hashes === []) {
            throw new \LogicException('The dataset holds no url hash for feed ' . $feedId . '.');
        }

        return array_map(
            static fn (mixed $hash): string => is_string($hash)
                ? $hash
                : throw new \LogicException('A seeded url hash is not a string.'),
            $hashes,
        );
    }

    public function findNetworkFeedId(int $userId): int
    {
        return $this->requireId(
            'SELECT feed.id FROM subscription JOIN feed ON feed.id = subscription.feed_id'
            . ' WHERE subscription.user_id = :userId AND feed.network IS NOT NULL ORDER BY feed.id LIMIT 1',
            ['userId' => $userId],
            'a network feed subscribed by the user',
        );
    }

    public function countHiddenStates(int $userId): int
    {
        return self::toId($this->connection->fetchOne(
            'SELECT COUNT(*) FROM entry_state WHERE user_id = :userId AND is_hidden = 1',
            ['userId' => $userId],
        ));
    }

    /** @return list<int> */
    public function findUnreadEntryIds(int $userId, int $count): array
    {
        $ids = array_map(self::toId(...), $this->connection->fetchFirstColumn(
            'SELECT entry.id FROM entry JOIN subscription ON subscription.feed_id = entry.feed_id'
            . ' LEFT JOIN entry_state ON entry_state.entry_id = entry.id AND entry_state.user_id = :userId'
            . ' WHERE subscription.user_id = :userId AND entry_state.entry_id IS NULL'
            . ' ORDER BY entry.id LIMIT ' . $count,
            ['userId' => $userId],
        ));

        return self::requireCount($ids, $count, 'unread entries for user ' . $userId);
    }

    /** @return list<int> the newest subscribed thread roots dated at or after $since */
    public function findNewestRootEntryIds(int $userId, \DateTimeImmutable $since, int $count): array
    {
        $ids = array_map(self::toId(...), $this->connection->fetchFirstColumn(
            'SELECT entry.id FROM entry JOIN subscription ON subscription.feed_id = entry.feed_id'
            . ' WHERE subscription.user_id = :userId AND entry.parent_id IS NULL AND entry.effective_date >= :since'
            . ' ORDER BY entry.id DESC LIMIT ' . $count,
            ['userId' => $userId, 'since' => $since->format('Y-m-d H:i:s')],
        ));

        return self::requireCount($ids, $count, 'thread roots since ' . $since->format('c'));
    }

    /**
     * @param list<int> $ids
     *
     * @return list<int>
     */
    private static function requireCount(array $ids, int $count, string $description): array
    {
        if (count($ids) < $count) {
            throw new \LogicException('The dataset holds fewer than ' . $count . ' ' . $description . '.');
        }

        return $ids;
    }

    /**
     * @param array<string, int> $parameters
     *
     * @return non-empty-list<int>
     */
    private function requireIds(string $sql, array $parameters, string $description): array
    {
        $ids = $this->connection->fetchFirstColumn($sql, $parameters);
        if ($ids === []) {
            throw new \LogicException('The dataset holds no ' . $description . '.');
        }

        return array_map(self::toId(...), $ids);
    }

    /** @param array<string, int> $parameters */
    private function requireId(string $sql, array $parameters, string $description): int
    {
        $id = $this->connection->fetchOne($sql, $parameters);
        if ($id === false) {
            throw new \LogicException('The dataset holds no ' . $description . '.');
        }

        return self::toId($id);
    }

    private static function toId(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : throw new \LogicException('A seeded id is not numeric.');
    }
}
