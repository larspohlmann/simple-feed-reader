<?php

declare(strict_types=1);

namespace App\Service\Content\LinkCard;

use App\Service\Content\Chapter\EmbedDetailsSource\EmbedDetailsSourceInterface;
use App\Service\Content\Chapter\EmbedDetailsSource\YouTubePlayerDetailsSource;
use App\Service\Content\Chapter\Exception\EmbedDescriptionUnreachableException;
use App\Service\Content\Chapter\Model\ChapteredEmbed;
use App\Service\Content\Chapter\Model\EmbedAddressModel;
use App\Service\Content\Chapter\Model\EmbedDescriptionModel;
use App\Service\Content\Reader\Media\EmbedProviders;
use App\Service\Content\Reader\Media\MediaMarkup;
use App\Service\Content\Reader\Model\ExtractionResultModel;
use App\Service\Foundation\Sanitize\EntrySanitizer;
use App\Service\Foundation\Text\Support\LinkedPlainText;
use App\Service\Foundation\Url\Support\YouTubeUrl;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/** A player page as an article: the provider's player, with what YouTube or else the stored card tells about it. */
final readonly class PlayerArticles
{
    public function __construct(
        private EmbedProviders $embeds,
        private MediaMarkup $markup,
        private EntrySanitizer $sanitizer,
        private SharedLinkWriter $linkWriter,
        #[Autowire(service: YouTubePlayerDetailsSource::class)]
        private EmbedDetailsSourceInterface $videoDetails,
    ) {
    }

    /** Null when no provider plays the page. */
    public function findArticle(string $url): ?ExtractionResultModel
    {
        $target = $this->embeds->resolve($url);
        if ($target === null) {
            return null;
        }
        $video = $this->findVideo($url);
        $card = $this->linkWriter->existing($url)?->preview();
        $description = self::pickText($video?->description, $card?->description);
        $contentHtml = $this->markup->embedLinkHtml($target) . LinkedPlainText::asHtml($description ?? '');

        return ExtractionResultModel::ok(
            url: $url,
            title: self::pickText($video?->title, $card?->title) ?? $target->label,
            byline: null,
            siteName: self::pickText($video?->channel, $card?->siteName),
            contentHtml: (string) $this->sanitizer->sanitize($contentHtml),
            excerpt: $description,
        )->withPublishedAt($video?->publishedAt);
    }

    private function findVideo(string $url): ?EmbedDescriptionModel
    {
        $video = YouTubeUrl::video($url);
        if ($video === null) {
            return null;
        }
        try {
            return $this->videoDetails->fetchDescription(new EmbedAddressModel(ChapteredEmbed::YouTube, $video->id));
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
