<?php

declare(strict_types=1);

namespace App\Service\Curation\Summary\Pass;

use App\Service\Curation\Recommendation\Llm\Completion\CompletionStreamObserver\CompletionStreamObserverInterface;
use App\Service\Curation\Recommendation\Run\Model\CallProgressModel;
use App\Service\Curation\Summary\Support\SummaryText;

/** Hands one generation's growing summary on, read like the final answer, until handing it on first fails: the reader left. */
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
        $textSoFar = SummaryText::fromAnswer($progress->answerSoFar);
        if ($this->readerGone || \strlen($textSoFar) <= $this->forwardedLength) {
            return;
        }
        $this->forwardedLength = \strlen($textSoFar);

        try {
            ($this->onTextGrew)($textSoFar);
        } catch (\Exception) {
            $this->readerGone = true;
        }
    }
}
