<?php

declare(strict_types=1);

namespace App\Service\Social\Bluesky;

use App\Entity\SocialAccount;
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
        $post = $this->findIndexedPost($sent->account, self::buildDidUri($sent)) ?? $this->findUnindexedPost($sent);

        return null === $post ? null : $this->replies->buildPublishedReply($post, $entryPostAddress);
    }

    private function findIndexedPost(SocialAccount $account, string $uri): ?JsonNodeModel
    {
        try {
            return $this->lookup->byUri($account, [$uri])[$uri] ?? null;
        } catch (
            SocialCredentialsRejectedException | SocialNetworkThrottledException | SocialNetworkUnreachableException
        ) {
            return null;
        }
    }

    private function findUnindexedPost(BlueskySentPostModel $sent): ?JsonNodeModel
    {
        $profile = $this->findProfile($sent->account->getIdentity());

        return null === $profile ? null : UnindexedPostView::build(self::buildDidUri($sent), $sent->record, $profile);
    }

    private static function buildDidUri(BlueskySentPostModel $sent): string
    {
        return AtPostUri::withAuthority($sent->uri, $sent->account->getIdentity());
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
