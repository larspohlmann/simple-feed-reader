<?php

declare(strict_types=1);

namespace App\Tests\Service\Outbound\Mail\Digest;

use App\Service\Operations\Settings\PublicBaseUrl\PublicBaseUrlInterface;
use App\Service\Outbound\Fetch\IpValidator;
use App\Service\Outbound\Fetch\UrlGuard;
use App\Service\Outbound\Image\GuardedImageDownloader\GuardedImageDownloader;
use App\Service\Outbound\Mail\Digest\DigestBrandLogo;
use App\Service\Outbound\Mail\Digest\DigestImageAddressCheck;
use App\Service\Outbound\Mail\Digest\DigestImageStore;
use App\Service\Outbound\Mail\Digest\DigestLinkBuilder;
use App\Service\Outbound\Mail\Digest\Model\DigestImageAddressVerdict;
use App\Tests\Support\FetchWiring;
use App\Tests\Support\NoEgressProxy;
use App\Tests\Support\StaticDnsResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Response;

final class DigestImageAddressCheckTest extends TestCase
{
    use NoEgressProxy;

    private const string ADDRESS = 'https://images.example.com/reader';
    private const string IMAGES_PATH = '/api/digest-images/';

    private const array DNS = [
        'images.example.com' => ['93.184.216.34'],
        'feeds.example.com' => ['93.184.216.34'],
        'localhost' => ['127.0.0.1'],
        'nas.example.com' => ['192.168.1.5'],
        'tailnet.example.com' => ['100.100.1.1'],
    ];

    private DigestImageStore $images;

    /** @var list<string> */
    private array $requestedUrls = [];

    protected function setUp(): void
    {
        $this->images = new DigestImageStore(new ArrayAdapter());
    }

    public function testAnImageFromTheStoredPicturesAddressWorks(): void
    {
        $verdict = $this->check($this->answering(self::imageResponse()))->checkAddress(self::ADDRESS);

        self::assertSame(DigestImageAddressVerdict::Works, $verdict);
        self::assertCount(1, $this->requestedUrls);
        self::assertStringStartsWith(self::ADDRESS . self::IMAGES_PATH, $this->requestedUrls[0]);
        $stored = $this->images->requireImage(basename($this->requestedUrls[0]));
        self::assertStringStartsWith("\x89PNG", $stored->bytes);
        self::assertSame('image/png', $stored->contentType);
    }

    public function testEveryCheckAsksForANewName(): void
    {
        $check = $this->check($this->answering(self::imageResponse(), self::imageResponse()));

        $check->checkAddress(self::ADDRESS);
        $check->checkAddress(self::ADDRESS);

        self::assertCount(2, array_unique($this->requestedUrls));
    }

    public function testNoAddressChecksThePublicBaseUrl(): void
    {
        $this->check($this->answering(self::imageResponse()))->checkAddress(null);

        self::assertStringStartsWith('https://feeds.example.com' . self::IMAGES_PATH, $this->requestedUrls[0]);
    }

    /** @return iterable<string, array{string}> */
    public static function privateAddresses(): iterable
    {
        yield 'loopback' => ['http://localhost:3333'];
        yield 'home network' => ['https://nas.example.com'];
        yield 'shared address space' => ['https://tailnet.example.com'];
    }

    #[DataProvider('privateAddresses')]
    public function testAPrivateAddressIsNotPublicAndNeverRequested(string $address): void
    {
        $verdict = $this->check($this->answering())->checkAddress($address);

        self::assertSame(DigestImageAddressVerdict::NotPublic, $verdict);
        self::assertSame([], $this->requestedUrls);
    }

    public function testARedirectToAPrivateAddressIsNotPublicAndNotFollowed(): void
    {
        $check = $this->check($this->answering(self::redirectTo('https://nas.example.com/picture.png')));

        $verdict = $check->checkAddress(self::ADDRESS);

        self::assertSame(DigestImageAddressVerdict::NotPublic, $verdict);
        self::assertCount(1, $this->requestedUrls);
        self::assertStringStartsWith(self::ADDRESS, $this->requestedUrls[0]);
    }

    public function testAnUnresolvableHostGivesNoAnswer(): void
    {
        $verdict = $this->check($this->answering())->checkAddress('https://nowhere.example.com');

        self::assertSame(DigestImageAddressVerdict::NoAnswer, $verdict);
    }

    public function testATransportErrorGivesNoAnswer(): void
    {
        $check = $this->check($this->answering(new MockResponse('', ['error' => 'Connection refused'])));

        self::assertSame(DigestImageAddressVerdict::NoAnswer, $check->checkAddress(self::ADDRESS));
    }

    /** @return iterable<string, array{list<MockResponse>}> */
    public static function wrongAnswers(): iterable
    {
        yield 'not found' => [[new MockResponse('', ['http_code' => Response::HTTP_NOT_FOUND])]];
        yield 'forbidden' => [[new MockResponse('', ['http_code' => Response::HTTP_FORBIDDEN])]];
        yield 'bad gateway' => [[new MockResponse('', ['http_code' => Response::HTTP_BAD_GATEWAY])]];
        yield 'a web page' => [[new MockResponse('<p>Sign in</p>', [
            'response_headers' => ['content-type' => ['text/html']],
        ])]];
        yield 'a redirect loop' => [array_map(
            static fn (): MockResponse => self::redirectTo(self::ADDRESS),
            range(1, 4),
        )];
    }

    /** @param list<MockResponse> $responses */
    #[DataProvider('wrongAnswers')]
    public function testAnAnswerThatIsNoImageIsAWrongAnswer(array $responses): void
    {
        $verdict = $this->check($this->answering(...$responses))->checkAddress(self::ADDRESS);

        self::assertSame(DigestImageAddressVerdict::WrongAnswer, $verdict);
    }

    private static function imageResponse(): MockResponse
    {
        return new MockResponse('PICTURE', ['response_headers' => ['content-type' => ['image/png']]]);
    }

    private static function redirectTo(string $location): MockResponse
    {
        return new MockResponse('', [
            'http_code' => Response::HTTP_FOUND,
            'response_headers' => ['location' => $location],
        ]);
    }

    private function answering(MockResponse ...$responses): MockHttpClient
    {
        return new MockHttpClient(function (string $method, string $url) use (&$responses): MockResponse {
            $this->requestedUrls[] = $url;

            return array_shift($responses) ?? self::fail('No request was expected for ' . $url);
        });
    }

    private function check(MockHttpClient $client): DigestImageAddressCheck
    {
        $urlGuard = new UrlGuard(new StaticDnsResolver(self::DNS), new IpValidator());
        $publicBaseUrl = self::createStub(PublicBaseUrlInterface::class);
        $publicBaseUrl->method('get')->willReturn('https://feeds.example.com');

        return new DigestImageAddressCheck(
            new DigestBrandLogo(\dirname(__DIR__, 5)),
            $this->images,
            new DigestLinkBuilder($publicBaseUrl),
            new GuardedImageDownloader(
                FetchWiring::redirectFollower($client, $this->noEgressProxy(), $urlGuard),
                'TestAgent/1.0',
            ),
        );
    }
}
