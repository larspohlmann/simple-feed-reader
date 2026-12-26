<?php

declare(strict_types=1);

namespace App\Service\Outbound\Mail\Digest;

use App\Service\Outbound\Mail\Digest\Model\DigestEntryModel;
use App\Service\Outbound\Mail\Digest\Model\DigestGroupModel;
use App\Service\Outbound\Mail\Digest\Model\DigestImageSetModel;
use App\Service\Outbound\Mail\Digest\Model\DigestModel;
use App\Service\Outbound\Mail\Digest\Model\DigestPartModel;
use Psr\Clock\ClockInterface;
use Twig\Environment;

/** Shapes a DigestModel into the context of templates/emails/digest/, which own the markup and styles. */
final readonly class DigestHtmlRenderer
{
    public const string LOGO_CID = 'digestlogo';

    public function __construct(
        private Environment $twig,
        private DigestLinkBuilder $links,
        private ClockInterface $clock,
    ) {
    }

    public function render(DigestModel $model, DigestImageSetModel $images, string $locale): string
    {
        $dateFormatter = new \IntlDateFormatter($locale, \IntlDateFormatter::MEDIUM, \IntlDateFormatter::SHORT, 'UTC');
        $part = fn (DigestPartModel $part): array => $this->part($part, $images, $dateFormatter);

        return $this->twig->render('emails/digest/digest.html.twig', [
            'locale' => $locale,
            'today' => $this->today($locale),
            'totalCount' => $model->totalCount,
            'logoCid' => self::LOGO_CID,
            'openReaderUrl' => $model->openReaderUrl,
            'settingsUrl' => $this->links->settingsUrl(),
            'parts' => array_map($part, $model->parts),
        ]);
    }

    /** @return array<string, mixed> */
    private function part(
        DigestPartModel $part,
        DigestImageSetModel $images,
        \IntlDateFormatter $dateFormatter,
    ): array {
        $group = fn (DigestGroupModel $group): array => $this->group($group, $images, $dateFormatter);

        return [
            'titleKey' => $part->titleKey,
            'groups' => array_map($group, $part->groups),
        ];
    }

    /** @return array<string, mixed> */
    private function group(
        DigestGroupModel $group,
        DigestImageSetModel $images,
        \IntlDateFormatter $dateFormatter,
    ): array {
        $card = fn (DigestEntryModel $card): array => $this->card($card, $images, $dateFormatter);

        return [
            'title' => $group->title,
            'totalCount' => $group->totalCount,
            'remaining' => $group->countRemaining(),
            'moreUrl' => $group->moreUrl,
            'cards' => array_map($card, $group->entries),
        ];
    }

    /** @return array<string, mixed> */
    private function card(DigestEntryModel $card, DigestImageSetModel $images, \IntlDateFormatter $dateFormatter): array
    {
        return [
            'title' => $card->headline(),
            'feedName' => $card->feedName,
            'shortDescription' => $card->shortDescription,
            'url' => $card->url,
            'when' => $this->when($card->publishedAt, $dateFormatter),
            'imageCid' => $images->findCid($card->imageUrl),
            'faviconCid' => $images->findCid($card->faviconUrl),
        ];
    }

    private function today(string $locale): string
    {
        $formatter = new \IntlDateFormatter($locale, \IntlDateFormatter::FULL, \IntlDateFormatter::NONE, 'UTC');

        return (string) $formatter->format($this->clock->now());
    }

    private function when(?\DateTimeImmutable $publishedAt, \IntlDateFormatter $dateFormatter): string
    {
        return $publishedAt === null ? '' : (string) $dateFormatter->format($publishedAt);
    }
}
