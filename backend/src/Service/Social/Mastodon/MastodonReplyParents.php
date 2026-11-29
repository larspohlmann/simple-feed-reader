<?php

declare(strict_types=1);

namespace App\Service\Social\Mastodon;

use App\Entity\SocialAccount;
use App\Service\Foundation\Json\Model\JsonNodeModel;
use App\Service\Social\Mastodon\Support\MastodonStatusUrl;
use App\Service\Social\Social\Exception\SocialCredentialsRejectedException;
use App\Service\Social\Social\Exception\SocialNetworkThrottledException;
use App\Service\Social\Social\Exception\SocialNetworkUnreachableException;
use App\Service\Social\Social\Exception\SocialPostNotFoundException;
use App\Service\Social\Social\Exception\SocialPostRefusedException;
use App\Service\Social\Social\Exception\SocialTokenScopeMissingException;
use App\Service\Social\Social\Model\TimelinePageModel;

/** Asks the account's server for each reply's parent the page lacks; one it cannot show keeps the server's id. */
final readonly class MastodonReplyParents
{
    public function __construct(private MastodonAccountApi $mastodon)
    {
    }

    public function resolve(SocialAccount $account, TimelinePageModel $page): TimelinePageModel
    {
        $parentUrls = [];
        foreach ($page->unresolvedReplyParents as $guid => $statusId) {
            try {
                $parentUrls[$guid] = $this->fetchParentUrl($account, $statusId);
            } catch (SocialNetworkThrottledException) {
                break;
            } catch (
                SocialPostNotFoundException
                | SocialPostRefusedException
                | SocialTokenScopeMissingException
                | SocialCredentialsRejectedException
                | SocialNetworkUnreachableException
            ) {
                continue;
            }
        }

        return $page->withReplyParents($parentUrls);
    }

    /**
     * @throws SocialPostNotFoundException
     * @throws SocialCredentialsRejectedException
     * @throws SocialTokenScopeMissingException
     * @throws SocialPostRefusedException
     * @throws SocialNetworkThrottledException
     * @throws SocialNetworkUnreachableException
     */
    private function fetchParentUrl(SocialAccount $account, string $statusId): string
    {
        $answer = $this->mastodon->askAboutPost($account, '/api/v1/statuses/' . rawurlencode($statusId));

        return MastodonStatusUrl::resolveUrl(JsonNodeModel::fromValue($answer->json()))
            ?? throw new SocialNetworkUnreachableException('The Mastodon instance named no web address for the post.');
    }
}
