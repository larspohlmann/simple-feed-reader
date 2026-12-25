<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Service\Library\Rule\RuleActionHandler\RuleActionHandlerInterface;

final class RecordingRuleActionHandler implements RuleActionHandlerInterface
{
    /** @var list<list<mixed>> the method and its arguments, call by call */
    public array $calls = [];

    /**
     * @param list<int> $withdrawnIds
     * @param array<int, int> $countsByRule
     */
    public function __construct(
        private readonly int $storedCount = 0,
        private readonly array $withdrawnIds = [],
        private readonly array $countsByRule = [],
        private readonly bool $resultPerRule = false,
    ) {
    }

    public function hasResultPerRule(): bool
    {
        return $this->resultPerRule;
    }

    public function apply(array $matches): int
    {
        $this->calls[] = ['apply', $matches];

        return $this->storedCount;
    }

    public function withdraw(int $ruleId, array $keptFeedIds): array
    {
        $this->calls[] = ['withdraw', $ruleId, $keptFeedIds];

        return $this->withdrawnIds;
    }

    public function release(int $ruleId): array
    {
        $this->calls[] = ['release', $ruleId];

        return $this->withdrawnIds;
    }

    public function forgetEntries(array $entryIds): void
    {
        $this->calls[] = ['forgetEntries', $entryIds];
    }

    public function forgetFeeds(int $userId, array $feedIds): void
    {
        $this->calls[] = ['forgetFeeds', $userId, $feedIds];
    }

    public function countByRule(int $userId): array
    {
        $this->calls[] = ['countByRule', $userId];

        return $this->countsByRule;
    }
}
