<?php

declare(strict_types=1);

namespace App\Tests\Http;

use App\Entity\InstanceSettingsUpdate;
use App\Entity\User;
use App\Enum\DebugAudience;
use App\Http\ListSourceHeaders;
use App\Service\Library\ListCache\Model\ListPageSource;
use App\Service\Library\ListCache\Model\ListPageTimesModel;
use App\Service\Operations\Settings\DebugInformation;
use App\Service\Operations\Settings\InstanceSettings;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

final class ListSourceHeadersTest extends KernelTestCase
{
    private const float NOW_SECONDS = 1796719260.5;

    public function testAnUncoveredAccountGetsNoHeaders(): void
    {
        $response = $this->buildHeaders(DebugAudience::Admins)
            ->addSourceHeaders(new JsonResponse(), ListPageSource::Cache, self::buildTimes());

        self::assertFalse($response->headers->has('X-List-Source'));
        self::assertFalse($response->headers->has('X-List-Built-At'));
    }

    public function testACoveredAccountGetsThePageTimes(): void
    {
        $response = $this->buildHeaders(DebugAudience::Everyone)
            ->addSourceHeaders(new JsonResponse(), ListPageSource::Cache, self::buildTimes());

        self::assertSame('cache', $response->headers->get('X-List-Source'));
        self::assertSame('2026-12-09T09:00:00Z', $response->headers->get('X-List-Built-At'));
        self::assertSame('2026-12-09T09:00:02Z', $response->headers->get('X-List-Written-At'));
    }

    public function testNoTimesMeansNoTimeHeaders(): void
    {
        $response = $this->buildHeaders(DebugAudience::Everyone)
            ->addSourceHeaders(new JsonResponse(), ListPageSource::DatabaseCached, null);

        self::assertSame('database-cached', $response->headers->get('X-List-Source'));
        self::assertFalse($response->headers->has('X-List-Built-At'));
        self::assertFalse($response->headers->has('X-List-Written-At'));
    }

    #[DataProvider('provideElapsedSeconds')]
    public function testTheServerTimeIsTheWholeMillisecondsSinceTheRequestStarted(
        float $elapsedSeconds,
        string $expected,
    ): void {
        $request = Request::create('/api/entries');
        $request->server->set('REQUEST_TIME_FLOAT', self::NOW_SECONDS - $elapsedSeconds);

        $response = $this->buildHeaders(DebugAudience::Everyone, $request)
            ->addUncachedHeaders(new JsonResponse());

        self::assertSame($expected, $response->headers->get('Server-Timing'));
    }

    /**
     * @return iterable<string, array{float, string}>
     */
    public static function provideElapsedSeconds(): iterable
    {
        yield 'ten seconds' => [10.0004, 'app;dur=10000'];
        yield 'rounds up' => [0.2496, 'app;dur=250'];
        yield 'rounds down' => [0.2504, 'app;dur=250'];
        yield 'a start time in the future' => [-0.5, 'app;dur=0'];
    }

    public function testARequestWithoutAStartTimeReportsNoServerTime(): void
    {
        $request = Request::create('/api/entries');
        $request->server->set('REQUEST_TIME_FLOAT', '1.5');

        $response = $this->buildHeaders(DebugAudience::Everyone, $request)
            ->addUncachedHeaders(new JsonResponse());

        self::assertSame('app;dur=0', $response->headers->get('Server-Timing'));
    }

    public function testAResponseOutsideARequestReportsNoServerTime(): void
    {
        $headers = $this->buildHeaders(DebugAudience::Everyone, new RequestStack());
        $response = $headers->addUncachedHeaders(new JsonResponse());

        self::assertSame('app;dur=0', $response->headers->get('Server-Timing'));
    }

    private static function buildTimes(): ListPageTimesModel
    {
        return new ListPageTimesModel(
            new \DateTimeImmutable('2026-12-09T10:00:00+01:00'),
            new \DateTimeImmutable('2026-12-09T09:00:02Z'),
        );
    }

    private function buildHeaders(
        DebugAudience $audience,
        Request|RequestStack $request = new Request(),
    ): ListSourceHeaders {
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
        $requests = $request instanceof RequestStack ? $request : new RequestStack([$request]);

        return new ListSourceHeaders(
            $security,
            $requests,
            new DebugInformation($settings),
            new MockClock('@' . self::NOW_SECONDS),
        );
    }
}
