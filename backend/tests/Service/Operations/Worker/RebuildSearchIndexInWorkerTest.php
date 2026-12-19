<?php

declare(strict_types=1);

namespace App\Tests\Service\Operations\Worker;

use App\Message\RebuildSearchIndex;
use App\Service\Library\Search\Exception\SearchEngineUnavailableException;
use App\Service\Library\Search\Exception\SearchIndexQueueStuckException;
use App\Service\Library\Search\Index\SearchIndexWriter\SearchIndexWriterInterface;
use App\Service\Operations\Worker\RebuildSearchIndexInWorker;
use App\Tests\DbTestCase;
use App\Tests\Service\Library\Search\RecordingSearchIndexWriter;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/** Through the real bus, as messenger:consume does: the queued message is received from its transport and handled. */
final class RebuildSearchIndexInWorkerTest extends DbTestCase
{
    private function bus(): MessageBusInterface
    {
        $bus = self::getContainer()->get(MessageBusInterface::class);
        self::assertInstanceOf(MessageBusInterface::class, $bus);

        return $bus;
    }

    private function consumeQueuedRebuild(): Envelope
    {
        $this->bus()->dispatch(new RebuildSearchIndex());

        $transport = self::getContainer()->get('messenger.transport.search_rebuild');
        self::assertInstanceOf(InMemoryTransport::class, $transport);
        $received = [...$transport->get()];
        self::assertCount(1, $received);

        return $this->bus()->dispatch($received[0]->with(new ReceivedStamp('search_rebuild')));
    }

    public function testTheWorkerRebuildsTheIndexFromTheQueuedMessage(): void
    {
        $writer = new RecordingSearchIndexWriter();
        self::getContainer()->set(SearchIndexWriterInterface::class, $writer);

        $handled = $this->consumeQueuedRebuild()->last(HandledStamp::class);

        self::assertInstanceOf(HandledStamp::class, $handled);
        self::assertStringStartsWith(RebuildSearchIndexInWorker::class, $handled->getHandlerName());
        self::assertSame(['configure', 'clear', 'awaitQueuedWrites', 'compact'], $writer->calls);
    }

    public function testAnUnavailableEngineFailsTheMessageSoMessengerRetriesIt(): void
    {
        self::getContainer()->set(
            SearchIndexWriterInterface::class,
            new RecordingSearchIndexWriter(new SearchEngineUnavailableException('down')),
        );

        try {
            $this->consumeQueuedRebuild();
            self::fail('A failed rebuild must fail its message.');
        } catch (HandlerFailedException $exception) {
            self::assertInstanceOf(SearchEngineUnavailableException::class, $exception->getPrevious());
        }
    }

    public function testAStuckQueueFailsTheMessageWithoutRetries(): void
    {
        $stuck = new SearchIndexQueueStuckException('stuck');
        self::getContainer()->set(SearchIndexWriterInterface::class, new RecordingSearchIndexWriter($stuck));

        try {
            $this->consumeQueuedRebuild();
            self::fail('A stuck queue must fail its message.');
        } catch (HandlerFailedException $exception) {
            $unrecoverable = $exception->getPrevious();
            self::assertInstanceOf(UnrecoverableMessageHandlingException::class, $unrecoverable);
            self::assertSame($stuck, $unrecoverable->getPrevious());
        }
    }
}
