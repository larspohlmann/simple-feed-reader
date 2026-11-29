<?php

declare(strict_types=1);

namespace App\Tests\Http;

use App\Http\PublishedReplyJson;
use App\Service\Content\Comments\Model\CommentAuthorModel;
use App\Service\Content\Comments\Model\CommentCountsModel;
use App\Service\Content\Comments\Model\CommentPostModel;
use App\Service\Content\Comments\Model\CommentViewerModel;
use App\Service\Content\Comments\Model\EntryCommentModel;
use App\Service\Social\Publishing\Model\PublishedPostModel;
use App\Tests\Support\JsonMappers;
use PHPUnit\Framework\TestCase;

final class PublishedReplyJsonTest extends TestCase
{
    public function testAReplyWithoutACommentAnswersNull(): void
    {
        $json = new PublishedReplyJson(JsonMappers::commentsJson());

        self::assertSame(
            ['address' => 'a', 'url' => null, 'comment' => null],
            $json->from(new PublishedPostModel('a', null)),
        );
    }

    public function testAReplysCommentIsTheShapeTheCommentsEndpointGives(): void
    {
        $commentsJson = JsonMappers::commentsJson();
        $comment = new EntryCommentModel(
            new CommentAuthorModel('Ann', '@ann.test', 'https://bsky.app/profile/ann.test', null),
            'https://bsky.app/profile/ann.test/post/2',
            new \DateTimeImmutable('2026-10-16T10:00:00+00:00'),
            '<p>Hi</p>',
            false,
            post: new CommentPostModel(
                'at://did:plc:ann/app.bsky.feed.post/2',
                new CommentCountsModel(0, 0, 0, 0),
                new CommentViewerModel(false, false, false, canReply: true, isOwn: true),
            ),
        );

        $answer = new PublishedReplyJson($commentsJson)->from(new PublishedPostModel('a', 'u')->withComment($comment));

        self::assertSame($commentsJson->comment($comment), $answer['comment']);
        self::assertSame('a', $answer['address']);
        self::assertSame('u', $answer['url']);
    }
}
