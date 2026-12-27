<?php

declare(strict_types=1);

namespace App\Service\Library\Rule;

use App\Entity\Rule;
use App\Repository\RuleCandidateRepository;

/** How far a matching rule is: the share of the entries up to its ceiling that its walk has passed. */
final readonly class RuleProgress
{
    public function __construct(private RuleCandidateRepository $candidates)
    {
    }

    /** Null when the rule is not matching. */
    public function findShare(Rule $rule): ?float
    {
        if (!$rule->isBackfilling()) {
            return null;
        }
        if ($rule->hasOpenBackfillCeiling()) {
            return 0.0;
        }
        $entries = $this->candidates->countEntriesPassed(
            $rule->getMatchedUpToEntryId(),
            $rule->getBackfillCeilingEntryId(),
        );

        return 0 === $entries['total'] ? 0.0 : (float) ($entries['passed'] / $entries['total']);
    }

    /**
     * @param list<Rule> $rules
     *
     * @return array<int, float> by rule id, matching rules only
     */
    public function findShares(array $rules): array
    {
        $shares = [];
        foreach ($rules as $rule) {
            $share = $this->findShare($rule);
            if (null !== $share) {
                $shares[$rule->requireId()] = $share;
            }
        }

        return $shares;
    }
}
