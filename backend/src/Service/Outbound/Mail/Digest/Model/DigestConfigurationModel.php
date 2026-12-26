<?php

declare(strict_types=1);

namespace App\Service\Outbound\Mail\Digest\Model;

use App\Enum\DigestCadence;
use App\Enum\DigestFormat;
use App\Enum\DigestImageDelivery;

final readonly class DigestConfigurationModel
{
    public function __construct(
        public bool $enabled,
        public DigestCadence $cadence,
        public int $sendHour,
        public int $weekday,
        public DigestFormat $format,
        public DigestImageDelivery $imageDelivery,
        public ?string $imageBaseUrl,
    ) {
    }
}
