<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Service\Library\Rule\RuleActionHandler\RuleActionHandlerInterface;

final class RecordingRuleActionHandler implements RuleActionHandlerInterface
{
    /** @var list<list<mixed>> the method and its arguments, call by call */
    public array $calls = [];

    /** @param list<int> $withdrawnIds */
    public function __construct(private readonly int $storedCount = 0, private readonly array $withdrawnIds = [])
    {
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

    public function forgetEntries(array $entryIds): void
    {
        $this->calls[] = ['forgetEntries', $entryIds];
    }

    public function forgetFeeds(int $userId, array $feedIds): void
    {
        $this->calls[] = ['forgetFeeds', $userId, $feedIds];
    }
}
