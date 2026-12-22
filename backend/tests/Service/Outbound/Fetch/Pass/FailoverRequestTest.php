<?php

declare(strict_types=1);

namespace App\Tests\Service\Outbound\Fetch\Pass;

use App\Enum\ProxyType;
use App\Service\Outbound\Fetch\Model\GuardedUrlModel;
use App\Service\Outbound\Fetch\Model\ProxyConfigModel;
use App\Service\Outbound\Fetch\Pass\FailoverRequest;
use App\Service\Outbound\Fetch\Pass\StreamedBody;
use App\Service\Outbound\Fetch\Support\EgressOptions;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mime\Part\Multipart\FormDataPart;

final class FailoverRequestTest extends TestCase
{
    private const string URL = 'https://api.example.test/media';

    public function testAStreamedBodyAsksForAFreshConnectionBesideTheAddressPin(): void
    {
        $guarded = self::guarded();

        $options = self::request(StreamedBody::fromForm(new FormDataPart(['a' => 'b'])))->buildPinnedOptions(0);

        $pin = EgressOptions::pinned($guarded, 0);
        self::assertSame($pin['resolve'], $options['resolve']);
        self::assertSame(
            ['curl' => [\CURLOPT_TCP_NODELAY => true] + $pin['extra']['curl'] + [\CURLOPT_FRESH_CONNECT => true]],
            $options['extra'],
        );
    }

    public function testAStreamedBodyAsksForAFreshConnectionThroughTheProxy(): void
    {
        $proxy = new ProxyConfigModel(ProxyType::Socks5, 'proxy.example.test', 1080, null, null, true);

        $options = self::request(StreamedBody::fromForm(new FormDataPart(['a' => 'b'])))->buildProxiedOptions($proxy);

        self::assertSame($proxy->dsn(), $options['proxy']);
        self::assertSame(
            ['curl' => [
                \CURLOPT_TCP_NODELAY => true,
                \CURLOPT_IPRESOLVE => \CURL_IPRESOLVE_V4,
                \CURLOPT_FRESH_CONNECT => true,
            ]],
            $options['extra'],
        );
    }

    public function testAStringBodyMayReuseAPooledConnection(): void
    {
        $proxy = new ProxyConfigModel(ProxyType::Socks5, 'proxy.example.test', 1080, null, null, true);
        $request = self::request('raw-bytes');

        foreach ([$request->buildPinnedOptions(0), $request->buildProxiedOptions($proxy)] as $options) {
            self::assertIsArray($options['extra']);
            self::assertIsArray($options['extra']['curl']);
            self::assertArrayNotHasKey(\CURLOPT_FRESH_CONNECT, $options['extra']['curl']);
            self::assertSame('raw-bytes', $options['body']);
        }
    }

    private static function request(string|StreamedBody $body): FailoverRequest
    {
        return FailoverRequest::fromMethod('POST', self::URL, self::guarded(), [
            'body' => $body,
            'extra' => ['curl' => [\CURLOPT_TCP_NODELAY => true]],
        ]);
    }

    private static function guarded(): GuardedUrlModel
    {
        return new GuardedUrlModel('api.example.test', ['93.184.216.34']);
    }
}
