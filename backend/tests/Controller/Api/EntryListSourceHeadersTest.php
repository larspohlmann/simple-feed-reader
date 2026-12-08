<?php

declare(strict_types=1);

namespace App\Tests\Controller\Api;

use App\Entity\InstanceSettingsUpdate;
use App\Enum\DebugAudience;
use App\Service\Operations\Settings\InstanceSettings;
use App\Tests\Support\ApiTestCase;
use App\Tests\Support\ListCache\RequiresListCacheRedis;
use App\Tests\Support\ListCache\SwitchesListCache;
use App\Tests\Support\NetworkFeedSubscriptions;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

final class EntryListSourceHeadersTest extends ApiTestCase
{
    use RequiresListCacheRedis;
    use SwitchesListCache;

    private const string LIST_URL = '/api/entries?limit=100&view=all';
    private const string UTC_TIME = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/';
    private const array DEBUG_HEADERS = ['X-List-Source', 'X-List-Built-At', 'X-List-Written-At', 'Server-Timing'];

    public function testAnUncoveredReaderGetsNoDebugHeaders(): void
    {
        $client = $this->signInReader('uncovered@example.com', DebugAudience::Admins);

        foreach ([1, 2] as $call) {
            $client->request('GET', self::LIST_URL);
            self::assertResponseIsSuccessful();
            foreach (self::DEBUG_HEADERS as $header) {
                self::assertFalse($client->getResponse()->headers->has($header), $header . ' on call ' . $call);
            }
        }
    }

    public function testTheFirstCallIsCachedNowAndTheSecondAHit(): void
    {
        $client = $this->signInReader('hit@example.com', DebugAudience::Everyone);

        $client->request('GET', self::LIST_URL);
        $first = $client->getResponse()->headers;
        self::assertSame('database-cached', $first->get('X-List-Source'));
        self::assertFalse($first->has('X-List-Built-At'));
        self::assertFalse($first->has('X-List-Written-At'));
        self::assertMatchesRegularExpression('/^app;dur=\d+$/', (string) $first->get('Server-Timing'));

        $client->request('GET', self::LIST_URL);
        $second = $client->getResponse()->headers;
        self::assertSame('cache', $second->get('X-List-Source'));
        self::assertMatchesRegularExpression(self::UTC_TIME, (string) $second->get('X-List-Built-At'));
        self::assertMatchesRegularExpression(self::UTC_TIME, (string) $second->get('X-List-Written-At'));
        self::assertMatchesRegularExpression('/^app;dur=\d+$/', (string) $second->get('Server-Timing'));
    }

    public function testALaterPageIsNotCached(): void
    {
        $client = $this->signInReader('later-page@example.com', DebugAudience::Everyone);
        $client->request('GET', '/api/entries?limit=1&view=all');
        $firstPage = json_decode((string) $client->getResponse()->getContent(), true);
        self::assertIsArray($firstPage);
        self::assertIsString($firstPage['nextCursor']);

        $client->request('GET', '/api/entries?limit=1&view=all&cursor=' . rawurlencode($firstPage['nextCursor']));

        self::assertSame('database-uncached', $client->getResponse()->headers->get('X-List-Source'));
    }

    public function testForYouAndTheMutedListAreNotCached(): void
    {
        $client = $this->signInReader('uncacheable@example.com', DebugAudience::Everyone);

        foreach (['/api/entries?view=for-you', '/api/entries?muted=1'] as $url) {
            $client->request('GET', $url);
            self::assertResponseIsSuccessful();
            self::assertSame('database-uncached', $client->getResponse()->headers->get('X-List-Source'), $url);
            self::assertMatchesRegularExpression(
                '/^app;dur=\d+$/',
                (string) $client->getResponse()->headers->get('Server-Timing'),
            );
        }
    }

    public function testTheSwitchedOffCacheSaysSo(): void
    {
        $client = $this->signInReader('cache-off@example.com', DebugAudience::Everyone);
        $settings = self::instanceSettings();
        $settings->update(new InstanceSettingsUpdate(
            true,
            true,
            null,
            null,
            null,
            listCacheEnabled: false,
            debugAudience: DebugAudience::Everyone,
        ));

        $client->request('GET', self::LIST_URL);

        self::assertSame('database-cache-off', $client->getResponse()->headers->get('X-List-Source'));
    }

    private function signInReader(string $email, DebugAudience $audience): KernelBrowser
    {
        self::requireRedisUrl();
        $client = self::createClient();
        $user = $this->signIn($client, $email);
        $fixtures = new NetworkFeedSubscriptions($this->entityManager());
        $subscription = $fixtures->subscribe($user, 'https://example.com/headers.xml');
        $fixtures->persistPost($subscription, 'older', '2026-10-04T00:00:00Z');
        $fixtures->persistPost($subscription, 'newer', '2026-10-05T00:00:00Z');
        $this->entityManager()->flush();
        $settings = self::getContainer()->get(InstanceSettings::class);
        self::assertInstanceOf(InstanceSettings::class, $settings);
        $settings->update(new InstanceSettingsUpdate(true, true, null, null, null, debugAudience: $audience));

        return $client;
    }
}
