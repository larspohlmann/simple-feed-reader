<?php

declare(strict_types=1);

namespace App\Service\Operations\SelfUpdate\Model;

final readonly class UpdateRequestModel
{
    public function __construct(
        public string $id,
        public string $requestedBy,
        public \DateTimeImmutable $requestedAt,
        public UpdateRequestKind $kind,
        public ?RedisDecision $redis = null,
    ) {
    }

    public function toStateFileJson(): string
    {
        return json_encode([
            'id' => $this->id,
            'requestedBy' => $this->requestedBy,
            'requestedAt' => $this->requestedAt->format(\DATE_ATOM),
            'kind' => $this->kind->value,
            ...(null === $this->redis ? [] : ['redis' => $this->redis->value]),
        ], \JSON_THROW_ON_ERROR);
    }
}
