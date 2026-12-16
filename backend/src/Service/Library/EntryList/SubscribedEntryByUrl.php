<?php

declare(strict_types=1);

namespace App\Service\Library\EntryList;

use App\Entity\User;
use App\Repository\EntryListRepository;
use App\Service\Foundation\Url\UrlNormalizer;

final readonly class SubscribedEntryByUrl
{
    public function __construct(
        private UrlNormalizer $urlNormalizer,
        private EntryListRepository $entryList,
    ) {
    }

    public function findEntryId(User $user, string $url): ?int
    {
        $urlHash = $this->urlNormalizer->hash($url);
        if ($urlHash === null) {
            return null;
        }

        return $this->entryList->findNewestSubscribedIdByUrlHash($user->requireId(), $urlHash);
    }
}
