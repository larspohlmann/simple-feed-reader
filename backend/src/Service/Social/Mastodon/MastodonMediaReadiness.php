<?php

declare(strict_types=1);

namespace App\Service\Social\Mastodon;

use App\Entity\SocialAccount;
use App\Service\Outbound\Fetch\Model\ApiRequestModel;
use App\Service\Social\Media\Exception\MediaStillProcessingException;
use App\Service\Social\Publishing\Exception\SocialMediaRefusedException;
use App\Service\Social\Social\Exception\SocialPostRefusedException;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Response;

/** Waits for an uploaded image the instance is still converting, such as a GIF becoming a gifv. */
final readonly class MastodonMediaReadiness
{
    private const string MEDIA = '/api/v1/media/';
    private const int SECONDS_BETWEEN_ATTEMPTS = 1;

    public function __construct(
        private MastodonAccountApi $mastodon,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws SocialMediaRefusedException when the instance refuses the media
     * @throws MediaStillProcessingException when it is not ready after the last attempt
     */
    public function awaitReady(SocialAccount $account, string $mediaId): void
    {
        $deadline = $this->clock->now()->modify(sprintf('+%d seconds', MediaStillProcessingException::POLL_SECONDS));
        do {
            if (Response::HTTP_PARTIAL_CONTENT !== $this->askStatus($account, $mediaId)) {
                return;
            }
            $isLastAttempt = $this->clock->now() >= $deadline;
            if (!$isLastAttempt) {
                $this->clock->sleep(self::SECONDS_BETWEEN_ATTEMPTS);
            }
        } while (!$isLastAttempt);

        throw new MediaStillProcessingException('Mastodon is still processing the animation. Try again shortly.');
    }

    private function askStatus(SocialAccount $account, string $mediaId): int
    {
        $request = ApiRequestModel::get($account->getServiceUrl() . self::MEDIA . rawurlencode($mediaId));
        try {
            return $this->mastodon->writeAs($account, $request, MastodonAccountApi::MEDIA_SCOPE)->status;
        } catch (SocialPostRefusedException $exception) {
            throw new SocialMediaRefusedException('Mastodon refused this image.', 0, $exception);
        }
    }
}
