<?php

declare(strict_types=1);

namespace App\Service\Operations\Worker;

use App\Message\RebuildSearchIndex;
use App\Service\Library\Search\Exception\SearchEngineUnavailableException;
use App\Service\Library\Search\SearchIndexRebuild;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class RebuildSearchIndexInWorker
{
    public function __construct(private SearchIndexRebuild $rebuild)
    {
    }

    /**
     * @throws SearchEngineUnavailableException
     */
    public function __invoke(RebuildSearchIndex $message): void
    {
        $this->rebuild->rebuild();
    }
}
