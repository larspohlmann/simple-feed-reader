<?php

declare(strict_types=1);

namespace App\Service\Outbound\Fetch;

use App\Service\Foundation\Crypto\Exception\SecretUnreadableException;
use App\Service\Outbound\Fetch\EgressProxySource\EgressProxySourceInterface;
use App\Service\Outbound\Fetch\Exception\DirectRouteUnavailableException;
use App\Service\Outbound\Fetch\Exception\ProxiedAttemptFailedException;
use App\Service\Outbound\Fetch\Exception\RequestMayHaveLeftException;
use App\Service\Outbound\Fetch\Model\GuardedUrlModel;
use App\Service\Outbound\Fetch\Model\ProxyConfigModel;
use App\Service\Outbound\Fetch\Model\RepeatSafety;
use App\Service\Outbound\Fetch\Pass\FailoverRequest;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Sends a guard-validated request over the egress proxy first, then over each pinned address family. Happy eyeballs
 * races only at TCP connect, so a reset after connect or a route-specific error status needs this.
 */
final readonly class FailoverRequestSender
{
    public function __construct(
        private HttpClientInterface $httpClient,
        private EgressProxySourceInterface $egressProxySource,
        private CrossFamilyFailover $failover,
    ) {
    }

    /**
     * @param array<string, mixed> $options any `resolve` is overridden per family attempt
     *
     * @throws TransportExceptionInterface when the proxied attempt fails without fallback, or the last family fails
     */
    public function send(string $method, string $url, GuardedUrlModel $guarded, array $options): ResponseInterface
    {
        return $this->sendWithFailover(
            new FailoverRequest(RepeatSafety::fromMethod($method), $method, $url, $guarded, $options),
        );
    }

    /**
     * A request its caller knows changes nothing keeps the failover a read gets, whatever its method.
     *
     * @param array<string, mixed> $options any `resolve` is overridden per family attempt
     *
     * @throws TransportExceptionInterface when the proxied attempt fails without fallback, or the last family fails
     */
    public function sendRepeatable(
        string $method,
        string $url,
        GuardedUrlModel $guarded,
        array $options,
    ): ResponseInterface {
        return $this->sendWithFailover(
            new FailoverRequest(RepeatSafety::Repeatable, $method, $url, $guarded, $options),
        );
    }

    private function sendWithFailover(FailoverRequest $request): ResponseInterface
    {
        $proxy = $this->egressProxyOrFail();
        if (null === $proxy) {
            return $this->sendPinnedFamilies($request);
        }

        try {
            return $this->attemptProxied($request, $proxy);
        } catch (ProxiedAttemptFailedException) {
            return $this->sendPinnedFamilies($request);
        }
    }

    /**
     * For a proxied answer only the caller can tell is a refusal of the proxy's egress, as no status says so.
     *
     * @param array<string, mixed> $options any `resolve` is overridden per family attempt
     *
     * @throws DirectRouteUnavailableException when no proxy is configured or its direct fallback is off
     * @throws TransportExceptionInterface     when the egress cannot be resolved, or the last family fails
     */
    public function sendDirectAfterProxyRefusal(
        string $method,
        string $url,
        GuardedUrlModel $guarded,
        array $options,
    ): ResponseInterface {
        return $this->sendDirect(
            new FailoverRequest(RepeatSafety::fromMethod($method), $method, $url, $guarded, $options),
        );
    }

    /**
     * The direct retry of a request its caller knows changes nothing keeps the failover a read gets.
     *
     * @param array<string, mixed> $options any `resolve` is overridden per family attempt
     *
     * @throws DirectRouteUnavailableException when no proxy is configured or its direct fallback is off
     * @throws TransportExceptionInterface     when the egress cannot be resolved, or the last family fails
     */
    public function sendRepeatableDirectAfterProxyRefusal(
        string $method,
        string $url,
        GuardedUrlModel $guarded,
        array $options,
    ): ResponseInterface {
        return $this->sendDirect(new FailoverRequest(RepeatSafety::Repeatable, $method, $url, $guarded, $options));
    }

    private function sendDirect(FailoverRequest $request): ResponseInterface
    {
        $proxy = $this->egressProxyOrFail();
        if (null === $proxy) {
            throw DirectRouteUnavailableException::withoutAProxy($request->url);
        }
        if (!$proxy->directFallback) {
            throw DirectRouteUnavailableException::withoutFallback($request->url);
        }

        return $this->sendPinnedFamilies($request);
    }

    /**
     * An unreadable proxy password is a transport failure, never a fall-through to a direct request, which would leak
     * the server IP the proxy hides. Callers already report transport errors, so it cannot escape as a 500.
     *
     * @throws TransportExceptionInterface when the egress cannot be resolved
     */
    private function egressProxyOrFail(): ?ProxyConfigModel
    {
        try {
            return $this->egressProxySource->egressProxy();
        } catch (SecretUnreadableException $exception) {
            throw new TransportException(
                sprintf('The instance egress proxy is unusable: %s', $exception->getMessage()),
                previous: $exception,
            );
        }
    }

    /**
     * @throws ProxiedAttemptFailedException when direct fallback is on and warranted
     * @throws TransportExceptionInterface   when direct fallback is unavailable
     */
    private function attemptProxied(FailoverRequest $request, ProxyConfigModel $proxy): ResponseInterface
    {
        $repeatSafety = $request->repeatSafety;
        $response = $this->httpClient->request($request->method, $request->url, $request->buildProxiedOptions($proxy));

        try {
            $status = $response->getStatusCode();
        } catch (TransportExceptionInterface $transportError) {
            $response->cancel();
            // With fallback off, going direct would leak the real server IP the proxy hides.
            $mayGoDirect = $proxy->directFallback
                && $this->failover->allowsRetryAfterFailure($repeatSafety, $response, $transportError);
            if (!$mayGoDirect) {
                throw $this->buildSurfacedError($repeatSafety, $response, $transportError);
            }

            throw new ProxiedAttemptFailedException(previous: $transportError);
        }

        // A CDN/WAF refusal of the proxy's egress IP may still be served directly, but only with fallback on.
        if ($proxy->directFallback && $this->failover->allowsRetryAfterStatus($repeatSafety, $status)) {
            $response->cancel();

            throw new ProxiedAttemptFailedException();
        }

        return $response;
    }

    /** @throws TransportExceptionInterface when the final family's connection fails */
    private function sendPinnedFamilies(FailoverRequest $request): ResponseInterface
    {
        $repeatSafety = $request->repeatSafety;
        $finalAttempt = $request->pinnedAttemptCount() - 1;

        for ($index = 0; $index <= $finalAttempt; $index++) {
            $response = $this->httpClient->request(
                $request->method,
                $request->url,
                $request->buildPinnedOptions($index),
            );
            $canFailOver = $index < $finalAttempt;

            try {
                // Block until the status line arrives: a family that resets after
                // the TCP connect throws here.
                $status = $response->getStatusCode();
            } catch (TransportExceptionInterface $transportError) {
                $response->cancel();
                if (
                    $canFailOver
                    && $this->failover->allowsRetryAfterFailure($repeatSafety, $response, $transportError)
                ) {
                    continue;
                }

                throw $this->buildSurfacedError($repeatSafety, $response, $transportError);
            }

            if ($canFailOver && $this->failover->allowsRetryAfterStatus($repeatSafety, $status)) {
                $response->cancel();

                continue;
            }

            return $response;
        }

        throw new \LogicException('A non-empty attempt list always returns or throws on its final family.');
    }

    private function buildSurfacedError(
        RepeatSafety $repeatSafety,
        ResponseInterface $failed,
        TransportExceptionInterface $transportError,
    ): TransportExceptionInterface {
        return $this->failover->isPossiblyDelivered($repeatSafety, $failed, $transportError)
            ? new RequestMayHaveLeftException($transportError->getMessage(), previous: $transportError)
            : $transportError;
    }
}
