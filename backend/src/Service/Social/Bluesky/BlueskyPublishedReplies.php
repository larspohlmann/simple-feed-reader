<?php

declare(strict_types=1);

namespace App\Service\Social\Bluesky;

use App\Service\Content\Comments\Model\EntryCommentModel;
use App\Service\Foundation\Json\Model\JsonNodeModel;
use App\Service\Outbound\Fetch\Exception\FetchException;
use App\Service\Social\Bluesky\BlueskyPostLookup;
use App\Service\Social\Bluesky\BlueskyThreadReplies;
use App\Service\Social\Bluesky\Model\BlueskySentPostModel;
use App\Service\Social\Bluesky\Support\UnindexedPostView;
use App\Service\Social\BlueskyPost\AppViewClient;
use App\Service\Social\BlueskyPost\Exception\AppViewAnswerException;
use App\Service\Social\BlueskyPost\Support\AtPostUri;
use App\Service\Social\Social\Exception\SocialCredentialsRejectedException;
use App\Service\Social\Social\Exception\SocialNetworkThrottledException;
use App\Service\Social\Social\Exception\SocialNetworkUnreachableException;

/** The comment a reply the account just published shows: the AppView's view, or while it lags, the record as sent. */
final readonly class BlueskyPublishedReplies
{
    public function __construct(
        private BlueskyPostLookup $lookup,
        private AppViewClient $appView,
        private BlueskyThreadReplies $replies,
    ) {
    }

    public function findComment(BlueskySentPostModel $sent, ?string $entryPostAddress): ?EntryCommentModel
    {
        $did = $sent->account->getIdentity();
        $uri = AtPostUri::withAuthority($sent->uri, $did);
        $post = $this->findIndexedPost($sent, $uri) ?? $this->findUnindexedPost($sent, $uri, $did);

        return null === $post ? null : $this->replies->buildPublishedReply($post, $entryPostAddress);
    }

    private function findIndexedPost(BlueskySentPostModel $sent, string $uri): ?JsonNodeModel
    {
        try {
            return $this->lookup->byUri($sent->account, [$uri])[$uri] ?? null;
        } catch (
            SocialCredentialsRejectedException | SocialNetworkThrottledException | SocialNetworkUnreachableException
        ) {
            return null;
        }
    }

    private function findUnindexedPost(BlueskySentPostModel $sent, string $uri, string $did): ?JsonNodeModel
    {
        $profile = $this->findProfile($did);

        return null === $profile ? null : UnindexedPostView::build($uri, $sent->record, $profile);
    }

    private function findProfile(string $did): ?JsonNodeModel
    {
        if ($this->appView->isThrottled()) {
            return null;
        }
        try {
            return $this->appView->profiles([$did])[$did] ?? null;
        } catch (FetchException | AppViewAnswerException) {
            return null;
        }
    }
}
