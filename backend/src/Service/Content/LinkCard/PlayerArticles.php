<?php

declare(strict_types=1);

namespace App\Service\Content\LinkCard;

use App\Service\Content\Chapter\EmbedDetails;
use App\Service\Content\Chapter\Exception\EmbedDescriptionUnreachableException;
use App\Service\Content\Chapter\Model\EmbedDetailsModel;
use App\Service\Content\Reader\Media\EmbedProviders;
use App\Service\Content\Reader\Media\MediaMarkup;
use App\Service\Content\Reader\Media\Model\EmbedTargetModel;
use App\Service\Content\Reader\Model\ExtractionResultModel;
use App\Service\Content\Reader\Model\PagePreviewModel;
use App\Service\Foundation\Sanitize\EntrySanitizer;
use App\Service\Foundation\Text\Support\LinkedPlainText;
use App\Service\Outbound\Fetch\Support\HostKey;

/** A player page as an article: the provider's player, with what the provider or else the stored card tells about it. */
final readonly class PlayerArticles
{
    public function __construct(
        private EmbedProviders $embeds,
        private MediaMarkup $markup,
        private EntrySanitizer $sanitizer,
        private SharedLinkWriter $linkWriter,
        private EmbedDetails $embedDetails,
    ) {
    }

    /** Null when no provider plays the page. */
    public function findArticle(string $url): ?ExtractionResultModel
    {
        $target = $this->embeds->resolve($url);
        if ($target === null) {
            return null;
        }
        $details = $this->findDetails($target);
        $card = $this->linkWriter->existing($url)?->preview();
        $description = self::pickText($details?->description, $card?->description);
        $title = self::pickText($details?->title, $card?->title) ?? $target->label;
        $siteName = self::pickText($details?->channel, $card?->siteName) ?? HostKey::forUrl($url);
        $contentHtml = $this->markup->embedLinkHtml($target) . LinkedPlainText::asHtml($description ?? '');

        return ExtractionResultModel::ok(
            url: $url,
            title: $title,
            byline: null,
            siteName: $siteName,
            contentHtml: (string) $this->sanitizer->sanitize($contentHtml),
            excerpt: $description,
            preview: new PagePreviewModel(
                url: $url,
                title: $title,
                description: $description,
                imageUrl: $target->posterUrl ?? $details?->artworkUrl,
                siteName: $siteName,
                language: null,
            ),
        )->withPublishedAt($details?->publishedAt);
    }

    private function findDetails(EmbedTargetModel $target): ?EmbedDetailsModel
    {
        if ($target->details === null) {
            return null;
        }
        try {
            return $this->embedDetails->fetchDetails($target->details);
        } catch (EmbedDescriptionUnreachableException) {
            return null;
        }
    }

    private static function pickText(?string ...$candidates): ?string
    {
        return array_find(
            array_map(static fn (?string $candidate): string => trim($candidate ?? ''), $candidates),
            static fn (string $candidate): bool => $candidate !== '',
        );
    }
}
