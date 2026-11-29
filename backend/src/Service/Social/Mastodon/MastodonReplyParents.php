<?php

declare(strict_types=1);

namespace App\Service\Social\Mastodon;

use App\Entity\SocialAccount;
use App\Service\Foundation\Json\Model\JsonNodeModel;
use App\Service\Social\Mastodon\Support\MastodonStatusUrl;
use App\Service\Social\Social\Exception\SocialCredentialsRejectedException;
use App\Service\Social\Social\Model\TimelinePageModel;

/** Asks the account's server for each reply's parent the page lacks; one it cannot show keeps the server's id. */
final readonly class MastodonReplyParents
{
    public function __construct(private MastodonStatusLookup $statusLookup)
    {
    }

    public function resolve(SocialAccount $account, TimelinePageModel $page): TimelinePageModel
    {
        $unresolved = $page->unresolvedReplyParents;
        if ($unresolved === []) {
            return $page;
        }
        try {
            $parents = $this->statusLookup->findStatuses($account, array_values(array_unique($unresolved)));
        } catch (SocialCredentialsRejectedException) {
            return $page;
        }

        return $page->withReplyParents(array_filter(array_map(
            static fn (string $statusId): ?string => self::findParentUrl($parents[$statusId] ?? null),
            $unresolved,
        )));
    }

    private static function findParentUrl(?JsonNodeModel $parent): ?string
    {
        return null === $parent ? null : MastodonStatusUrl::resolveUrl($parent);
    }
}
