<?php

declare(strict_types=1);

namespace App\Service\Library\Label;

use App\Entity\Entry;
use App\Entity\Label;
use App\Entity\User;
use App\Repository\EntryCopyRepository;
use App\Repository\EntryLabelRemovalRepository;
use App\Repository\EntryLabelRepository;
use App\Repository\EntryListRow;
use App\Repository\RuleLabelRepository;
use App\Service\Foundation\Clock\NaiveUtcClock;
use App\Service\Library\Label\Model\NamedLabelModel;
use App\Service\Library\ListCache\MuteExemptionWrites;
use App\Service\Library\Reading\EntryStateResolver;
use Doctrine\ORM\EntityManagerInterface;

final readonly class EntryLabeling
{
    public function __construct(
        private EntryLabelRepository $entryLabels,
        private EntryLabelRemovalRepository $entryLabelRemovals,
        private RuleLabelRepository $ruleLabels,
        private EntryCopyRepository $entryCopies,
        private LabelEditor $labelEditor,
        private EntryStateResolver $stateResolver,
        private MuteExemptionWrites $exemptionWrites,
        private NaiveUtcClock $clock,
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function attach(Label $label, EntryListRow $row): void
    {
        $user = $label->getUser();
        $this->stateResolver->resolve($user, $row);
        $entryId = $row->entry->requireId();
        $this->entryLabels->attachByHand([$entryId => [$label->requireId() => $this->clock->now()]]);
        $this->entryLabelRemovals->forget(
            $label->requireId(),
            $this->entryCopies->findCopyIds($user->requireId(), $entryId),
        );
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

        $this->entryLabels->attachByHand($labeledAtByEntryId);
    }

    /** @return list<int> the entries the label came off, copies included */
    public function detach(Label $label, Entry $entry): array
    {
        $user = $label->getUser();
        [$labelId, $entryId] = [$label->requireId(), $entry->requireId()];
        // Marked before its copies are listed: a copy stored later finds the mark, one stored earlier is listed.
        $this->entryLabelRemovals->addMissing($labelId, [$entryId]);
        $copyIds = $this->entryCopies->findCopyIds($user->requireId(), $entryId);
        $this->entryLabelRemovals->addMissing($labelId, $copyIds);
        $takenOffIds = $this->entityManager->wrapInTransaction(function () use ($labelId, $entryId, $copyIds): array {
            $this->ruleLabels->deleteForLabel($labelId, $copyIds);

            return $this->entryLabels->removeWithCopies($labelId, $entryId, $copyIds);
        });
        $this->exemptionWrites->recordExemptionChange($user->requireId(), $entry);

        return $takenOffIds;
    }
}
