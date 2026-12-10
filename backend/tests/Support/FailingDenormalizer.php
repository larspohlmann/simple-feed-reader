<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;
use Symfony\Component\Serializer\SerializerInterface;

final readonly class FailingDenormalizer implements SerializerInterface, NormalizerInterface, DenormalizerInterface
{
    public function __construct(private \Throwable $failure)
    {
    }

    public function serialize(mixed $data, string $format, array $context = []): string
    {
        throw $this->failure;
    }

    public function deserialize(mixed $data, string $type, string $format, array $context = []): mixed
    {
        throw $this->failure;
    }

    /** @param array<string, mixed> $context */
    public function normalize(
        mixed $data,
        ?string $format = null,
        array $context = [],
    ): array|string|int|float|bool|\ArrayObject|null {
        throw $this->failure;
    }

    /** @param array<string, mixed> $context */
    public function supportsNormalization(mixed $data, ?string $format = null, array $context = []): bool
    {
        return true;
    }

    /** @param array<string, mixed> $context */
    public function denormalize(mixed $data, string $type, ?string $format = null, array $context = []): mixed
    {
        throw $this->failure;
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
}
