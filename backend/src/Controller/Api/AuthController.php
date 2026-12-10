<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Controller\Attribute\ListCacheEffect;
use App\Dto\Auth\PasswordResetConfirmRequest;
use App\Dto\Auth\PasswordResetRequest;
use App\Dto\Auth\RegisterRequest;
use App\Dto\Auth\VerifyEmailRequest;
use App\Http\AltchaChallengeJson;
use App\Service\Foundation\RateLimit\RateLimitGuard;
use App\Service\Identity\Auth\AltchaService;
use App\Service\Identity\Auth\EmailVerifier;
use App\Service\Identity\Auth\RegistrationPolicy;
use App\Service\Identity\Auth\RegistrationService;
use App\Service\Library\ListCache\Model\ListCacheWriteEffect;
use Psr\Cache\InvalidArgumentException;
use Random\RandomException;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/api/auth')]
final readonly class AuthController
{
    public function __construct(
        private RegistrationService $registration,
        private EmailVerifier $emailVerifier,
        private RegistrationPolicy $policy,
        private AltchaService $altcha,
        private RateLimitGuard $rateLimitGuard,
        #[Target]
        private RateLimiterFactoryInterface $registrationLimiter,
        #[Target]
        private RateLimiterFactoryInterface $passwordResetRequestLimiter,
    ) {
    }

    /**
     * Never executed: the json_login listener intercepts the request and the
     * success/failure handlers write the response. The route exists so the
     * firewall's check_path resolves and so a GET returns 405, not 404.
     */
    #[ListCacheEffect(ListCacheWriteEffect::None)]
    #[Route('/login', name: 'api_auth_login', methods: ['POST'])]
    public function login(): JsonResponse
    {
        throw new \LogicException('Handled by the json_login listener.');
    }

    /**
     * @throws RandomException
     */
    #[Route('/altcha-challenge', name: 'api_auth_altcha_challenge', methods: ['GET'])]
    public function altchaChallenge(): JsonResponse
    {
        return new JsonResponse(AltchaChallengeJson::from($this->altcha->createChallenge()));
    }

    /**
     * @throws RandomException
     * @throws TransportExceptionInterface
     * @throws InvalidArgumentException
     */
    #[ListCacheEffect(ListCacheWriteEffect::None)]
    #[Route('/register', name: 'api_auth_register', methods: ['POST'])]
    public function register(#[MapRequestPayload] RegisterRequest $request, Request $httpRequest): JsonResponse
    {
        // Limit before the ALTCHA check: the cap is on requests, not successes, or junk would be free and the limiter
        // an oracle of which requests reached the mailer.
        $this->rateLimitGuard->enforceForClient($this->registrationLimiter, $httpRequest->getClientIp());

        $this->altcha->requireSolved($request->altcha);

        $this->registration->register($request->email, $request->password, $request->locale);

        // The instance-wide status a new signup gets, identical for a taken address, so it is no existence oracle.
        return new JsonResponse(
            ['status' => $this->policy->prospectiveStatusForEmailSignup()->value],
            Response::HTTP_ACCEPTED,
        );
    }

    #[ListCacheEffect(ListCacheWriteEffect::None)]
    #[Route('/verify-email', name: 'api_auth_verify_email', methods: ['POST'])]
    public function verifyEmail(#[MapRequestPayload] VerifyEmailRequest $request): JsonResponse
    {
        return new JsonResponse(['status' => $this->emailVerifier->verify($request->token)->value]);
    }

    /**
     * @throws TransportExceptionInterface
     * @throws RandomException
     * @throws InvalidArgumentException
     */
    #[ListCacheEffect(ListCacheWriteEffect::None)]
    #[Route('/password-reset-request', name: 'api_auth_password_reset_request', methods: ['POST'])]
    public function passwordResetRequest(
        #[MapRequestPayload] PasswordResetRequest $request,
        Request $httpRequest,
    ): JsonResponse {
        // Limit before the ALTCHA check, for the same oracle-avoidance reason as
        // register().
        $this->rateLimitGuard->enforceForClient($this->passwordResetRequestLimiter, $httpRequest->getClientIp());

        $this->altcha->requireSolved($request->altcha);

        $this->registration->requestPasswordReset($request->email);

        // Unconditionally "sent": whether an account exists is not public.
        return new JsonResponse(['status' => 'sent']);
    }

    #[ListCacheEffect(ListCacheWriteEffect::None)]
    #[Route('/password-reset', name: 'api_auth_password_reset', methods: ['POST'])]
    public function passwordReset(#[MapRequestPayload] PasswordResetConfirmRequest $request): JsonResponse
    {
        $this->registration->resetPassword($request->token, $request->password);

        return new JsonResponse(['status' => 'reset']);
    }
}
