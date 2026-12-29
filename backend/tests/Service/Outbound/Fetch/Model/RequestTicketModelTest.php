<?php

declare(strict_types=1);

namespace App\Tests\Service\Outbound\Fetch\Model;

use App\Service\Outbound\Fetch\Model\ApiRequestModel;
use App\Service\Outbound\Fetch\Model\FetchTicketModel;
use App\Service\Outbound\Fetch\Model\RequestSlot\HostSlotModel;
use App\Service\Outbound\Fetch\Model\RequestTicketModel;
use App\Service\Outbound\Fetch\Model\ResponseExchangeKind;
use App\Tests\Support\FixedKeySlot;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RequestTicketModelTest extends TestCase
{
    private const string FEED_URL = 'https://example.com/feed';
    private const string LAST_MODIFIED = 'Mon, 20 Jul 2026 08:30:00 GMT';

    public function testAFeedTicketIsAGetCarryingOnlyTheValidatorItHas(): void
    {
        $ticket = RequestTicketModel::feed(new FetchTicketModel(self::FEED_URL, '"v1"'), 2);

        self::assertSame(ResponseExchangeKind::Feed, $ticket->exchange);
        self::assertSame('GET', $ticket->request->method);
        self::assertSame(self::FEED_URL, $ticket->request->url);
        self::assertSame(['If-None-Match' => '"v1"'], $ticket->request->headers);
        self::assertNull($ticket->request->json);
    }

    public function testAFeedTicketSendsBothValidatorsWhenItHasBoth(): void
    {
        $ticket = RequestTicketModel::feed(new FetchTicketModel(self::FEED_URL, '"v1"', self::LAST_MODIFIED), 2);

        self::assertSame(
            ['If-None-Match' => '"v1"', 'If-Modified-Since' => self::LAST_MODIFIED],
            $ticket->request->headers,
        );
    }

    public function testAnUnconditionalFeedTicketSendsNoValidator(): void
    {
        $ticket = RequestTicketModel::feed(new FetchTicketModel(self::FEED_URL), 2);

        self::assertSame([], $ticket->request->headers);
    }

    #[DataProvider('etags')]
    public function testAGzipSuffixedEtagIsAlsoSentWithoutTheSuffix(string $etag, string $ifNoneMatch): void
    {
        $ticket = RequestTicketModel::feed(new FetchTicketModel(self::FEED_URL, $etag), 2);

        self::assertSame(['If-None-Match' => $ifNoneMatch], $ticket->request->headers);
    }

    /** @return iterable<string, array{string, string}> */
    public static function etags(): iterable
    {
        yield 'suffixed' => ['"abc-gzip"', '"abc-gzip", "abc"'];
        yield 'weak and suffixed' => ['W/"abc-gzip"', 'W/"abc-gzip", W/"abc"'];
        yield 'plain' => ['"abc"', '"abc"'];
        yield 'gzip in front' => ['"gzip-abc"', '"gzip-abc"'];
        yield 'nothing but the suffix' => ['"-gzip"', '"-gzip"'];
    }

    public function testAFeedTicketKeepsItsFeedTicketForTheNotModifiedAnswer(): void
    {
        $feedTicket = new FetchTicketModel(self::FEED_URL, '"v1"');

        self::assertSame($feedTicket, RequestTicketModel::feed($feedTicket, 2)->feedTicket());
    }

    public function testAnApiTicketIsReadAsAnAnswer(): void
    {
        $request = ApiRequestModel::get('https://pds.example.test/xrpc/x', ['Authorization' => 'Bearer jwt-1']);

        $ticket = RequestTicketModel::api($request, [new FixedKeySlot('account-7', 3)]);

        self::assertSame(ResponseExchangeKind::Api, $ticket->exchange);
        self::assertSame($request, $ticket->request);
    }

    public function testAnApiTicketCarriesNoFeedTicket(): void
    {
        $this->expectException(\LogicException::class);

        $slots = [new FixedKeySlot('account-7', 3)];

        RequestTicketModel::api(ApiRequestModel::get('https://example.com/a'), $slots)->feedTicket();
    }

    public function testAFeedTicketHoldsOneSlotOnTheHostItsAttemptHasReached(): void
    {
        $ticket = RequestTicketModel::feed(new FetchTicketModel('https://www.example.com/feed'), 2);

        self::assertEquals([new HostSlotModel(2)], $ticket->slots);
    }

    public function testAFeedTicketRejectsAHostCapacityBelowOne(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Slot capacity must be at least 1, got 0.');

        RequestTicketModel::feed(new FetchTicketModel(self::FEED_URL), 0);
    }

    public function testAnApiTicketRejectsAnySlotWithACapacityBelowOne(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Slot capacity must be at least 1, got 0.');

        RequestTicketModel::api(
            ApiRequestModel::get('https://example.com/a'),
            [new FixedKeySlot('account-7', 1), new FixedKeySlot('server', 0)],
        );
    }

    public function testAnApiTicketHoldsEverySlotItNamesInOrder(): void
    {
        $account = new FixedKeySlot('account-7', 3);
        $server = new FixedKeySlot('server', 4);

        $ticket = RequestTicketModel::api(ApiRequestModel::get('https://example.com/a'), [$account, $server]);

        self::assertSame([$account, $server], $ticket->slots);
    }

    public function testAnApiTicketWithoutASlotIsRefusedBecauseItWouldBeUncapped(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('An API ticket must name at least one slot.');

        RequestTicketModel::api(ApiRequestModel::get('https://example.com/a'), []);
    }
}
