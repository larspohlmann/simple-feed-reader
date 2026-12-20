<?php

declare(strict_types=1);

namespace App\Tests\Service\Social\Media;

use App\Service\Social\Media\MediaUploadMemory;
use App\Service\Social\Media\Model\MediaType;
use App\Service\Social\Media\Model\StagedMediaModel;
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

        $first = $memory->ensureUploaded($account, $this->media('abc'), $upload, 600);
        $second = $memory->ensureUploaded($account, $this->media('abc'), $upload, 600);

        self::assertSame(['id' => 'm1'], $first);
        self::assertSame($first, $second);
        self::assertSame(1, $uploads);
    }

    public function testAFailedUploadIsTriedAgain(): void
    {
        $memory = new MediaUploadMemory(new ArrayAdapter());
        $account = self::withId(SocialAccounts::bluesky(), 3);
        $media = $this->media('abc');

        try {
            $memory->ensureUploaded($account, $media, static fn (): array => throw new \RuntimeException('down'), 600);
            self::fail('The upload failure should have propagated.');
        } catch (\RuntimeException) {
        }

        $retried = $memory->ensureUploaded($account, $media, static fn (): array => ['id' => 'm2'], 600);

        self::assertSame(['id' => 'm2'], $retried);
    }

    public function testAReferenceIsKeptOnlyAsLongAsTheNetworkKeepsIt(): void
    {
        $cache = new ArrayAdapter();
        $memory = new MediaUploadMemory($cache);
        $account = self::withId(SocialAccounts::bluesky(), 3);

        $memory->ensureUploaded($account, $this->media('abc'), static fn (): array => ['id' => 'one'], 1);
        $memory->ensureUploaded($account, $this->media('def'), static fn (): array => ['id' => 'two'], 3600);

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
        $media = $this->media('abc');

        $first = self::withId(SocialAccounts::bluesky(), 3);
        $second = self::withId(SocialAccounts::bluesky(), 4);

        $memory->ensureUploaded($first, $media, static fn (): array => ['id' => 'one'], 600);
        $other = $memory->ensureUploaded($second, $media, static fn (): array => ['id' => 'two'], 600);

        self::assertSame(['id' => 'two'], $other);
    }

    public function testAnotherImageUploadsItsOwn(): void
    {
        $memory = new MediaUploadMemory(new ArrayAdapter());
        $account = self::withId(SocialAccounts::bluesky(), 3);

        $memory->ensureUploaded($account, $this->media('abc'), static fn (): array => ['id' => 'one'], 600);
        $other = $memory->ensureUploaded($account, $this->media('def'), static fn (): array => ['id' => 'two'], 600);

        self::assertSame(['id' => 'two'], $other);
    }

    private function media(string $id): StagedMediaModel
    {
        return new StagedMediaModel($id, 1, MediaType::Image, 'image/png', 'bytes', 4, 3, false, 'data:,');
    }
}
