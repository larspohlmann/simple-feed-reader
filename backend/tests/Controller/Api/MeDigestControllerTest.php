<?php

declare(strict_types=1);

namespace App\Tests\Controller\Api;

use App\Entity\User;
use App\Enum\DigestImageDelivery;
use App\Tests\Support\ApiTestCase;
use App\Tests\Support\StoredUserSettings;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;

/** Includes first-enable seeding: an account's first digest covers only entries that arrive after it opts in. */
final class MeDigestControllerTest extends ApiTestCase
{
    public function testTheDigestConfigurationCanBeUpdated(): void
    {
        $client = static::createClient();
        $user = $this->factory()->create('digest-update@example.test');
        $this->authenticate($client, $user);

        $client->request(
            'PATCH',
            '/api/me/digest',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode(
                [
                    'enabled' => true,
                    'cadence' => 'weekly',
                    'sendHour' => 9,
                    'weekday' => 3,
                    'format' => 'html',
                    'imageDelivery' => 'linked',
                ],
                \JSON_THROW_ON_ERROR,
            ),
        );

        self::assertResponseIsSuccessful();
        $preferences = $this->payload($client)['preferences'];
        self::assertIsArray($preferences);
        self::assertSame(
            [
                'enabled' => true,
                'cadence' => 'weekly',
                'format' => 'html',
                'imageDelivery' => 'linked',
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

        $client->request(
            'PATCH',
            '/api/me/digest',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode(
                [
                    'enabled' => true,
                    'cadence' => 'daily',
                    'sendHour' => 0,
                    'weekday' => 1,
                    'format' => 'html',
                    'imageDelivery' => 'embedded',
                ],
                \JSON_THROW_ON_ERROR,
            ),
        );
        self::assertResponseIsSuccessful();

        $client->request(
            'PATCH',
            '/api/me/digest',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode(
                [
                    'enabled' => true,
                    'cadence' => 'daily',
                    'sendHour' => 23,
                    'weekday' => 1,
                    'format' => 'html',
                    'imageDelivery' => 'embedded',
                ],
                \JSON_THROW_ON_ERROR,
            ),
        );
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

        $client->request(
            'PATCH',
            '/api/me/digest',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode(
                [
                    'enabled' => true,
                    'cadence' => 'daily',
                    'sendHour' => -1,
                    'weekday' => 1,
                    'format' => 'html',
                    'imageDelivery' => 'embedded',
                ],
                \JSON_THROW_ON_ERROR,
            ),
        );

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertStringStartsWith(
            'application/problem+json',
            (string) $client->getResponse()->headers->get('Content-Type'),
        );
    }

    public function testAnOutOfRangeSendHourIsRejected(): void
    {
        $client = static::createClient();
        $this->signIn($client, 'digest-bad-hour@example.test');

        $client->request(
            'PATCH',
            '/api/me/digest',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode(
                [
                    'enabled' => true,
                    'cadence' => 'weekly',
                    'sendHour' => 30,
                    'weekday' => 3,
                    'format' => 'html',
                    'imageDelivery' => 'embedded',
                ],
                \JSON_THROW_ON_ERROR,
            ),
        );

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertStringStartsWith(
            'application/problem+json',
            (string) $client->getResponse()->headers->get('Content-Type'),
        );
    }

    public function testTheHighestValidWeekdayIsAccepted(): void
    {
        $client = static::createClient();
        $this->signIn($client, 'digest-weekday-boundary@example.test');

        $client->request(
            'PATCH',
            '/api/me/digest',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode(
                [
                    'enabled' => true,
                    'cadence' => 'weekly',
                    'sendHour' => 9,
                    'weekday' => 7,
                    'format' => 'html',
                    'imageDelivery' => 'embedded',
                ],
                \JSON_THROW_ON_ERROR,
            ),
        );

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

        $client->request(
            'PATCH',
            '/api/me/digest',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode(
                [
                    'enabled' => true,
                    'cadence' => 'weekly',
                    'sendHour' => 9,
                    'weekday' => 8,
                    'format' => 'html',
                    'imageDelivery' => 'embedded',
                ],
                \JSON_THROW_ON_ERROR,
            ),
        );

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertStringStartsWith(
            'application/problem+json',
            (string) $client->getResponse()->headers->get('Content-Type'),
        );
    }

    public function testAWeekdayBelowTheValidRangeIsRejected(): void
    {
        $client = static::createClient();
        $this->signIn($client, 'digest-weekday-zero@example.test');

        $client->request(
            'PATCH',
            '/api/me/digest',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode(
                [
                    'enabled' => true,
                    'cadence' => 'weekly',
                    'sendHour' => 9,
                    'weekday' => 0,
                    'format' => 'html',
                    'imageDelivery' => 'embedded',
                ],
                \JSON_THROW_ON_ERROR,
            ),
        );

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertStringStartsWith(
            'application/problem+json',
            (string) $client->getResponse()->headers->get('Content-Type'),
        );
    }

    public function testAnUnknownCadenceIsRejected(): void
    {
        $client = static::createClient();
        $this->signIn($client, 'digest-bad-cadence@example.test');

        $client->request(
            'PATCH',
            '/api/me/digest',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode(
                [
                    'enabled' => true,
                    'cadence' => 'hourly',
                    'sendHour' => 9,
                    'weekday' => 3,
                    'format' => 'html',
                    'imageDelivery' => 'embedded',
                ],
                \JSON_THROW_ON_ERROR,
            ),
        );

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertStringStartsWith(
            'application/problem+json',
            (string) $client->getResponse()->headers->get('Content-Type'),
        );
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
        $configuration = ['enabled' => true, 'cadence' => 'daily', 'sendHour' => 8, 'weekday' => 1, 'format' => 'html'];

        $client->request(
            'PATCH',
            '/api/me/digest',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode([...$configuration, ...$imageDelivery], \JSON_THROW_ON_ERROR),
        );

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertStringStartsWith(
            'application/problem+json',
            (string) $client->getResponse()->headers->get('Content-Type'),
        );
    }

    public function testFirstEnableSeedsDigestLastSentAt(): void
    {
        $client = static::createClient();
        $user = $this->factory()->create('digest-first-enable@example.test');
        $this->authenticate($client, $user);

        self::assertNull(StoredUserSettings::digest($this->entityManager(), $user)->getLastSentAt());

        $client->request(
            'PATCH',
            '/api/me/digest',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode(
                [
                    'enabled' => true,
                    'cadence' => 'daily',
                    'sendHour' => 8,
                    'weekday' => 1,
                    'format' => 'html',
                    'imageDelivery' => 'embedded',
                ],
                \JSON_THROW_ON_ERROR,
            ),
        );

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

        $client->request(
            'PATCH',
            '/api/me/digest',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode(
                [
                    'enabled' => true,
                    'cadence' => 'daily',
                    'sendHour' => 8,
                    'weekday' => 1,
                    'format' => 'html',
                    'imageDelivery' => 'embedded',
                ],
                \JSON_THROW_ON_ERROR,
            ),
        );
        self::assertResponseIsSuccessful();

        $this->entityManager()->clear();
        $afterFirstEnable = $this->users()->find($user->getId());
        self::assertInstanceOf(User::class, $afterFirstEnable);
        $seededAt = StoredUserSettings::digest($this->entityManager(), $afterFirstEnable)->getLastSentAt();
        self::assertNotNull($seededAt);

        $client->request(
            'PATCH',
            '/api/me/digest',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode(
                [
                    'enabled' => true,
                    'cadence' => 'weekly',
                    'sendHour' => 10,
                    'weekday' => 5,
                    'format' => 'html',
                    'imageDelivery' => 'embedded',
                ],
                \JSON_THROW_ON_ERROR,
            ),
        );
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

        $client->request(
            'PATCH',
            '/api/me/digest',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode(
                [
                    'enabled' => true,
                    'cadence' => 'daily',
                    'sendHour' => 8,
                    'weekday' => 1,
                    'format' => 'html',
                    'imageDelivery' => 'embedded',
                ],
                \JSON_THROW_ON_ERROR,
            ),
        );
        self::assertResponseIsSuccessful();

        $this->entityManager()->clear();
        $afterEnable = $this->users()->find($user->getId());
        self::assertInstanceOf(User::class, $afterEnable);
        $seededAt = StoredUserSettings::digest($this->entityManager(), $afterEnable)->getLastSentAt();
        self::assertNotNull($seededAt);

        $client->request(
            'PATCH',
            '/api/me/digest',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode(
                [
                    'enabled' => false,
                    'cadence' => 'daily',
                    'sendHour' => 8,
                    'weekday' => 1,
                    'format' => 'html',
                    'imageDelivery' => 'embedded',
                ],
                \JSON_THROW_ON_ERROR,
            ),
        );
        self::assertResponseIsSuccessful();

        $client->request(
            'PATCH',
            '/api/me/digest',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode(
                [
                    'enabled' => true,
                    'cadence' => 'daily',
                    'sendHour' => 8,
                    'weekday' => 1,
                    'format' => 'html',
                    'imageDelivery' => 'embedded',
                ],
                \JSON_THROW_ON_ERROR,
            ),
        );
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

        $client->request(
            'PATCH',
            '/api/me/digest',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode(
                [
                    'enabled' => true,
                    'cadence' => 'daily',
                    'sendHour' => 8,
                    'weekday' => 1,
                    'format' => 'html',
                    'imageDelivery' => 'embedded',
                ],
                \JSON_THROW_ON_ERROR,
            ),
        );

        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
    }
}
