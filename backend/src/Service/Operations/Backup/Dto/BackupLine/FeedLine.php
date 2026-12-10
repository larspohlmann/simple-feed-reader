<?php

declare(strict_types=1);

namespace App\Service\Operations\Backup\Dto\BackupLine;

use App\Enum\FeedLanguage;
use App\Enum\SourceFormat;
use App\Service\Operations\Backup\Dto\RestoreGate\RestoreGateInterface;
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
    public function requireRestorable(): static
    {
        PrivateFeedRefusal::throwIfPrivateFeed($this->url, $this->sourceFormat);
        SavedFeedRefusal::throwIfMixedFeed($this->url, $this->sourceFormat);

        return SourceFormat::carriesFeedLanguage($this->sourceFormat) ? $this : clone($this, ['language' => null]);
    }
}
