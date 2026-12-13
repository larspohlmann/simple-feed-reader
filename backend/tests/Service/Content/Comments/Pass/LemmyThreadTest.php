<?php

declare(strict_types=1);

namespace App\Tests\Service\Content\Comments\Pass;

use App\Entity\SocialAccount;
use App\Service\Content\Comments\Model\CommentVoteModel;
use App\Service\Content\Comments\Pass\LemmyThread;
use App\Service\Foundation\Json\Model\JsonNodeModel;
use App\Tests\Support\SocialAccounts;
use App\Tests\Support\SocialApiWiring;
use PHPUnit\Framework\TestCase;

final class LemmyThreadTest extends TestCase
{
    public function testMarksTheReadersOwnComment(): void
    {
        $thread = self::threadReadBy(SocialAccounts::lemmyAs(SocialAccounts::owner(), 'alice@lemmy.example'));

        [$own, $foreign] = $thread->comments([
            self::comment(1, 'alice', 'https://lemmy.example/u/alice'),
            self::comment(2, 'bob', 'https://lemmy.example/u/bob'),
        ]);

        self::assertTrue(self::requireVote($own->vote)->isOwn);
        self::assertFalse(self::requireVote($foreign->vote)->isOwn);
    }

    public function testAnAnonymousThreadMarksNothingOwn(): void
    {
        $thread = self::threadReadBy(null);

        [$comment] = $thread->comments([self::comment(1, 'alice', 'https://lemmy.example/u/alice')]);

        self::assertNull($comment->vote);
    }

    public function testTheSameNameOnAnotherHostIsNotOwn(): void
    {
        $thread = self::threadReadBy(SocialAccounts::lemmyAs(SocialAccounts::owner(), 'alice@lemmy.example'));

        [$comment] = $thread->comments([self::comment(1, 'alice', 'https://other.example/u/alice')]);

        self::assertFalse(self::requireVote($comment->vote)->isOwn);
    }

    public function testTheOwnCommentMatchesWhateverTheCaseOfItsName(): void
    {
        $thread = self::threadReadBy(SocialAccounts::lemmyAs(SocialAccounts::owner(), 'alice@lemmy.example'));

        [$comment] = $thread->comments([self::comment(1, 'Alice', 'https://Lemmy.example/u/Alice')]);

        self::assertTrue(self::requireVote($comment->vote)->isOwn);
    }

    public function testTheOwnCommentMatchesANameBeyondAsciiWhateverItsCase(): void
    {
        $thread = self::threadReadBy(SocialAccounts::lemmyAs(SocialAccounts::owner(), 'ölaf@lemmy.example'));

        [$comment] = $thread->comments([self::comment(1, 'Ölaf', 'https://lemmy.example/u/Ölaf')]);

        self::assertTrue(self::requireVote($comment->vote)->isOwn);
    }

    private static function threadReadBy(?SocialAccount $reader): LemmyThread
    {
        return new LemmyThread(null, SocialApiWiring::commentBodyRenderer(), $reader);
    }

    private static function comment(int $id, string $creatorName, string $creatorActorId): JsonNodeModel
    {
        return JsonNodeModel::fromValue([
            'comment' => [
                'id' => $id,
                'path' => '0.' . $id,
                'ap_id' => 'https://lemmy.example/comment/' . $id,
                'content' => 'Comment ' . $id,
                'published' => '2026-12-01T10:0' . $id . ':00Z',
            ],
            'creator' => ['name' => $creatorName, 'actor_id' => $creatorActorId],
            'post' => ['locked' => false],
            'counts' => ['score' => 10 - $id, 'child_count' => 0],
        ]);
    }

    private static function requireVote(?CommentVoteModel $vote): CommentVoteModel
    {
        self::assertNotNull($vote);

        return $vote;
    }
}
