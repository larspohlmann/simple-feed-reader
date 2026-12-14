<?php

declare(strict_types=1);

namespace App\Service\Outbound\Fetch\Pass;

use App\Service\Outbound\Fetch\Model\GuardedUrlModel;
use App\Service\Outbound\Fetch\Model\ProxyConfigModel;
use App\Service\Outbound\Fetch\Model\RepeatSafety;
use App\Service\Outbound\Fetch\Support\EgressOptions;

/** One guard-validated request on its way through the proxy and the pinned address families. */
final readonly class FailoverRequest
{
    /** @param array<string, mixed> $options any `resolve` is overridden per family attempt */
    public function __construct(
        public RepeatSafety $repeatSafety,
        public string $method,
        public string $url,
        private GuardedUrlModel $guarded,
        private array $options,
    ) {
    }

    /** @param array<string, mixed> $options */
    public static function fromMethod(string $method, string $url, GuardedUrlModel $guarded, array $options): self
    {
        return new self(RepeatSafety::fromMethod($method), $method, $url, $guarded, $options);
    }

    /** @param array<string, mixed> $options */
    public static function fromRepeatableMethod(
        string $method,
        string $url,
        GuardedUrlModel $guarded,
        array $options,
    ): self {
        return new self(RepeatSafety::Repeatable, $method, $url, $guarded, $options);
    }

    /** @return array<string, mixed> */
    public function buildProxiedOptions(ProxyConfigModel $proxy): array
    {
        return EgressOptions::merge($this->options, EgressOptions::proxied($proxy));
    }

    /** @return array<string, mixed> */
    public function buildPinnedOptions(int $pinAttempt): array
    {
        return EgressOptions::merge($this->options, EgressOptions::pinned($this->guarded, $pinAttempt));
    }

    public function finalPinnedAttempt(): int
    {
        return \count($this->guarded->pinnedAddressAttempts()) - 1;
    }
}
