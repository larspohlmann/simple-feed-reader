<?php

declare(strict_types=1);

namespace App\Tests\Service\Ingestion\Refresh\Pass\PassLane;

use App\Entity\Feed;
use App\Service\Ingestion\Refresh\Model\PassOutcome\FeedPassOutcomeModel;
use App\Service\Ingestion\Refresh\Model\PassOutcome\HostWaitPassOutcomeModel;
use App\Service\Ingestion\Refresh\Pass\FeedClaims;
use App\Service\Ingestion\Refresh\Pass\PassLane\FeedLane;
use App\Service\Ingestion\Refresh\Pass\RefreshPass;
use App\Service\Outbound\Fetch\Exception\FeedUnreachableException;
use App\Service\Outbound\Fetch\HostThrottle;
use App\Service\Outbound\Fetch\Model\FetchOutcomeModel;
use App\Service\Outbound\Fetch\Model\RequestSlot\HostSlotModel;
use App\Service\Outbound\Fetch\Model\ResponseExchangeKind;
use App\Tests\Support\AssignsEntityIds;
use App\Tests\Support\HostThrottles;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

final class FeedLaneTest extends TestCase
{
    use AssignsEntityIds;

    private MockClock $clock;
    private HostThrottle $hostThrottle;

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-07-21 12:00:00', 'UTC');
        $this->hostThrottle = HostThrottles::build($this->clock);
    }

    public function testAFeedIsOneTicketOnItsHostCarryingItsValidators(): void
    {
        $feed = self::withId(new Feed('https://news.example/feed.xml'), 1);
        $feed->recordCacheValidators('"v1"', 'Mon, 20 Jul 2026 08:30:00 GMT');
        $lane = $this->lane($this->pass($feed));

        $tickets = iterator_to_array($lane->issueTickets($feed));

        self::assertSame([1], array_keys($tickets));
        self::assertSame(ResponseExchangeKind::Feed, $tickets[1]->exchange);
        self::assertSame('https://news.example/feed.xml', $tickets[1]->request->url);
        self::assertSame(
            ['If-None-Match' => '"v1"', 'If-Modified-Since' => 'Mon, 20 Jul 2026 08:30:00 GMT'],
            $tickets[1]->request->headers,
        );
        self::assertEquals([new HostSlotModel(2)], $tickets[1]->slots);
    }

    public function testAFeedOnAWaitingHostIsHeldBackInAPassThatHonoursHostWaits(): void
    {
        $waiting = self::withId(new Feed('https://news.example/feed.xml'), 1);
        $other = self::withId(new Feed('https://other.example/feed.xml'), 2);
        $this->hostThrottle->record('https://www.news.example/another.xml', 600);

        $lane = $this->lane($this->passHonouringHostWaits($waiting, $other));

        self::assertFalse($lane->admits(1));
        self::assertTrue($lane->admits(2));
    }

    public function testAFeedIsAdmittedOnceItsHostsWaitIsOver(): void
    {
        $feed = self::withId(new Feed('https://news.example/feed.xml'), 1);
        $this->hostThrottle->record($feed->getUrl(), 600);
        $lane = $this->lane($this->passHonouringHostWaits($feed));

        $this->clock->sleep(600);

        self::assertTrue($lane->admits(1));
    }

    public function testAPassThatIgnoresHostWaitsAdmitsAFeedOnAWaitingHost(): void
    {
        $feed = self::withId(new Feed('https://news.example/feed.xml'), 1);
        $this->hostThrottle->record($feed->getUrl(), 600);

        self::assertTrue($this->lane($this->pass($feed))->admits(1));
    }

    public function testAWithheldFeedSettlesAsAHostWait(): void
    {
        $lane = $this->lane($this->passHonouringHostWaits());

        $passOutcome = $lane->settle(1, FetchOutcomeModel::withheld())->settledOutcome();

        self::assertInstanceOf(HostWaitPassOutcomeModel::class, $passOutcome);
    }

    public function testARawOutcomeIsStoredAsFetched(): void
    {
        $outcome = FetchOutcomeModel::failed(new FeedUnreachableException('https://news.example/feed.xml: timed out'));
        $lane = $this->lane($this->pass());

        $passOutcome = $lane->settle(1, $outcome)->settledOutcome();

        self::assertInstanceOf(FeedPassOutcomeModel::class, $passOutcome);
        self::assertSame($outcome, $passOutcome->outcome);
    }

    public function testNothingSettlesWithoutARequest(): void
    {
        $lane = $this->lane($this->pass());

        self::assertSame([], iterator_to_array($lane->drainUnasked()));
    }

    private function lane(RefreshPass $pass): FeedLane
    {
        return new FeedLane($pass, $this->hostThrottle, 2);
    }

    private function pass(Feed ...$feeds): RefreshPass
    {
        return new RefreshPass(
            array_values($feeds),
            $this->clock,
            $this->deadline(),
            $this->claims(),
            honoursHostWaits: false,
        );
    }

    private function passHonouringHostWaits(Feed ...$feeds): RefreshPass
    {
        return new RefreshPass(
            array_values($feeds),
            $this->clock,
            $this->deadline(),
            $this->claims(),
            honoursHostWaits: true,
        );
    }

    private function deadline(): int
    {
        return $this->clock->now()->getTimestamp() + 300;
    }

    private function claims(): FeedClaims
    {
        return new FeedClaims(new LockFactory(new InMemoryStore()));
    }
}
