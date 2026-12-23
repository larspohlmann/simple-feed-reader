<?php

declare(strict_types=1);

namespace App\Service\Library\Mute\Model;

use App\Exception\InvalidSelectionException;

/** The feeds a user picks for a term. A term with no feed left only comes about by itself, so it is no valid choice. */
final readonly class MutedTermFeedsModel
{
    /**
     * @param list<int> $subscriptionIds
     *
     * @throws InvalidSelectionException when a restriction names no feed, or a term on all feeds names some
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

    public static function all(): self
    {
        return new self(true, []);
    }
}
