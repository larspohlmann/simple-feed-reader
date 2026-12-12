<?php

declare(strict_types=1);

namespace App\Service\Curation\Summary\Pass;

use App\Service\Curation\Recommendation\Llm\Completion\CompletionStreamObserver\CompletionStreamObserverInterface;
use App\Service\Curation\Recommendation\Run\Model\CallProgressModel;

/** Hands one generation's growing answer on until handing it on first fails: the reader left. */
final class SummaryStreamObserver implements CompletionStreamObserverInterface
{
    private int $forwardedLength = 0;

    private bool $readerGone = false;

    /** @param \Closure(string): void $onTextGrew */
    public function __construct(private readonly \Closure $onTextGrew)
    {
    }

    public function streamProgressed(CallProgressModel $progress): void
    {
        if ($this->readerGone || \strlen($progress->answerSoFar) <= $this->forwardedLength) {
            return;
        }
        $this->forwardedLength = \strlen($progress->answerSoFar);

        try {
            ($this->onTextGrew)($progress->answerSoFar);
        } catch (\Exception) {
            $this->readerGone = true;
        }
    }
}
