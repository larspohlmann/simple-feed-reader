<?php

declare(strict_types=1);

namespace App\Service\Library\Label;

use App\Entity\Entry;
use App\Entity\Label;
use App\Entity\User;
use App\Repository\EntryLabelRepository;
use App\Repository\EntryListRow;
use App\Service\Foundation\Clock\NaiveUtcClock;
use App\Service\Library\Label\Model\NamedLabelModel;
use App\Service\Library\ListCache\MuteExemptionWrites;
use App\Service\Library\Reading\EntryStateResolver;

final readonly class EntryLabeling
{
    public function __construct(
        private EntryLabelRepository $entryLabels,
        private LabelEditor $labelEditor,
        private EntryStateResolver $stateResolver,
        private MuteExemptionWrites $exemptionWrites,
        private NaiveUtcClock $clock,
    ) {
    }

    public function attach(Label $label, EntryListRow $row): void
    {
        $user = $label->getUser();
        $this->stateResolver->resolve($user, $row);
        $this->entryLabels->addMissing([$row->entry->requireId() => [$label->requireId() => $this->clock->now()]]);
        $this->exemptionWrites->recordExemptionChange($user->requireId(), $row->entry);
    }

    /**
     * Resolves each name to the user's label of that name, case-insensitively, creating the ones missing. A name
     * repeated on one entry keeps its first date.
     *
     * @param array<int, list<NamedLabelModel>> $labelsByEntryId
     */
    public function attachByName(User $user, array $labelsByEntryId): void
    {
        $labelIdsByName = [];
        $labeledAtByEntryId = [];
        foreach ($labelsByEntryId as $entryId => $labels) {
            foreach ($labels as $label) {
                $key = mb_strtolower($label->name);
                $labelIdsByName[$key] ??= $this->labelEditor->ensureNamed($user, $label->name)->requireId();
                $labeledAtByEntryId[$entryId][$labelIdsByName[$key]] ??= $label->labeledAt;
            }
        }

        $this->entryLabels->addMissing($labeledAtByEntryId);
    }

    public function detach(Label $label, Entry $entry): void
    {
        $this->entryLabels->removeFor($label, $entry);
        $this->exemptionWrites->recordExemptionChange($label->getUser()->requireId(), $entry);
    }
}
