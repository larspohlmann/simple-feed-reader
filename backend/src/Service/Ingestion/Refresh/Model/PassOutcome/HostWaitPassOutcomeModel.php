<?php

declare(strict_types=1);

namespace App\Service\Ingestion\Refresh\Model\PassOutcome;

use App\Entity\Feed;
use App\Service\Ingestion\Refresh\Model\FeedRefreshResultModel;
use App\Service\Ingestion\Refresh\Pass\PassOutcomeStore;

/** An RSS or Atom feed that was not asked because its host wants to be left alone for now. */
final readonly class HostWaitPassOutcomeModel implements PassOutcomeModelInterface
{
    /** @throws \DateMalformedStringException */
    public function storeIn(PassOutcomeStore $store, Feed $feed): FeedRefreshResultModel
    {
        return $store->storeHostWait($feed);
    }
}
