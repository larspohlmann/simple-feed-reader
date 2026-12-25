<?php

declare(strict_types=1);

namespace App\Service\Library\Label;

use App\Entity\Label;
use App\Entity\LabelPositions;
use App\Entity\User;
use App\Repository\LabelRepository;
use App\Service\Library\Label\Exception\LabelNameTakenException;
use App\Service\Library\Label\Model\LabelChangeModel;
use App\Service\Library\ListCache\MuteExemptionWrites;
use App\Service\Library\Rule\RuleEditor;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;

final readonly class LabelEditor
{
    public function __construct(
        private LabelRepository $labels,
        private LabelNameLock $nameLock,
        private RuleEditor $ruleEditor,
        private EntityManagerInterface $entityManager,
        private MuteExemptionWrites $exemptionWrites,
    ) {
    }

    public function create(User $user, string $name): Label
    {
        return $this->nameLock->hold($user, function () use ($user, $name): Label {
            if ($this->labels->existsForUserAndName($user->requireId(), $name)) {
                throw new LabelNameTakenException();
            }

            return $this->persistNew($user, $name);
        });
    }

    public function ensureNamed(User $user, string $name): Label
    {
        return $this->nameLock->hold($user, function () use ($user, $name): Label {
            return $this->labels->findForUserByName($user->requireId(), $name) ?? $this->persistNew($user, $name);
        });
    }

    public function edit(Label $label, LabelChangeModel $change): void
    {
        $this->nameLock->hold($label->getUser(), function () use ($label, $change): void {
            $userId = $label->getUser()->requireId();
            if ($this->labels->existsForUserAndName($userId, $change->name, $label->requireId())) {
                throw new LabelNameTakenException();
            }

            $label->rename($change->name);
            $label->restyle($change->style);
            $this->flushUnlessNameTaken();
        });
    }

    public function delete(Label $label): void
    {
        $userId = $label->getUser()->requireId();
        $isExempting = $this->exemptionWrites->hasExemptingLabel($userId, $label->requireId());
        $this->ruleEditor->removeAllForLabel($label);
        $this->entityManager->remove($label);
        $this->entityManager->flush();
        if ($isExempting) {
            $this->exemptionWrites->recordLabelRemoved($userId);
        }
    }

    private function persistNew(User $user, string $name): Label
    {
        $label = new Label($user, $name);
        $label->moveTo(LabelPositions::fromSharedPosition($this->labels->nextPositionForUser($user->requireId())));
        $this->entityManager->persist($label);
        $this->flushUnlessNameTaken();

        return $label;
    }

    private function flushUnlessNameTaken(): void
    {
        try {
            $this->entityManager->flush();
        } catch (UniqueConstraintViolationException $exception) {
            throw new LabelNameTakenException(previous: $exception);
        }
    }
}
