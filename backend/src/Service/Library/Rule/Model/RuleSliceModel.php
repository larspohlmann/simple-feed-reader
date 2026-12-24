<?php

declare(strict_types=1);

namespace App\Service\Library\Rule\Model;

use App\Enum\RuleConditionKind;

final readonly class RuleSliceModel
{
    /** @param list<int>|null $feedIds */
    public function __construct(
        public int $userId,
        public RuleConditionKind $kind,
        public ?string $prefilterFragment,
        public int $afterEntryId,
        public int $upToEntryId,
        public ?array $feedIds,
    ) {
    }

    public static function forTerm(RuleModel $rule, int $afterEntryId, int $upToEntryId): self
    {
        return new self(
            $rule->userId,
            $rule->kind,
            $rule->findPrefilterFragment(),
            $afterEntryId,
            $upToEntryId,
            $rule->feedIds,
        );
    }
}
