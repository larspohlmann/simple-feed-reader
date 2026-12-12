<?php

declare(strict_types=1);

namespace App\Service\Curation\Summary\Pass;

use App\Service\Curation\Recommendation\Llm\Completion\CompletionStreamObserver\CompletionStreamObserverInterface;
use App\Service\Curation\Recommendation\Run\Model\CallProgressModel;
use App\Service\Curation\Summary\SummaryTextListener\SummaryTextListenerInterface;

/** Hands one generation's growing answer to its listener until the listener first fails: the reader left. */
final class SummaryStreamObserver implements CompletionStreamObserverInterface
{
    private string $forwardedText = '';

    private bool $listenerGone = false;

    public function __construct(private readonly SummaryTextListenerInterface $listener)
    {
    }

    public function streamProgressed(CallProgressModel $progress): void
    {
        if ($this->listenerGone || \strlen($progress->answerSoFar) <= \strlen($this->forwardedText)) {
            return;
        }
        $this->forwardedText = $progress->answerSoFar;

        try {
            $this->listener->textGrew($progress->answerSoFar);
        } catch (\Exception) {
            $this->listenerGone = true;
        }
    }
}
