<?php

declare(strict_types=1);

namespace App\Service\Library\Reading;

use App\Entity\User;
use App\Repository\YourStreamEntryRepository;

/** Marks read the unread stream matches no newer than $until, by entry state: a watermark would reach past the stream. */
final readonly class YourStreamMarkReadService
{
    public function __construct(
        private YourStreamEntryRepository $streamEntries,
        private EntryReadMarker $readMarker,
    ) {
    }

    public function mark(User $user, \DateTimeImmutable $until): void
    {
        $userId = $user->requireId();

        $this->readMarker->markListedEntriesRead(
            $userId,
            $this->streamEntries->findUnreadMemberIdsUpTo($userId, $until),
        );
    }
}
