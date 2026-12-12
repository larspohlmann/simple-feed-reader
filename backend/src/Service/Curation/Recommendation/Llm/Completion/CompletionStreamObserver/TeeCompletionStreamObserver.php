<?php

declare(strict_types=1);

namespace App\Service\Curation\Recommendation\Llm\Completion\CompletionStreamObserver;

use App\Service\Curation\Recommendation\Run\Model\CallProgressModel;

/** Reports every chunk to two observers, the first before the second. */
final readonly class TeeCompletionStreamObserver implements CompletionStreamObserverInterface
{
    public function __construct(
        private CompletionStreamObserverInterface $first,
        private CompletionStreamObserverInterface $second,
    ) {
    }

    public function streamProgressed(CallProgressModel $progress): void
    {
        $this->first->streamProgressed($progress);
        $this->second->streamProgressed($progress);
    }
}
