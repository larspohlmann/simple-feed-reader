<?php

declare(strict_types=1);

namespace App\Dto\Me;

use App\Enum\DigestCadence;
use App\Enum\DigestFormat;
use App\Enum\DigestImageDelivery;
use App\Http\FullReplacePayload;
use App\Service\Outbound\Mail\Digest\Model\DigestConfigurationModel;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * The whole digest configuration in one write. No field has a default: a value that falls back quietly cannot be
 * told from one the user set. The controller maps it with {@see FullReplacePayload::CONTEXT}, or a missing
 * `imageBaseUrl` reads as null.
 */
final readonly class UpdateDigestRequest
{
    public function __construct(
        public bool $enabled,
        public DigestCadence $cadence,
        #[Assert\Range(min: 0, max: 23)]
        public int $sendHour,
        #[Assert\Range(min: 1, max: 7)]
        public int $weekday,
        public DigestFormat $format,
        public DigestImageDelivery $imageDelivery,
        #[Assert\Url(requireTld: false)]
        #[Assert\Length(max: 255)]
        public ?string $imageBaseUrl,
    ) {
    }

    public function toConfiguration(): DigestConfigurationModel
    {
        return new DigestConfigurationModel(
            enabled: $this->enabled,
            cadence: $this->cadence,
            sendHour: $this->sendHour,
            weekday: $this->weekday,
            format: $this->format,
            imageDelivery: $this->imageDelivery,
            imageBaseUrl: $this->normalizeImageBaseUrl(),
        );
    }

    private function normalizeImageBaseUrl(): ?string
    {
        $imageBaseUrl = rtrim((string) $this->imageBaseUrl, '/');

        return '' === $imageBaseUrl ? null : $imageBaseUrl;
    }
}
