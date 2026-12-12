<?php

declare(strict_types=1);

namespace App\Http;

use App\Entity\ArticleSummary;
use App\Http\Problem\ProblemCatalog;
use Symfony\Component\HttpFoundation\EventStreamResponse;
use Symfony\Component\HttpFoundation\ServerEvent;

/** A summary as server-sent events: `delta` while it grows, then `done` with the saved summary, or `error`. */
final readonly class SummaryEventStream
{
    private const string DELTA = 'delta';
    private const string DONE = 'done';
    private const string ERROR = 'error';

    public function __construct(private ProblemCatalog $problems)
    {
    }

    /** @param \Closure(\Closure(string): void): ArticleSummary $write */
    public function respond(string $path, \Closure $write): EventStreamResponse
    {
        return new EventStreamResponse(
            function (EventStreamResponse $response) use ($path, $write): void {
                // The call is paid for: a reader who leaves mid-way still finds the summary saved.
                ignore_user_abort(true);
                $response->sendEvent($this->runWriteToFinalEvent($path, $write, $response));
            },
        );
    }

    /** @param \Closure(\Closure(string): void): ArticleSummary $write */
    private function runWriteToFinalEvent(string $path, \Closure $write, EventStreamResponse $response): ServerEvent
    {
        try {
            $summary = $write(static function (string $textSoFar) use ($response): void {
                $response->sendEvent(self::buildEvent(self::DELTA, ['text' => $textSoFar]));
            });
        } catch (\Throwable $exception) {
            $resolved = $this->problems->resolve($exception, $path);

            return self::buildEvent(self::ERROR, [...$resolved->problem->toArray(), ...$resolved->extensions]);
        }

        return self::buildEvent(self::DONE, ArticleSummaryJson::saved($summary));
    }

    /** @param array<string, mixed>|null $payload */
    private static function buildEvent(string $type, ?array $payload): ServerEvent
    {
        return new ServerEvent(json_encode($payload, \JSON_THROW_ON_ERROR | \JSON_INVALID_UTF8_SUBSTITUTE), $type);
    }
}
