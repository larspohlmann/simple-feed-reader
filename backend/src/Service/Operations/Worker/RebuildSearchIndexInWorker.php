<?php

declare(strict_types=1);

namespace App\Service\Operations\Worker;

use App\Message\RebuildSearchIndex;
use App\Service\Library\Search\Exception\SearchEngineUnavailableException;
use App\Service\Library\Search\Exception\SearchIndexQueueStuckException;
use App\Service\Library\Search\SearchIndexRebuild;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;

#[AsMessageHandler]
final readonly class RebuildSearchIndexInWorker
{
    public function __construct(private SearchIndexRebuild $rebuild)
    {
    }

    /**
     * @throws SearchEngineUnavailableException
     * @throws UnrecoverableMessageHandlingException
     */
    public function __invoke(RebuildSearchIndex $message): void
    {
        try {
            $this->rebuild->rebuild();
        } catch (SearchIndexQueueStuckException $exception) {
            throw new UnrecoverableMessageHandlingException($exception->getMessage(), 0, $exception);
        }
    }
}
