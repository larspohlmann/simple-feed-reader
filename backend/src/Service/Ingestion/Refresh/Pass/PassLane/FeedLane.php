<?php

declare(strict_types=1);

namespace App\Service\Ingestion\Refresh\Pass\PassLane;

use App\Entity\Feed;
use App\Service\Ingestion\Refresh\Model\PassOutcome\FeedPassOutcomeModel;
use App\Service\Ingestion\Refresh\Model\PassOutcome\HostWaitPassOutcomeModel;
use App\Service\Ingestion\Refresh\Pass\RefreshPass;
use App\Service\Outbound\Fetch\HostThrottle;
use App\Service\Outbound\Fetch\Model\FetchOutcomeModel;
use App\Service\Outbound\Fetch\Model\FetchTicketModel;
use App\Service\Outbound\Fetch\Model\RequestTicketModel;
use App\Service\Outbound\Fetch\Model\SettlementModel;

/** An RSS or Atom feed: one conditional request on its host, held back while a pass honours that host's wait. */
final readonly class FeedLane implements PassLaneInterface
{
    public function __construct(
        private RefreshPass $pass,
        private HostThrottle $hostThrottle,
        private int $hostCapacity,
    ) {
    }

    public function issueTickets(Feed $feed): \Generator
    {
        yield $feed->requireId() => RequestTicketModel::feed(
            new FetchTicketModel($feed->getUrl(), $feed->getEtag(), $feed->getLastModified()),
            $this->hostCapacity,
        );
    }

    public function admits(int|string $feedId): bool
    {
        return !$this->pass->honoursHostWaits
            || 0 === $this->hostThrottle->remainingSeconds($this->pass->feed($feedId)->getUrl());
    }

    /** @return SettlementModel<FeedPassOutcomeModel|HostWaitPassOutcomeModel> */
    public function settle(int|string $feedId, FetchOutcomeModel $outcome): SettlementModel
    {
        return SettlementModel::outcome(
            $outcome->isWithheld() ? new HostWaitPassOutcomeModel() : new FeedPassOutcomeModel($outcome),
        );
    }

    public function drainUnasked(): \Generator
    {
        yield from [];
    }
}
