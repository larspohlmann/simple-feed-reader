<?php

declare(strict_types=1);

namespace App\Service\Library\Rule;

use App\Repository\Exception\RecordNotFoundException;
use App\Repository\RuleDigestRepository;
use App\Repository\RuleRepository;

final readonly class RuleDigestInclusion
{
    public function __construct(
        private RuleDigestRepository $digestRules,
        private RuleRepository $rules,
    ) {
    }

    /** @throws RecordNotFoundException */
    public function change(int $userId, int $ruleId, bool $includeInDigest): void
    {
        if ($this->digestRules->changeDigestInclusion($userId, $ruleId, $includeInDigest) === 0) {
            $this->rules->requireOneForUser($userId, $ruleId);
        }
    }
}
