<?php

declare(strict_types=1);

namespace App\Service\Social\Media;

use App\Service\Social\Media\Exception\MediaStillProcessingException;
use Symfony\Component\Clock\ClockInterface;

/** Asks again once a second for up to 30 seconds while a network is still converting an upload. */
final readonly class MediaProcessingWait
{
    private const int WAIT_SECONDS = 30;
    private const int SECONDS_BETWEEN_ATTEMPTS = 1;

    public function __construct(private ClockInterface $clock)
    {
    }

    /**
     * @template Result
     *
     * @param \Closure(): (Result|null) $attempt returns null while the network is still processing
     *
     * @return Result
     *
     * @throws MediaStillProcessingException when the last attempt still returns null
     */
    public function awaitResult(\Closure $attempt, string $stillProcessingMessage): mixed
    {
        $deadline = $this->clock->now()->modify(sprintf('+%d seconds', self::WAIT_SECONDS));
        do {
            $result = $attempt();
            if (null !== $result) {
                return $result;
            }
            $isLastAttempt = $this->clock->now() >= $deadline;
            if (!$isLastAttempt) {
                $this->clock->sleep(self::SECONDS_BETWEEN_ATTEMPTS);
            }
        } while (!$isLastAttempt);

        throw new MediaStillProcessingException($stillProcessingMessage);
    }
}
