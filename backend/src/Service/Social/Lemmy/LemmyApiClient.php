<?php

declare(strict_types=1);

namespace App\Service\Social\Lemmy;

use App\Service\Foundation\Json\Model\JsonNodeModel;
use App\Service\Outbound\Fetch\Model\ApiRequestModel;
use App\Service\Outbound\Fetch\Model\ApiResponseModel;
use App\Service\Outbound\Fetch\Model\FetchOutcomeModel;
use App\Service\Social\Social\Exception\SocialCredentialsRejectedException;
use App\Service\Social\Social\Exception\SocialNetworkThrottledException;
use App\Service\Social\Social\Exception\SocialNetworkUnreachableException;
use App\Service\Social\Social\Exception\SocialPostNotFoundException;
use App\Service\Social\Social\Exception\SocialPostRefusedException;
use App\Service\Social\Social\PatientApiClient;
use App\Service\Social\Social\Support\NetworkAnswer;
use App\Service\Social\Social\Support\ServerFailure;
use Symfony\Component\HttpFoundation\Response;

final readonly class LemmyApiClient
{
    private const string NETWORK = 'The Lemmy instance';
    private const string REFUSED_SESSION = 'The Lemmy instance refused this session.';
    private const string NOT_FOUND = 'The Lemmy instance cannot find this post.';
    private const string BANNED = 'You are banned from this community.';
    private const string THROTTLED = 'The Lemmy instance asked for fewer requests.';
    private const string LOCKED = 'The post is locked.';
    private const string WRONG_PASSWORD = 'The Lemmy instance refused this username or password.';
    private const string NEEDS_TOTP = 'This Lemmy account needs its two-factor code.';
    private const string WRONG_TOTP = 'The Lemmy instance refused this two-factor code.';
    private const string UNVERIFIED_EMAIL = 'Confirm your email address on the Lemmy instance first.';
    private const string PENDING_APPLICATION = 'The Lemmy instance has not approved this account yet.';
    private const string NO_DOWNVOTES = 'This Lemmy instance does not allow downvotes.';
    private const string NOT_YOUR_POST = 'This is not your post.';
    private const string NOT_YOUR_COMMENT = 'This is not your comment.';
    private const string ALREADY_DELETED = 'The Lemmy instance has already deleted this.';
    private const array ALREADY_DELETED_CODES = ['couldnt_update_post', 'couldnt_update_comment'];

    public function __construct(private PatientApiClient $api)
    {
    }

    /**
     * @throws SocialCredentialsRejectedException
     * @throws SocialPostRefusedException
     * @throws SocialPostNotFoundException
     * @throws SocialNetworkThrottledException
     * @throws SocialNetworkUnreachableException
     */
    public function send(ApiRequestModel $request): ApiResponseModel
    {
        return self::accepted($this->answer($request));
    }

    /**
     * @throws SocialCredentialsRejectedException
     * @throws SocialPostRefusedException
     * @throws SocialPostNotFoundException
     * @throws SocialNetworkThrottledException
     * @throws SocialNetworkUnreachableException
     */
    public function sendDeletion(ApiRequestModel $request): ApiResponseModel
    {
        $answer = $this->answer($request);
        if (!$answer->isSuccessful() && in_array(self::parseErrorCode($answer), self::ALREADY_DELETED_CODES, true)) {
            throw new SocialPostNotFoundException(self::ALREADY_DELETED);
        }

        return self::accepted($answer);
    }

    /**
     * @throws SocialCredentialsRejectedException
     * @throws SocialPostRefusedException
     * @throws SocialPostNotFoundException
     * @throws SocialNetworkThrottledException
     * @throws SocialNetworkUnreachableException
     */
    public static function accepted(ApiResponseModel $answer): ApiResponseModel
    {
        if ($answer->isSuccessful()) {
            return $answer;
        }
        SocialNetworkThrottledException::throwIfThrottled($answer, self::THROTTLED);
        throw self::failure($answer->status, self::parseErrorCode($answer));
    }

    private static function parseErrorCode(ApiResponseModel $answer): ?string
    {
        return JsonNodeModel::fromValue($answer->json())->string('error');
    }

    /**
     * A timeline round knows no refused or missing post: either reads as the instance being unreachable.
     *
     * @throws SocialCredentialsRejectedException
     * @throws SocialNetworkThrottledException
     * @throws SocialNetworkUnreachableException
     */
    public static function acceptedInRound(ApiResponseModel $answer): ApiResponseModel
    {
        try {
            return self::accepted($answer);
        } catch (SocialPostRefusedException | SocialPostNotFoundException $exception) {
            throw SocialNetworkUnreachableException::from($exception);
        }
    }

    /** @throws SocialNetworkUnreachableException only when no answer arrived; any status is returned */
    public static function requireAnswer(FetchOutcomeModel $outcome): ApiResponseModel
    {
        return NetworkAnswer::askNetwork($outcome->answerOrThrow(...), self::NETWORK);
    }

    private static function failure(int $status, ?string $code): \RuntimeException
    {
        return self::findFailureForCode($code) ?? match ($status) {
            Response::HTTP_UNAUTHORIZED => new SocialCredentialsRejectedException(self::REFUSED_SESSION),
            Response::HTTP_NOT_FOUND => new SocialPostNotFoundException(self::NOT_FOUND),
            default => new SocialNetworkUnreachableException(self::NETWORK . ' turned this request down.'),
        };
    }

    private static function findFailureForCode(?string $code): ?\RuntimeException
    {
        return match ($code) {
            'incorrect_login' => new SocialCredentialsRejectedException(self::WRONG_PASSWORD),
            'missing_totp_token' => new SocialCredentialsRejectedException(self::NEEDS_TOTP),
            'incorrect_totp_token' => new SocialCredentialsRejectedException(self::WRONG_TOTP),
            'email_not_verified' => new SocialCredentialsRejectedException(self::UNVERIFIED_EMAIL),
            'registration_application_is_pending'
                => new SocialCredentialsRejectedException(self::PENDING_APPLICATION),
            'not_logged_in' => new SocialCredentialsRejectedException(self::REFUSED_SESSION),
            'downvotes_are_disabled' => new SocialPostRefusedException(self::NO_DOWNVOTES),
            'no_post_edit_allowed' => new SocialPostRefusedException(self::NOT_YOUR_POST),
            'no_comment_edit_allowed' => new SocialPostRefusedException(self::NOT_YOUR_COMMENT),
            'locked', 'post_is_locked' => new SocialPostRefusedException(self::LOCKED),
            'banned_from_community', 'person_is_banned_from_community', 'person_is_banned_from_site'
                => new SocialPostRefusedException(self::BANNED),
            'couldnt_find_object', 'couldnt_find_post', 'couldnt_find_comment', 'deleted'
                => new SocialPostNotFoundException(self::NOT_FOUND),
            'rate_limit_error' => new SocialNetworkThrottledException(self::THROTTLED),
            default => null,
        };
    }

    /** @throws SocialNetworkUnreachableException when no answer arrived or the instance answered 5xx */
    private function answer(ApiRequestModel $request): ApiResponseModel
    {
        $answer = NetworkAnswer::fetchAnswer($request, $this->api->send(...), self::NETWORK, $request->host());
        ServerFailure::throwIfServerError($request, $answer, $request->host());

        return $answer;
    }
}
