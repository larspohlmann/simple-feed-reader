<?php

declare(strict_types=1);

namespace App\Service\Operations\Backup\Dto\BackupLine;

use App\Enum\FeedLanguage;
use App\Enum\SourceFormat;
use App\Service\Operations\Backup\Dto\RestoreGate\RestoreGateInterface;
use App\Service\Operations\Backup\Exception\InvalidBackupException;
use App\Service\Operations\Backup\Support\PrivateFeedRefusal;
use App\Service\Operations\Backup\Support\SavedFeedRefusal;
use App\Service\Social\Social\Model\ExportedSubscriptionModel;

/**
 * One feed the account (or another account sharing it) subscribes to.
 */
final readonly class FeedLine implements BackupLineInterface, RestoreGateInterface
{
    public function __construct(
        public string $url,
        public ?string $siteUrl,
        public ?string $title,
        public ?string $description,
        public ?string $faviconUrl,
        public ?string $imageUrl,
        public string $sourceFormat,
        public ?FeedLanguage $language = null,
    ) {
    }

    public static function fromSubscription(ExportedSubscriptionModel $exported): self
    {
        $feed = $exported->subscription->getFeed();

        return new self(
            url: $exported->feedUrl,
            siteUrl: $feed->getSiteUrl(),
            title: $feed->getTitle(),
            description: $feed->getDescription(),
            faviconUrl: $feed->getFaviconUrl(),
            imageUrl: $feed->getImageUrl(),
            sourceFormat: $exported->feedSourceFormat,
            language: $feed->getLanguage(),
        );
    }

    #[\Override]
    #[\NoDiscard]
    public function requireRestorable(): static
    {
        PrivateFeedRefusal::throwIfPrivateFeed($this->url, $this->sourceFormat);
        SavedFeedRefusal::throwIfMixedFeed($this->url, $this->sourceFormat);

        return $this;
    }

    /**
     * @param array<string, mixed> $decoded
     *
     * @return array<string, mixed>
     */
    public static function resolveWire(array $decoded): array
    {
        $sourceFormat = $decoded['sourceFormat'] ?? null;
        if (!\is_string($sourceFormat) || !SourceFormat::carriesFeedLanguage($sourceFormat)) {
            return [...$decoded, 'language' => null];
        }
        $language = $decoded['language'] ?? null;
        if (null !== $language && !\is_string($language)) {
            throw new InvalidBackupException('Field "language" is not a string.');
        }

        return [...$decoded, 'language' => null === $language ? null : FeedLanguage::tryFrom($language)?->value];
    }
}
