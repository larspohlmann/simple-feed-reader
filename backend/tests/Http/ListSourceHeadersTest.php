<?php

declare(strict_types=1);

namespace App\Tests\Http;

use App\Entity\InstanceSettingsUpdate;
use App\Entity\User;
use App\Enum\DebugAudience;
use App\Http\ListSourceHeaders;
use App\Service\Library\ListCache\ListCacheConnection;
use App\Service\Library\ListCache\Model\ListPageSource;
use App\Service\Operations\Redis\Factory\RedisConnectionFactory;
use App\Service\Operations\Settings\DebugInformation;
use App\Service\Operations\Settings\InstanceSettings;
use App\Tests\Support\ListCache\SwitchesListCache;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

final class ListSourceHeadersTest extends KernelTestCase
{
    use SwitchesListCache;

    private const string UNREACHABLE_REDIS = 'redis://127.0.0.1:1';

    public function testAnUncoveredAccountCostsNoCacheRead(): void
    {
        $connection = $this->buildUnreachableConnection();

        $response = $this->buildHeaders($connection, DebugAudience::Admins)
            ->addSourceHeaders(new JsonResponse(), ListPageSource::Cache, 'all|desc');

        self::assertTrue($connection->isAvailable(), 'the store was asked for the page times');
        self::assertFalse($response->headers->has('X-List-Source'));
    }

    public function testACoveredAccountReadsTheCachedPageTimes(): void
    {
        $connection = $this->buildUnreachableConnection();

        $response = $this->buildHeaders($connection, DebugAudience::Everyone)
            ->addSourceHeaders(new JsonResponse(), ListPageSource::Cache, 'all|desc');

        self::assertFalse($connection->isAvailable());
        self::assertSame('cache', $response->headers->get('X-List-Source'));
        self::assertFalse($response->headers->has('X-List-Written-At'));
    }

    public function testASourceOtherThanTheCacheReadsNoPageTimes(): void
    {
        $connection = $this->buildUnreachableConnection();

        $response = $this->buildHeaders($connection, DebugAudience::Everyone)
            ->addSourceHeaders(new JsonResponse(), ListPageSource::DatabaseCached, null);

        self::assertTrue($connection->isAvailable());
        self::assertSame('database-cached', $response->headers->get('X-List-Source'));
    }

    public function testTheServerTimeIsTheMillisecondsSinceTheRequestStarted(): void
    {
        $request = Request::create('/api/entries');
        $request->server->set('REQUEST_TIME_FLOAT', microtime(true) - 0.25);

        $response = $this->buildHeaders($this->buildUnreachableConnection(), DebugAudience::Everyone, $request)
            ->addSourceHeaders(new JsonResponse(), ListPageSource::DatabaseUncached, null);

        $serverTiming = (string) $response->headers->get('Server-Timing');
        self::assertMatchesRegularExpression('/^app;dur=\d+$/', $serverTiming);
        $milliseconds = (int) substr($serverTiming, \strlen('app;dur='));
        self::assertGreaterThanOrEqual(250, $milliseconds);
        self::assertLessThan(2000, $milliseconds);
    }

    public function testARequestWithoutAStartTimeReportsNoServerTime(): void
    {
        $request = Request::create('/api/entries');
        $request->server->set('REQUEST_TIME_FLOAT', '1.5');

        $response = $this->buildHeaders($this->buildUnreachableConnection(), DebugAudience::Everyone, $request)
            ->addSourceHeaders(new JsonResponse(), ListPageSource::DatabaseUncached, null);

        self::assertSame('app;dur=0', $response->headers->get('Server-Timing'));
    }

    private function buildUnreachableConnection(): ListCacheConnection
    {
        return new ListCacheConnection(
            new RedisConnectionFactory(self::UNREACHABLE_REDIS),
            new NullLogger(),
            'p:',
            'release',
        );
    }

    private function buildHeaders(
        ListCacheConnection $connection,
        DebugAudience $audience,
        ?Request $request = null,
    ): ListSourceHeaders
    {
        self::bootKernel();
        $settings = self::getContainer()->get(InstanceSettings::class);
        self::assertInstanceOf(InstanceSettings::class, $settings);
        $settings->update(new InstanceSettingsUpdate(true, true, null, null, null, debugAudience: $audience));
        $user = new User('reader@example.com', new \DateTimeImmutable('2026-07-01'));
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $entityManager->persist($user);
        $entityManager->flush();
        $security = $this->createStub(Security::class);
        $security->method('getUser')->willReturn($user);
        $requests = new RequestStack([$request ?? Request::create('/api/entries')]);

        return new ListSourceHeaders(
            $security,
            $requests,
            new DebugInformation($settings),
            self::buildListPageStore($connection, self::UNREACHABLE_REDIS),
        );
    }
}
