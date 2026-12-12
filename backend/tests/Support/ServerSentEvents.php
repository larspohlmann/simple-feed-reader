<?php

declare(strict_types=1);

namespace App\Tests\Support;

use PHPUnit\Framework\Assert;

final class ServerSentEvents
{
    private function __construct()
    {
    }

    /** @return list<array{event: string, data: array<string, mixed>}> */
    public static function parse(string $body): array
    {
        $events = [];
        foreach (preg_split('/\n\n/', trim($body)) ?: [] as $block) {
            $events[] = self::parseBlock($block);
        }

        return $events;
    }

    /** @return array{event: string, data: array<string, mixed>} */
    public static function parseLast(string $body): array
    {
        $last = array_last(self::parse($body));
        Assert::assertNotNull($last, 'The stream sent no event.');

        return $last;
    }

    /** @return list<string> */
    public static function parseNames(string $body): array
    {
        return array_map(static fn (array $event): string => $event['event'], self::parse($body));
    }

    /** @return array{event: string, data: array<string, mixed>} */
    private static function parseBlock(string $block): array
    {
        $event = '';
        $dataLines = [];
        foreach (explode("\n", $block) as $line) {
            if (str_starts_with($line, 'event: ')) {
                $event = substr($line, strlen('event: '));
            } elseif (str_starts_with($line, 'data: ')) {
                $dataLines[] = substr($line, strlen('data: '));
            }
        }
        Assert::assertCount(1, $dataLines, 'Every event carries one JSON line of data.');
        $payload = json_decode($dataLines[0], true, flags: \JSON_THROW_ON_ERROR);
        Assert::assertIsArray($payload);

        /** @var array<string, mixed> $payload */
        return ['event' => $event, 'data' => $payload];
    }
}
