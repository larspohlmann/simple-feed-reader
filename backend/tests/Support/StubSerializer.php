<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;
use Symfony\Component\Serializer\SerializerInterface;

/** Answers every call with its one result, or throws it when it is a throwable. */
final readonly class StubSerializer implements SerializerInterface, NormalizerInterface, DenormalizerInterface
{
    public function __construct(private mixed $result)
    {
    }

    public function serialize(mixed $data, string $format, array $context = []): string
    {
        throw new \LogicException('Backup lines are never serialized in one step.');
    }

    public function deserialize(mixed $data, string $type, string $format, array $context = []): mixed
    {
        throw new \LogicException('Backup lines are never deserialized in one step.');
    }

    /** @param array<string, mixed> $context */
    public function normalize(
        mixed $data,
        ?string $format = null,
        array $context = [],
    ): array|string|int|float|bool|\ArrayObject|null {
        $result = $this->answer();
        if (!\is_array($result) && !\is_string($result)) {
            throw new \LogicException('A stubbed normalization answers an array or a string.');
        }

        return $result;
    }

    /** @param array<string, mixed> $context */
    public function supportsNormalization(mixed $data, ?string $format = null, array $context = []): bool
    {
        return true;
    }

    /** @param array<string, mixed> $context */
    public function denormalize(mixed $data, string $type, ?string $format = null, array $context = []): mixed
    {
        return $this->answer();
    }

    /** @param array<string, mixed> $context */
    public function supportsDenormalization(
        mixed $data,
        string $type,
        ?string $format = null,
        array $context = [],
    ): bool {
        return true;
    }

    public function getSupportedTypes(?string $format): array
    {
        return ['*' => true];
    }

    private function answer(): mixed
    {
        if ($this->result instanceof \Throwable) {
            throw $this->result;
        }

        return $this->result;
    }
}
