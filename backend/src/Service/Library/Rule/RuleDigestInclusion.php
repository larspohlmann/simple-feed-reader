<?php

declare(strict_types=1);

namespace App\Service\Library\Rule;

use App\Entity\Rule;
use App\Repository\Exception\RecordNotFoundException;
use App\Repository\RuleDigestRepository;
use App\Repository\RuleRepository;
use Doctrine\ORM\EntityManagerInterface;

final readonly class RuleDigestInclusion
{
    public function __construct(
        private RuleDigestRepository $digestRules,
        private RuleRepository $rules,
        private EntityManagerInterface $entityManager,
    ) {
    }

    /** @throws RecordNotFoundException */
    public function change(int $userId, int $ruleId, bool $includeInDigest): void
    {
        if ($this->digestRules->changeDigestInclusion($userId, $ruleId, $includeInDigest) === 0) {
            $this->rules->requireOneForUser($userId, $ruleId);
        }
    }

    public function applyChoice(Rule $rule, ?bool $includeInDigest): void
    {
        if ($includeInDigest === null) {
            return;
        }
        $rule->setIncludeInDigest($includeInDigest);
        $this->entityManager->flush();
    }
}
