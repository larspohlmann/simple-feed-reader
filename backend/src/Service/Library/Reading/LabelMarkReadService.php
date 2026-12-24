<?php

declare(strict_types=1);

namespace App\Service\Library\Reading;

use App\Entity\Label;
use App\Entity\User;
use App\Enum\EntryView;
use App\Repository\EntryListRepository;
use App\Repository\EntryQuery;
use App\Repository\LabelScope;

/** Marks read what a list under Labels shows as unread. By entry state: a label spans feeds, so no watermark fits. */
final readonly class LabelMarkReadService
{
    public function __construct(
        private EntryListRepository $entries,
        private EntryReadMarker $readMarker,
    ) {
    }

    public function mark(User $user, \DateTimeImmutable $until): void
    {
        $this->markList(new EntryQuery($user->requireId(), EntryView::Labeled), $until);
    }

    public function markOne(User $user, Label $label, \DateTimeImmutable $until): void
    {
        $labeled = new EntryQuery($user->requireId(), EntryView::Labeled);

        $this->markList($labeled->withLabelScope(LabelScope::forLabel($label->requireId())), $until);
    }

    private function markList(EntryQuery $list, \DateTimeImmutable $until): void
    {
        $this->readMarker->markListedEntriesRead($list->userId, $this->entries->findUnreadIdsUpTo($list, $until));
    }
}
