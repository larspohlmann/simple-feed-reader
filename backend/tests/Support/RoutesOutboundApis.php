<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Service\Outbound\Fetch\DnsResolver\NativeDnsResolver;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpClient\Response\MockResponse;

/** For an ApiTestCase that answers the app's outbound API calls itself. */
trait RoutesOutboundApis
{
    private RoutedHttpClient $http;

    /**
     * @param list<string>                $hosts  each resolves to one public address
     * @param array<string, MockResponse> $routes
     */
    private function clientRouting(array $hosts, array $routes): KernelBrowser
    {
        return $this->clientAnsweredBy($hosts, new RoutedHttpClient($routes));
    }

    /** @param list<string> $hosts each resolves to one public address */
    private function clientAnsweredBy(array $hosts, RoutedHttpClient $http): KernelBrowser
    {
        $client = static::createClient();
        // KernelBrowser rebuilds the container after every request, which would discard the routed client.
        $client->disableReboot();
        $this->http = $http;
        $container = self::getContainer();
        $container->set('http_client.uri_template', $this->http->client());
        $container->set(
            NativeDnsResolver::class,
            new StaticDnsResolver(array_fill_keys($hosts, ['93.184.216.34'])),
        );

        return $client;
    }
}
