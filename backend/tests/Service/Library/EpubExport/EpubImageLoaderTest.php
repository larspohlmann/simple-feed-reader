<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\EpubExport;

use App\Service\Library\EpubExport\EpubImageLoader;
use App\Service\Outbound\Fetch\IpValidator;
use App\Service\Outbound\Fetch\UrlGuard;
use App\Service\Outbound\Image\Exception\ImageProcessingException;
use App\Service\Outbound\Image\Exception\ImageUnavailableException;
use App\Service\Outbound\Image\Exception\InvalidImageUrlException;
use App\Service\Outbound\Image\ImageDownloader;
use App\Service\Outbound\Image\ImageFitter\GdImageFitter;
use App\Service\Outbound\Image\ImageProxy\ImageProxy;
use App\Service\Outbound\Image\Model\ProxiedImageModel;
use App\Service\Outbound\Image\OriginCookies;
use App\Tests\Support\FetchWiring;
use App\Tests\Support\PngImageFactory;
use App\Tests\Support\RecordingLogger;
use App\Tests\Support\StaticDnsResolver;
use App\Tests\Support\StubImageProxy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;

final class EpubImageLoaderTest extends TestCase
{
    private const string ADDRESS = 'https://example.com/picture.png?token=secret';

    private RecordingLogger $logger;

    protected function setUp(): void
    {
        $this->logger = new RecordingLogger();
    }

    public function testAWideTransparentImageBecomesANarrowerJpegOnWhite(): void
    {
        $jpeg = $this->load($this->buildTransparentPng(3000, 1500));

        self::assertSame([1200, 600, \IMAGETYPE_JPEG], $this->readSize($jpeg));
        $image = imagecreatefromstring((string) $jpeg);
        self::assertInstanceOf(\GdImage::class, $image);
        self::assertSame(0xFFFFFF, (int) imagecolorat($image, 600, 300) & 0xFFFFFF);
    }

    public function testASmallerImageKeepsItsWidth(): void
    {
        self::assertSame([300, 200, \IMAGETYPE_JPEG], $this->readSize($this->load(PngImageFactory::bytes(300, 200))));
        self::assertSame([], $this->logger->records);
    }

    #[DataProvider('refusals')]
    public function testAnImageThatCannotBeLoadedIsNull(\Throwable $refusal): void
    {
        self::assertNull($this->buildLoader($refusal)->load(self::ADDRESS));
        self::assertSame([LogLevel::DEBUG], array_column($this->logger->records, 'level'));
    }

    /** @return iterable<string, array{\Throwable}> */
    public static function refusals(): iterable
    {
        yield 'unavailable, a refused unsafe address included' => [new ImageUnavailableException('gone')];
        yield 'no web address' => [new InvalidImageUrlException('data:')];
        yield 'too large to process' => [new ImageProcessingException('too many pixels')];
    }

    #[DataProvider('unsafeAddresses')]
    public function testAnAddressTheRealProxyRefusesGivesNullWithoutARequest(string $address): void
    {
        $client = new MockHttpClient(static fn (): never => self::fail('No request may leave.'));
        $redirects = FetchWiring::redirectFollower(
            $client,
            FetchWiring::egressProxy(null),
            new UrlGuard(new StaticDnsResolver([]), new IpValidator()),
        );
        $imageProxy = new ImageProxy(
            new ImageDownloader($redirects, 'TestAgent/1.0'),
            new OriginCookies($redirects, new ArrayAdapter(), 'TestAgent/1.0'),
        );

        self::assertNull(new EpubImageLoader($imageProxy, new GdImageFitter(), $this->logger)->load($address));
        self::assertSame(0, $client->getRequestsCount());
    }

    /** @return iterable<string, array{string}> */
    public static function unsafeAddresses(): iterable
    {
        yield 'this machine' => ['http://127.0.0.1/picture.png'];
        yield 'a private network' => ['http://192.168.0.1/picture.png'];
        yield 'credentials' => ['https://user:pass@example.com/picture.png'];
        yield 'an unknown host' => ['https://unknown.example/picture.png'];
        yield 'malformed' => ['https:///picture.png'];
        yield 'no web address' => ['data:image/png;base64,AAAA'];
    }

    public function testBytesThatAreNoImageGiveNull(): void
    {
        self::assertNull($this->load('<html>'));
    }

    public function testAnUnexpectedFailureReachesTheCaller(): void
    {
        $this->expectExceptionObject(new \RuntimeException('crash'));

        $this->buildLoader(new \RuntimeException('crash'))->load(self::ADDRESS);
    }

    private function load(string $bytes): ?string
    {
        return $this->buildLoader(new ProxiedImageModel($bytes, 'image/png'))->load(self::ADDRESS);
    }

    private function buildLoader(ProxiedImageModel|\Throwable $answer): EpubImageLoader
    {
        return new EpubImageLoader(new StubImageProxy($answer), new GdImageFitter(), $this->logger);
    }

    /** @return array{int, int, int} width, height and type */
    private function readSize(?string $bytes): array
    {
        $size = getimagesizefromstring((string) $bytes);
        self::assertIsArray($size);

        return [$size[0], $size[1], $size[2]];
    }

    private function buildTransparentPng(int $width, int $height): string
    {
        $image = imagecreatefromstring(PngImageFactory::bytes($width, $height));
        self::assertInstanceOf(\GdImage::class, $image);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagefill($image, 0, 0, (int) imagecolorallocatealpha($image, 0, 0, 0, 127));
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }
}
