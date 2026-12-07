<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\Response;

/** The per-user state of entries, read through POST /api/entries/state. For a kernel test case. */
trait ReadsEntryStates
{
    /**
     * @param array<string, string> $headers
     * @param list<int> $entryIds
     *
     * @return array<int, array<mixed>> the state rows by entry id
     */
    private function fetchEntryStates(KernelBrowser $client, array $headers, array $entryIds): array
    {
        $client->request(
            'POST',
            '/api/entries/state',
            server: $headers + ['CONTENT_TYPE' => 'application/json'],
            content: json_encode(['ids' => $entryIds], \JSON_THROW_ON_ERROR),
        );
        self::assertSame(Response::HTTP_OK, $client->getResponse()->getStatusCode());
        $body = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        self::assertIsArray($body['states']);

        $byId = [];
        foreach ($body['states'] as $state) {
            self::assertIsArray($state);
            self::assertIsInt($state['id']);
            $byId[$state['id']] = $state;
        }

        return $byId;
    }
}
