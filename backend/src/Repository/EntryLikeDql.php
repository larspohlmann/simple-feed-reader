<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\DiscussionVote;
use App\Entity\EntryState;
use App\Entity\SocialLike;
use App\Enum\VoteScore;

/** The one DQL definition of "the reader liked or upvoted its post, or liked the entry itself"; the caller binds :user. */
final class EntryLikeDql
{
    public static function exists(EntryAliases $aliases): string
    {
        $localLike = 'localLike' . ucfirst($aliases->entry);

        return \sprintf(
            '(%1$s OR EXISTS (SELECT 1 FROM %2$s %3$s WHERE %3$s.entry = %4$s AND %3$s.user = :user AND %5$s))',
            self::buildNetworkLikeCondition($aliases->entry),
            EntryState::class,
            $localLike,
            $aliases->entry,
            self::buildLocalLikeCondition($localLike),
        );
    }

    /**
     * The same likes asked from the reader's like rows: three uncorrelated subqueries, so the database can start from
     * the likes instead of testing every entry; it binds no list that grows with them.
     */
    public static function buildLikedByReaderCondition(string $entryAlias): string
    {
        return \sprintf(
            '(%1$s.id IN (SELECT IDENTITY(likedState.entry) FROM %2$s likedState'
            . ' WHERE likedState.user = :user AND %3$s)'
            . ' OR %1$s.canonicalItem IN (SELECT IDENTITY(socialLike.canonicalItem) FROM %4$s socialLike'
            . ' WHERE socialLike.user = :user)'
            . ' OR %1$s.canonicalItem IN (SELECT IDENTITY(upvote.canonicalItem) FROM %5$s upvote'
            . ' WHERE upvote.user = :user AND %6$s))',
            $entryAlias,
            EntryState::class,
            self::buildLocalLikeCondition('likedState'),
            SocialLike::class,
            DiscussionVote::class,
            self::buildUpvoteCondition('upvote'),
        );
    }

    /** For a query that already joins the reader's own state of the entry as $aliases->state. */
    public static function existsOnJoinedState(EntryAliases $aliases): string
    {
        return \sprintf(
            '(%s OR %s)',
            self::buildNetworkLikeCondition($aliases->entry),
            self::buildLocalLikeCondition($aliases->state),
        );
    }

    /**
     * The newest of the reader's local like, network like and up-vote of the entry, for a query that joins the
     * reader's state as $aliases->state; $aliasPrefix keeps a second copy's subquery aliases apart.
     */
    public static function buildLatestLikeInstant(EntryAliases $aliases, string $aliasPrefix = ''): string
    {
        $like = EntryAliases::buildPrefixed($aliasPrefix, 'latestLike');
        $upvote = EntryAliases::buildPrefixed($aliasPrefix, 'latestUpvote');

        return \sprintf(
            'LATEST_INSTANT(%1$s.likedAt,'
            . ' (SELECT MAX(%3$s.likedAt) FROM %4$s %3$s'
            . ' WHERE %3$s.canonicalItem = %2$s.canonicalItem AND %3$s.user = :user),'
            . ' (SELECT MAX(%5$s.votedAt) FROM %6$s %5$s'
            . ' WHERE %5$s.canonicalItem = %2$s.canonicalItem AND %5$s.user = :user AND %7$s))',
            $aliases->state,
            $aliases->entry,
            $like,
            SocialLike::class,
            $upvote,
            DiscussionVote::class,
            self::buildUpvoteCondition($upvote),
        );
    }

    public static function buildLocalLikeCondition(string $stateAlias): string
    {
        return $stateAlias . '.likedAt IS NOT NULL';
    }

    public static function buildUpvoteCondition(string $voteAlias): string
    {
        return \sprintf('%s.score = %d', $voteAlias, VoteScore::Up->value);
    }

    /** $aliasPrefix keeps the subquery aliases apart from another use of this condition on the same entry alias. */
    public static function buildNetworkLikeCondition(string $entryAlias, string $aliasPrefix = ''): string
    {
        $like = EntryAliases::buildPrefixed($aliasPrefix, 'like') . ucfirst($entryAlias);
        $upvote = EntryAliases::buildPrefixed($aliasPrefix, 'upvote') . ucfirst($entryAlias);

        return \sprintf(
            'EXISTS (SELECT 1 FROM %1$s %2$s WHERE %2$s.canonicalItem = %5$s.canonicalItem AND %2$s.user = :user)'
            . ' OR EXISTS (SELECT 1 FROM %3$s %4$s WHERE %4$s.canonicalItem = %5$s.canonicalItem'
            . ' AND %4$s.user = :user AND %6$s)',
            SocialLike::class,
            $like,
            DiscussionVote::class,
            $upvote,
            $entryAlias,
            self::buildUpvoteCondition($upvote),
        );
    }
}
