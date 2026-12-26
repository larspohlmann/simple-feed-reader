<?php

declare(strict_types=1);

namespace App\Tests\Dto\Me;

use App\Dto\Me\UpdateDigestRequest;
use App\Enum\DigestCadence;
use App\Enum\DigestFormat;
use App\Enum\DigestImageDelivery;
use PHPUnit\Framework\Attributes\DataProvider;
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
            'https://images.example.com',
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
                'imageBaseUrl' => 'https://images.example.com',
            ],
            get_object_vars($configuration),
        );
    }

    /** @return iterable<string, array{?string, ?string}> */
    public static function submittedImageBaseUrls(): iterable
    {
        yield 'trailing slashes' => ['https://images.example.com/reader//', 'https://images.example.com/reader'];
        yield 'empty' => ['', null];
        yield 'null' => [null, null];
    }

    #[DataProvider('submittedImageBaseUrls')]
    public function testToConfigurationNormalisesTheImageBaseUrl(?string $submitted, ?string $configured): void
    {
        $request = new UpdateDigestRequest(
            true,
            DigestCadence::Daily,
            8,
            1,
            DigestFormat::Html,
            DigestImageDelivery::Linked,
            $submitted,
        );

        self::assertSame($configured, $request->toConfiguration()->imageBaseUrl);
    }
}
