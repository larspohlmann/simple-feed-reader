<?php

declare(strict_types=1);

namespace App\Service\Social\Social\Exception;

final class SocialNetworkUnavailableException extends SocialServiceFailureException
{
    public static function naming(string $serviceName, int $status): self
    {
        return new self(
            $serviceName,
            self::formatMessage($serviceName),
            self::buildAnsweredCause($serviceName, $status),
        );
    }

    /**
     * For an upload a post will refer to: it publishes nothing, so losing its answer means nothing was posted.
     *
     * @template Result
     *
     * @param \Closure(): Result $upload
     *
     * @return Result
     */
    public static function whileUploading(\Closure $upload): mixed
    {
        try {
            return $upload();
        } catch (SocialWriteOutcomeUnknownException $unknown) {
            throw new self($unknown->serviceName, self::formatMessage($unknown->serviceName), $unknown);
        }
    }

    private static function formatMessage(string $serviceName): string
    {
        return sprintf(
            "%s isn't responding right now — it's probably overloaded. Try again in a minute.",
            $serviceName,
        );
    }
}
