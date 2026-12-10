<?php

declare(strict_types=1);

namespace App\Service\Operations\Backup\Dto\BackupLine;

use App\Entity\InclusionSwitches;
use App\Service\Social\Social\Model\ExportedSubscriptionModel;

/**
 * One of the account's subscriptions to a feed, with its tag assignments.
 */
final readonly class SubscriptionLine implements BackupLineInterface
{
    /**
     * @param list<SubscriptionTagReference> $tags
     */
    public function __construct(
        public string $feedUrl,
        public ?string $customTitle,
        public int $position,
        public ?\DateTimeImmutable $markedReadUntil,
        public \DateTimeImmutable $createdAt,
        public array $tags,
        public InclusionSwitches $inclusions,
    ) {
    }

    public static function fromSubscription(ExportedSubscriptionModel $exported): self
    {
        $subscription = $exported->subscription;

        return new self(
            feedUrl: $exported->feedUrl,
            customTitle: $subscription->getCustomTitle(),
            position: $subscription->getPosition(),
            markedReadUntil: $subscription->getMarkedReadUntil(),
            createdAt: $subscription->getCreatedAt(),
            tags: array_map(SubscriptionTagReference::fromSubscriptionTag(...), $subscription->getSubscriptionTags()),
            inclusions: $subscription->getInclusions(),
        );
    }
}
