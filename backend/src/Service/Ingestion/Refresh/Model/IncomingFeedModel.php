<?php

declare(strict_types=1);

namespace App\Service\Ingestion\Refresh\Model;

use App\Service\Ingestion\Feed\Model\PublisherWaitModel;
use App\Service\Ingestion\Parser\Model\ParsedFeedModel;
use App\Service\Social\Completion\Model\KnownSharesModel;

final readonly class IncomingFeedModel
{
    public function __construct(
        public ParsedFeedModel $parsed,
        public KnownSharesModel $knownShares,
        public int $freshForSeconds = 0,
    ) {
    }

    public static function parsed(ParsedFeedModel $parsed, int $freshForSeconds): self
    {
        return new self($parsed, KnownSharesModel::none(), $freshForSeconds);
    }

    #[\NoDiscard]
    public function withParsed(ParsedFeedModel $parsed): self
    {
        return clone($this, ['parsed' => $parsed]);
    }

    public function publisherWait(): PublisherWaitModel
    {
        return new PublisherWaitModel($this->freshForSeconds, $this->parsed->ttlMinutes ?? 0);
    }
}
