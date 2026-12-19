<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

trait ReadsQueuedMessages
{
    /** @return list<Envelope> */
    private function queuedEnvelopes(string $transportName): array
    {
        $transport = self::getContainer()->get($transportName);
        self::assertInstanceOf(InMemoryTransport::class, $transport);

        return array_values($transport->getSent());
    }
}
