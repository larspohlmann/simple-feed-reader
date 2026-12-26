<?php

declare(strict_types=1);

namespace App\Tests\Service\Outbound\Mail\Digest;

use App\Service\Outbound\Mail\Digest\DigestImageStore;
use App\Service\Outbound\Mail\Digest\DigestLinkBuilder;
use App\Service\Outbound\Mail\Digest\LinkedDigestImages;
use App\Service\Outbound\Mail\Digest\Model\DigestImageModel;
use App\Tests\Support\FixedPublicBaseUrl;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

final class LinkedDigestImagesTest extends TestCase
{
    #[DataProvider('imageAddresses')]
    public function testEveryImageIsStoredAndLinked(?string $imageBaseUrl, string $prefix): void
    {
        $store = new DigestImageStore(new ArrayAdapter());

        $set = $this->linkedImages($store, new NullLogger())
            ->linkImages(['https://cdn/1.jpg' => new DigestImageModel('JPG', 'image/jpeg')], $imageBaseUrl);

        self::assertSame([], $set->images);
        $source = (string) $set->findSource('https://cdn/1.jpg');
        $name = basename($source);
        self::assertSame($prefix . $name, $source);
        self::assertSame('JPG', $store->requireImage($name)->bytes);
    }

    /** @return iterable<string, array{?string, string}> */
    public static function imageAddresses(): iterable
    {
        yield 'the public base URL' => [null, 'https://reader.example/api/digest-images/'];
        yield 'the image address' => [
            'https://pictures.example/app',
            'https://pictures.example/app/api/digest-images/',
        ];
    }

    public function testAPictureUsedByTwoArticlesIsStoredOnce(): void
    {
        $pool = new ArrayAdapter();
        $image = new DigestImageModel('JPG', 'image/jpeg');

        $set = $this->linkedImages(new DigestImageStore($pool), new NullLogger())
            ->linkImages(['https://cdn/1.jpg' => $image, 'https://cdn/2.jpg' => $image], null);

        self::assertSame($set->findSource('https://cdn/1.jpg'), $set->findSource('https://cdn/2.jpg'));
        self::assertCount(1, $pool->getValues());
    }

    public function testAnImageThatCannotBeStoredIsLeftOut(): void
    {
        $pool = $this->createStub(CacheItemPoolInterface::class);
        $pool->method('save')->willReturn(false, true);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning')->with(
            self::anything(),
            self::callback(static fn (array $context): bool => ($context['url'] ?? null) === 'https://cdn/1.jpg'),
        );

        $set = $this->linkedImages(new DigestImageStore($pool), $logger)->linkImages([
            'https://cdn/1.jpg' => new DigestImageModel('ONE', 'image/jpeg'),
            'https://cdn/2.jpg' => new DigestImageModel('TWO', 'image/jpeg'),
        ], null);

        self::assertNull($set->findSource('https://cdn/1.jpg'));
        self::assertNotNull($set->findSource('https://cdn/2.jpg'));
    }

    private function linkedImages(DigestImageStore $store, LoggerInterface $logger): LinkedDigestImages
    {
        $links = new DigestLinkBuilder(new FixedPublicBaseUrl('https://reader.example'));

        return new LinkedDigestImages($store, $links, $logger);
    }
}
