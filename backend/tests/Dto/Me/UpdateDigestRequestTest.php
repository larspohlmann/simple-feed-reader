<?php

declare(strict_types=1);

namespace App\Tests\Dto\Me;

use App\Dto\Me\UpdateDigestRequest;
use App\Enum\DigestCadence;
use App\Enum\DigestFormat;
use App\Enum\DigestImageDelivery;
use PHPUnit\Framework\TestCase;

final class UpdateDigestRequestTest extends TestCase
{
    public function testToConfigurationCarriesEverySetting(): void
    {
        $request = new UpdateDigestRequest(
            true,
            DigestCadence::Weekly,
            7,
            3,
            DigestFormat::Text,
            DigestImageDelivery::Linked,
        );
        $configuration = $request->toConfiguration();

        self::assertSame(
            [
                'enabled' => true,
                'cadence' => DigestCadence::Weekly,
                'sendHour' => 7,
                'weekday' => 3,
                'format' => DigestFormat::Text,
                'imageDelivery' => DigestImageDelivery::Linked,
            ],
            get_object_vars($configuration),
        );
    }
}
