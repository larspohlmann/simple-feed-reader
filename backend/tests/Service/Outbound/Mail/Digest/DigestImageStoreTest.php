<?php

declare(strict_types=1);

namespace App\Tests\Service\Outbound\Mail\Digest;

use App\Service\Outbound\Mail\Digest\DigestImageStore;
use App\Service\Outbound\Mail\Digest\Exception\DigestImageNotFoundException;
use App\Service\Outbound\Mail\Digest\Exception\DigestImageNotStoredException;
use App\Service\Outbound\Mail\Digest\Model\DigestImageModel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;

final class DigestImageStoreTest extends TestCase
{
    private MockClock $clock;
    private ArrayAdapter $pool;
    private DigestImageStore $images;

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-01-01 00:00:00 UTC');
        $this->pool = new ArrayAdapter(defaultLifetime: 7776000, clock: $this->clock);
        $this->images = new DigestImageStore($this->pool);
    }

    public function testAnImageIsNamedByItsContent(): void
    {
        $name = $this->images->saveImage(new DigestImageModel('JPEG', 'image/jpeg'));

        self::assertSame(
            rtrim(strtr(base64_encode(substr(hash('sha256', 'JPEG', true), 0, 16)), '+/', '-_'), '='),
            $name,
        );
        self::assertSame(22, \strlen($name));
    }

    public function testAStoredImageIsReadBack(): void
    {
        $name = $this->images->saveImage(new DigestImageModel('JPEG', 'image/jpeg'));

        $image = $this->images->requireImage($name);

        self::assertSame('JPEG', $image->bytes);
        self::assertSame('image/jpeg', $image->contentType);
    }

    public function testAnImageIsGoneAfterNinetyDays(): void
    {
        $name = $this->images->saveImage(new DigestImageModel('JPEG', 'image/jpeg'));

        $this->clock->modify('+89 days');
        self::assertSame('JPEG', $this->images->requireImage($name)->bytes);

        $this->clock->modify('+2 days');
        $this->expectException(DigestImageNotFoundException::class);
        $this->images->requireImage($name);
    }

    public function testStoringAnImageAgainRenewsIt(): void
    {
        $image = new DigestImageModel('JPEG', 'image/jpeg');
        $name = $this->images->saveImage($image);
        $this->clock->modify('+80 days');
        $this->images->saveImage($image);

        $this->clock->modify('+20 days');
        self::assertSame('JPEG', $this->images->requireImage($name)->bytes);

        $this->clock->modify('+71 days');
        $this->expectException(DigestImageNotFoundException::class);
        $this->images->requireImage($name);
    }

    #[DataProvider('entriesThatAreNoImage')]
    public function testAnEntryThatIsNoImageReadsAsAbsent(mixed $stored): void
    {
        $this->pool->save($this->pool->getItem('image.abc')->set($stored));

        $this->expectException(DigestImageNotFoundException::class);
        $this->images->requireImage('abc');
    }

    /** @return iterable<string, array{mixed}> */
    public static function entriesThatAreNoImage(): iterable
    {
        yield 'a string' => ['JPEG'];
        yield 'an array without bytes' => [['contentType' => 'image/jpeg']];
        yield 'an array without a content type' => [['bytes' => 'JPEG']];
    }

    public function testARefusedSaveThrows(): void
    {
        $pool = self::createStub(CacheItemPoolInterface::class);
        $pool->method('save')->willReturn(false);

        $this->expectException(DigestImageNotStoredException::class);
        (new DigestImageStore($pool))->saveImage(new DigestImageModel('JPEG', 'image/jpeg'));
    }
}
