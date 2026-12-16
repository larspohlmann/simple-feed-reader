<?php

declare(strict_types=1);

namespace App\Service\Content\Chapter\EmbedDetailsSource;

use App\Service\Content\Chapter\Exception\EmbedDescriptionUnreachableException;
use App\Service\Content\Chapter\GuardedDescriptionRequest;
use App\Service\Content\Chapter\Model\ChapteredEmbed;
use App\Service\Content\Chapter\Model\EmbedAddressModel;
use App\Service\Content\Chapter\Model\EmbedDescriptionModel;
use App\Service\Outbound\Fetch\Exception\DirectRouteUnavailableException;
use App\Service\Outbound\Fetch\Model\ApiRequestModel;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/** Reads a video's title, length, description, channel and date from YouTube's player endpoint, which needs no key. */
#[AsTaggedItem(index: ChapteredEmbed::YouTube->value)]
final readonly class YouTubePlayerDetailsSource implements EmbedDetailsSourceInterface
{
    private const string PLAYER = 'https://www.youtube.com/youtubei/v1/player?prettyPrint=false';
    private const string CLIENT_VERSION = '2.20241001.00.00';

    public function __construct(private GuardedDescriptionRequest $request, private LoggerInterface $logger)
    {
    }

    public function fetchDescription(EmbedAddressModel $embed): EmbedDescriptionModel
    {
        $player = $this->fetchPlayer($embed);
        $video = self::readVideoDetails($player) ?? [];
        $title = $video['title'] ?? null;
        $description = $video['shortDescription'] ?? null;
        $channel = $video['author'] ?? null;

        return new EmbedDescriptionModel(
            \is_string($title) && $title !== '' ? $title : null,
            self::parseSeconds($video['lengthSeconds'] ?? null),
            \is_string($description) ? $description : '',
            null,
            \is_string($channel) && $channel !== '' ? $channel : null,
            self::parsePublishedAt($player),
        );
    }

    /** @return array<mixed> */
    private function fetchPlayer(EmbedAddressModel $embed): array
    {
        $request = self::buildPlayerRequest($embed);
        $player = $this->request->fetchAnswer($request, $embed);
        if (self::readVideoDetails($player) === null) {
            $player = $this->askedDirectly($request, $embed);
        }
        if (self::readVideoDetails($player) === null) {
            throw EmbedDescriptionUnreachableException::withoutTheVideo($embed);
        }

        return $player;
    }

    /** @return array<mixed> */
    private function askedDirectly(ApiRequestModel $request, EmbedAddressModel $embed): array
    {
        try {
            $player = $this->request->fetchDirectAnswer($request, $embed);
        } catch (DirectRouteUnavailableException) {
            throw EmbedDescriptionUnreachableException::withoutTheVideo($embed);
        }
        $this->logger->info('YouTube walled the proxied player request for {videoId}; asked again directly.', [
            'videoId' => $embed->id,
            'walledAgain' => self::readVideoDetails($player) === null,
        ]);

        return $player;
    }

    private static function buildPlayerRequest(EmbedAddressModel $embed): ApiRequestModel
    {
        return ApiRequestModel::postJson(self::PLAYER, [
            'videoId' => $embed->id,
            'context' => ['client' => ['clientName' => 'WEB', 'clientVersion' => self::CLIENT_VERSION, 'hl' => 'en']],
        ])->changingNothing();
    }

    /**
     * @param array<mixed> $player
     * @return array<mixed>|null
     */
    private static function readVideoDetails(array $player): ?array
    {
        $video = $player['videoDetails'] ?? null;

        return \is_array($video) ? $video : null;
    }

    /** @param array<mixed> $player */
    private static function parsePublishedAt(array $player): ?\DateTimeImmutable
    {
        $microformat = $player['microformat'] ?? null;
        $page = \is_array($microformat) ? $microformat['playerMicroformatRenderer'] ?? null : null;
        $published = \is_array($page) ? $page['publishDate'] ?? null : null;
        $publishedAt = \is_string($published)
            ? \DateTimeImmutable::createFromFormat(\DateTimeInterface::ATOM, $published)
            : false;

        return $publishedAt === false ? null : $publishedAt->setTimezone(new \DateTimeZone('UTC'));
    }

    private static function parseSeconds(mixed $lengthSeconds): ?int
    {
        $digits = \is_int($lengthSeconds) ? (string) $lengthSeconds : $lengthSeconds;
        if (!\is_string($digits) || !ctype_digit($digits)) {
            return null;
        }

        return (int) $digits > 0 ? (int) $digits : null;
    }
}
