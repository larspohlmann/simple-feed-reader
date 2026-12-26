<?php

declare(strict_types=1);

namespace App\Tests\Controller\Api;

use App\Entity\User;
use App\Enum\DigestImageDelivery;
use App\Tests\Support\ApiTestCase;
use App\Tests\Support\StoredUserSettings;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\Response;

/** Includes first-enable seeding: an account's first digest covers only entries that arrive after it opts in. */
final class MeDigestControllerTest extends ApiTestCase
{
    private const array VALID_CONFIGURATION = [
        'enabled' => true,
        'cadence' => 'daily',
        'sendHour' => 8,
        'weekday' => 1,
        'format' => 'html',
        'imageDelivery' => 'embedded',
        'imageBaseUrl' => null,
    ];

    public function testTheDigestConfigurationCanBeUpdated(): void
    {
        $client = static::createClient();
        $user = $this->factory()->create('digest-update@example.test');
        $this->authenticate($client, $user);

        $this->patchDigest($client, [
            'enabled' => true,
            'cadence' => 'weekly',
            'sendHour' => 9,
            'weekday' => 3,
            'format' => 'html',
            'imageDelivery' => 'linked',
            'imageBaseUrl' => null,
        ]);

        self::assertResponseIsSuccessful();
        $preferences = $this->payload($client)['preferences'];
        self::assertIsArray($preferences);
        self::assertSame(
            [
                'enabled' => true,
                'cadence' => 'weekly',
                'format' => 'html',
                'imageDelivery' => 'linked',
                'imageBaseUrl' => null,
                'imageBaseUrlDefault' => 'http://localhost:4200',
                'sendHour' => 9,
                'weekday' => 3,
                'timezone' => 'UTC',
            ],
            $preferences['digest'],
        );

        $this->entityManager()->clear();
        $reloaded = $this->users()->find($user->getId());
        self::assertInstanceOf(User::class, $reloaded);
        $stored = StoredUserSettings::digest($this->entityManager(), $reloaded);
        self::assertTrue($stored->isEnabled());
        self::assertSame(DigestImageDelivery::Linked, $stored->getImageDelivery());
    }

    public function testTheLowestAndHighestValidSendHoursAreAccepted(): void
    {
        $client = static::createClient();
        $this->signIn($client, 'digest-hour-boundary@example.test');

        $this->patchDigest($client, ['sendHour' => 0]);
        self::assertResponseIsSuccessful();

        $this->patchDigest($client, ['sendHour' => 23]);
        self::assertResponseIsSuccessful();
        $preferences = $this->payload($client)['preferences'];
        self::assertIsArray($preferences);
        $digest = $preferences['digest'];
        self::assertIsArray($digest);
        self::assertSame(23, $digest['sendHour']);
    }

