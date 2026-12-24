<?php

declare(strict_types=1);

namespace App\Service\Library\Rule\Model;

use App\Exception\InvalidSelectionException;

/** The feeds a user picks for a rule. A rule with no feed left only comes about by itself, so it is no valid choice. */
final readonly class RuleFeedsModel
{
    /**
     * @param list<int> $subscriptionIds
     *
     * @throws InvalidSelectionException when a restriction names no feed, or a rule on all feeds names some
     */
    public function __construct(public bool $allFeeds, public array $subscriptionIds)
    {
        if ($allFeeds && [] !== $subscriptionIds) {
            throw new InvalidSelectionException('subscriptionIds must be empty when allFeeds is true.');
        }
        if (!$allFeeds && [] === $subscriptionIds) {
            throw new InvalidSelectionException('subscriptionIds must name a feed when allFeeds is false.');
        }
    }
}
