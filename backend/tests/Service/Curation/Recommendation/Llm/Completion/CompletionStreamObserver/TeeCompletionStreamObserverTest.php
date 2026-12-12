<?php

declare(strict_types=1);

namespace App\Tests\Service\Curation\Recommendation\Llm\Completion\CompletionStreamObserver;

use App\Service\Curation\Recommendation\Llm\Completion\CompletionStreamObserver\CompletionStreamObserverInterface;
use App\Service\Curation\Recommendation\Llm\Completion\CompletionStreamObserver\TeeCompletionStreamObserver;
use App\Service\Curation\Recommendation\Run\Model\CallProgressModel;
use PHPUnit\Framework\TestCase;

final class TeeCompletionStreamObserverTest extends TestCase
{
    public function testTeeReportsToBothInOrder(): void
    {
        $order = new \ArrayObject();
        $progress = new CallProgressModel('Hello', 5);

        $tee = new TeeCompletionStreamObserver(
            $this->observerNoting('first', $order),
            $this->observerNoting('second', $order),
        );
        $tee->streamProgressed($progress);

        self::assertSame([['first', $progress], ['second', $progress]], $order->getArrayCopy());
    }

    /** @param \ArrayObject<int, array{string, CallProgressModel}> $order */
    private function observerNoting(string $name, \ArrayObject $order): CompletionStreamObserverInterface
    {
        return new class ($name, $order) implements CompletionStreamObserverInterface {
            /** @param \ArrayObject<int, array{string, CallProgressModel}> $order */
            public function __construct(private readonly string $name, private readonly \ArrayObject $order)
            {
            }

            public function streamProgressed(CallProgressModel $progress): void
            {
                $this->order->append([$this->name, $progress]);
            }
        };
    }
}