    public function testASendHourBelowTheValidRangeIsRejected(): void
    {
        $client = static::createClient();
        $this->signIn($client, 'digest-hour-negative@example.test');

        $this->patchDigest($client, ['sendHour' => -1]);

        $this->assertRejected($client, Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    public function testAnOutOfRangeSendHourIsRejected(): void
    {
        $client = static::createClient();
        $this->signIn($client, 'digest-bad-hour@example.test');

        $this->patchDigest($client, ['sendHour' => 30]);

        $this->assertRejected($client, Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    public function testTheHighestValidWeekdayIsAccepted(): void
    {
        $client = static::createClient();
        $this->signIn($client, 'digest-weekday-boundary@example.test');

        $this->patchDigest($client, ['cadence' => 'weekly', 'weekday' => 7]);

        self::assertResponseIsSuccessful();
        $preferences = $this->payload($client)['preferences'];
        self::assertIsArray($preferences);
        $digest = $preferences['digest'];
        self::assertIsArray($digest);
        self::assertSame(7, $digest['weekday']);
    }

    public function testAnOutOfRangeWeekdayIsRejected(): void
    {
        $client = static::createClient();
        $this->signIn($client, 'digest-bad-weekday@example.test');

        $this->patchDigest($client, ['cadence' => 'weekly', 'weekday' => 8]);

        $this->assertRejected($client, Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    public function testAWeekdayBelowTheValidRangeIsRejected(): void
    {
        $client = static::createClient();
        $this->signIn($client, 'digest-weekday-zero@example.test');

        $this->patchDigest($client, ['cadence' => 'weekly', 'weekday' => 0]);

        $this->assertRejected($client, Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    public function testAnUnknownCadenceIsRejected(): void
    {
        $client = static::createClient();
        $this->signIn($client, 'digest-bad-cadence@example.test');

        $this->patchDigest($client, ['cadence' => 'hourly']);

        $this->assertRejected($client, Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    /** @return iterable<string, array{array<string, string>}> */
    public static function missingOrUnknownImageDeliveries(): iterable
    {
        yield 'absent' => [[]];
        yield 'unknown' => [['imageDelivery' => 'ftp']];
    }

    /** @param array<string, string> $imageDelivery */
    #[DataProvider('missingOrUnknownImageDeliveries')]
    public function testAMissingOrUnknownImageDeliveryIsRejected(array $imageDelivery): void
    {
        $client = static::createClient();
        $this->signIn($client, 'digest-bad-images@example.test');
        $configuration = self::VALID_CONFIGURATION;
        unset($configuration['imageDelivery']);

        $this->sendDigest($client, [...$configuration, ...$imageDelivery]);

        $this->assertRejected($client, Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    /** @return iterable<string, array{?string, ?string}> */
    public static function acceptedImageBaseUrls(): iterable
    {
        $longest = 'https://example.com/' . str_repeat('a', 235);

        yield 'trailing slash' => ['https://images.example.com/reader/', 'https://images.example.com/reader'];
        yield 'host without a top-level domain' => ['http://nas:8080', 'http://nas:8080'];
        yield 'exactly 255 characters' => [$longest, $longest];
        yield 'at sign in the path' => ['https://example.com/@reader', 'https://example.com/@reader'];
        yield 'empty' => ['', null];
        yield 'null' => [null, null];
    }

    #[DataProvider('acceptedImageBaseUrls')]
    public function testTheImageBaseUrlIsStoredAndAnsweredBesideItsDefault(?string $submitted, ?string $stored): void
    {
        $client = static::createClient();
        $user = $this->factory()->create('digest-image-base@example.test');
        $this->authenticate($client, $user);

        $this->patchDigest($client, ['imageBaseUrl' => $submitted]);

        self::assertResponseIsSuccessful();
        $preferences = $this->payload($client)['preferences'];
        self::assertIsArray($preferences);
        $digest = $preferences['digest'];
        self::assertIsArray($digest);
        self::assertSame($stored, $digest['imageBaseUrl']);
        self::assertSame('http://localhost:4200', $digest['imageBaseUrlDefault']);

        $this->entityManager()->clear();
        $reloaded = $this->users()->find($user->getId());
        self::assertInstanceOf(User::class, $reloaded);
        self::assertSame($stored, StoredUserSettings::digest($this->entityManager(), $reloaded)->getImageBaseUrl());
    }

    /** @return iterable<string, array{array<string, string>}> */
    public static function missingOrInvalidImageBaseUrls(): iterable
    {
        yield 'absent' => [[]];
        yield 'no scheme' => [['imageBaseUrl' => 'images.example.com']];
        yield 'ftp' => [['imageBaseUrl' => 'ftp://example.com']];
        yield 'javascript' => [['imageBaseUrl' => 'javascript:alert(1)']];
        yield 'query' => [['imageBaseUrl' => 'https://reader.example/?entry=5']];
        yield 'fragment' => [['imageBaseUrl' => 'https://reader.example/#x']];
        yield 'user and password' => [['imageBaseUrl' => 'https://user:pass@reader.example']];
        yield 'user alone' => [['imageBaseUrl' => 'https://user@reader.example']];
        yield '256 characters' => [['imageBaseUrl' => 'https://example.com/' . str_repeat('a', 236)]];
    }

    /** @param array<string, string> $imageBaseUrl */
    #[DataProvider('missingOrInvalidImageBaseUrls')]
    public function testAMissingOrInvalidImageBaseUrlIsRejected(array $imageBaseUrl): void
    {
        $client = static::createClient();
        $this->signIn($client, 'digest-bad-image-base@example.test');
        $configuration = self::VALID_CONFIGURATION;
        unset($configuration['imageBaseUrl']);

        $this->sendDigest($client, [...$configuration, ...$imageBaseUrl]);

        $this->assertRejected($client, Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    public function testFirstEnableSeedsDigestLastSentAt(): void
    {
        $client = static::createClient();
        $user = $this->factory()->create('digest-first-enable@example.test');
        $this->authenticate($client, $user);

        self::assertNull(StoredUserSettings::digest($this->entityManager(), $user)->getLastSentAt());

        $this->patchDigest($client);

        self::assertResponseIsSuccessful();

        $this->entityManager()->clear();
        $reloaded = $this->users()->find($user->getId());
        self::assertInstanceOf(User::class, $reloaded);
        self::assertNotNull(StoredUserSettings::digest($this->entityManager(), $reloaded)->getLastSentAt());
    }

    public function testASecondEnablingPatchDoesNotMoveDigestLastSentAt(): void
    {
        $client = static::createClient();
        $user = $this->factory()->create('digest-second-enable@example.test');
        $this->authenticate($client, $user);

        $this->patchDigest($client);
        self::assertResponseIsSuccessful();

        $this->entityManager()->clear();
        $afterFirstEnable = $this->users()->find($user->getId());
        self::assertInstanceOf(User::class, $afterFirstEnable);
        $seededAt = StoredUserSettings::digest($this->entityManager(), $afterFirstEnable)->getLastSentAt();
        self::assertNotNull($seededAt);

        $this->patchDigest($client, ['cadence' => 'weekly', 'sendHour' => 10, 'weekday' => 5]);
        self::assertResponseIsSuccessful();

        $this->entityManager()->clear();
        $afterSecondEnable = $this->users()->find($user->getId());
        self::assertInstanceOf(User::class, $afterSecondEnable);
        $lastSentAt = StoredUserSettings::digest($this->entityManager(), $afterSecondEnable)->getLastSentAt();
        self::assertEquals($seededAt, $lastSentAt);
    }

    public function testDisablingThenReenablingDoesNotReseedDigestLastSentAt(): void
    {
        $client = static::createClient();
        $user = $this->factory()->create('digest-reenable@example.test');
        $this->authenticate($client, $user);

        $this->patchDigest($client);
        self::assertResponseIsSuccessful();

        $this->entityManager()->clear();
        $afterEnable = $this->users()->find($user->getId());
        self::assertInstanceOf(User::class, $afterEnable);
        $seededAt = StoredUserSettings::digest($this->entityManager(), $afterEnable)->getLastSentAt();
        self::assertNotNull($seededAt);

        $this->patchDigest($client, ['enabled' => false]);
        self::assertResponseIsSuccessful();

        $this->patchDigest($client);
        self::assertResponseIsSuccessful();

        $this->entityManager()->clear();
        $afterReenable = $this->users()->find($user->getId());
        self::assertInstanceOf(User::class, $afterReenable);
        $lastSentAt = StoredUserSettings::digest($this->entityManager(), $afterReenable)->getLastSentAt();
        self::assertEquals($seededAt, $lastSentAt);
    }

    public function testUpdatingTheDigestRequiresAuthentication(): void
    {
        $client = static::createClient();

        $this->patchDigest($client);

        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
    }

    /** @param array<string, mixed> $changes */
    private function patchDigest(KernelBrowser $client, array $changes = []): void
    {
        $this->sendDigest($client, [...self::VALID_CONFIGURATION, ...$changes]);
    }

    /** @param array<string, mixed> $configuration */
    private function sendDigest(KernelBrowser $client, array $configuration): void
    {
        $client->request(
            'PATCH',
            '/api/me/digest',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode($configuration, \JSON_THROW_ON_ERROR),
        );
    }
}
