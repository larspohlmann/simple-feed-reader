<?php

declare(strict_types=1);

namespace App\Service\Social\Mastodon;

use App\Entity\SocialAccount;
use App\Service\Outbound\Fetch\Model\ApiRequestModel;
use App\Service\Social\Media\Exception\MediaStillProcessingException;
use App\Service\Social\Media\MediaProcessingWait;
use App\Service\Social\Publishing\Exception\SocialMediaRefusedException;
use App\Service\Social\Social\Exception\SocialPostNotFoundException;
use App\Service\Social\Social\Exception\SocialPostRefusedException;
use Symfony\Component\HttpFoundation\Response;

/** Waits for an upload the instance is still converting: a video, or a GIF becoming a gifv. */
final readonly class MastodonMediaReadiness
{
    private const string MEDIA = '/api/v1/media/';

    public function __construct(
        private MastodonAccountApi $mastodon,
        private MediaProcessingWait $wait,
    ) {
    }

    /**
     * @throws MediaStillProcessingException when it is not ready after the last attempt
     * @throws SocialMediaRefusedException carrying the instance's reason when it cannot process the upload
     * @throws SocialPostNotFoundException when the instance no longer knows the upload
     */
    public function awaitReady(SocialAccount $account, string $mediaId): void
    {
        $outcome = $this->wait->awaitResult(
            fn (): true|SocialMediaRefusedException|SocialPostNotFoundException|null
                => $this->findOutcome($account, $mediaId),
            'Mastodon is still processing the video. Try again shortly.',
        );
        if (true !== $outcome) {
            throw $outcome;
        }
    }

    /** A failure is returned and thrown outside the wait, so callers' catches are known to be reachable. */
    private function findOutcome(
        SocialAccount $account,
        string $mediaId,
    ): true|SocialMediaRefusedException|SocialPostNotFoundException|null {
        $request = ApiRequestModel::get($account->getServiceUrl() . self::MEDIA . rawurlencode($mediaId));
        try {
            $status = $this->mastodon->writeAs($account, $request, MastodonAccountApi::MEDIA_SCOPE)->status;
        } catch (SocialPostRefusedException $exception) {
            return new SocialMediaRefusedException($exception->getMessage(), 0, $exception);
        } catch (SocialPostNotFoundException $exception) {
            return $exception;
        }

        return Response::HTTP_PARTIAL_CONTENT === $status ? null : true;
    }
}
