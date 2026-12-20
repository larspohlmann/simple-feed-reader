<?php

declare(strict_types=1);

namespace App\Tests\Service\Social\Media;

use App\Service\Social\Media\MediaUploadMemory;
use App\Tests\Support\AssignsEntityIds;
use App\Tests\Support\SocialAccounts;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

final class MediaUploadMemoryTest extends TestCase
{
    use AssignsEntityIds;

    public function testASecondCallReusesTheReference(): void
    {
        $memory = new MediaUploadMemory(new ArrayAdapter());
        $account = self::withId(SocialAccounts::bluesky(), 3);
        $uploads = 0;
        $upload = static function () use (&$uploads): array {
            ++$uploads;

            return ['id' => 'm1'];
        };

        $first = $memory->ensureUploaded($account, 'abc', $upload, 600);
        $second = $memory->ensureUploaded($account, 'abc', $upload, 600);

        self::assertSame(['id' => 'm1'], $first);
        self::assertSame($first, $second);
        self::assertSame(1, $uploads);
    }

    public function testAFailedUploadIsTriedAgain(): void
    {
        $memory = new MediaUploadMemory(new ArrayAdapter());
        $account = self::withId(SocialAccounts::bluesky(), 3);
        $uploadKey = 'abc';

        try {
            $failing = static fn (): array => throw new \RuntimeException('down');
            $memory->ensureUploaded($account, $uploadKey, $failing, 600);
            self::fail('The upload failure should have propagated.');
        } catch (\RuntimeException) {
        }

        $retried = $memory->ensureUploaded($account, $uploadKey, static fn (): array => ['id' => 'm2'], 600);

        self::assertSame(['id' => 'm2'], $retried);
    }

    public function testAReferenceIsKeptOnlyAsLongAsTheNetworkKeepsIt(): void
    {
        $cache = new ArrayAdapter();
        $memory = new MediaUploadMemory($cache);
        $account = self::withId(SocialAccounts::bluesky(), 3);

        $memory->ensureUploaded($account, 'abc', static fn (): array => ['id' => 'one'], 1);
        $memory->ensureUploaded($account, 'def', static fn (): array => ['id' => 'two'], 3600);

        $short = $cache->getItem('3.' . hash('xxh128', 'abc'))->getMetadata()['expiry'];
        $long = $cache->getItem('3.' . hash('xxh128', 'def'))->getMetadata()['expiry'];
        self::assertIsFloat($short);
        self::assertIsFloat($long);
        self::assertLessThan(10, $short - microtime(true));
        self::assertGreaterThan(3000, $long - microtime(true));
    }

    public function testAnotherAccountUploadsItsOwn(): void
    {
        $memory = new MediaUploadMemory(new ArrayAdapter());
        $uploadKey = 'abc';

        $first = self::withId(SocialAccounts::bluesky(), 3);
        $second = self::withId(SocialAccounts::bluesky(), 4);

        $memory->ensureUploaded($first, $uploadKey, static fn (): array => ['id' => 'one'], 600);
        $other = $memory->ensureUploaded($second, $uploadKey, static fn (): array => ['id' => 'two'], 600);

        self::assertSame(['id' => 'two'], $other);
    }

    public function testAnotherImageUploadsItsOwn(): void
    {
        $memory = new MediaUploadMemory(new ArrayAdapter());
        $account = self::withId(SocialAccounts::bluesky(), 3);

        $memory->ensureUploaded($account, 'abc', static fn (): array => ['id' => 'one'], 600);
        $other = $memory->ensureUploaded($account, 'def', static fn (): array => ['id' => 'two'], 600);

        self::assertSame(['id' => 'two'], $other);
    }

    public function testAForgottenReferenceIsUploadedAgain(): void
    {
        $memory = new MediaUploadMemory(new ArrayAdapter());
        $account = self::withId(SocialAccounts::bluesky(), 3);

        $memory->ensureUploaded($account, 'abc', static fn (): array => ['id' => 'one'], 600);
        $memory->forget($account, 'abc');
        $again = $memory->ensureUploaded($account, 'abc', static fn (): array => ['id' => 'two'], 600);

        self::assertSame(['id' => 'two'], $again);
    }
}
