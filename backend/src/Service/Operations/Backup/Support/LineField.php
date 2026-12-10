<?php

declare(strict_types=1);

namespace App\Service\Operations\Backup\Support;

use App\Service\Operations\Backup\Exception\InvalidBackupException;

/**
 * Typed accessors for a decoded backup line. A missing or mis-shaped key throws InvalidBackupException naming the
 * key, never a type-juggled default.
 */
final class LineField
{
    /**
     * @param array<string, mixed> $line
     */
    public static function string(array $line, string $key): string
    {
        $value = $line[$key] ?? null;
        if (!\is_string($value)) {
            throw new InvalidBackupException(sprintf('Field "%s" is missing or not a string.', $key));
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $line
     */
    public static function stringOrNull(array $line, string $key): ?string
    {
        $value = $line[$key] ?? null;
        if (null === $value) {
            return null;
        }

        if (!\is_string($value)) {
            throw new InvalidBackupException(sprintf('Field "%s" is not a string.', $key));
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $line
     */
    public static function int(array $line, string $key): int
    {
        $value = $line[$key] ?? null;
        if (!\is_int($value)) {
            throw new InvalidBackupException(sprintf('Field "%s" is missing or not an integer.', $key));
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $line
     */
    public static function intOrNull(array $line, string $key): ?int
    {
        $value = $line[$key] ?? null;
        if (null === $value) {
            return null;
        }

        if (!\is_int($value)) {
            throw new InvalidBackupException(sprintf('Field "%s" is not an integer.', $key));
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $line
     */
    public static function bool(array $line, string $key): bool
    {
        $value = $line[$key] ?? null;
        if (!\is_bool($value)) {
            throw new InvalidBackupException(sprintf('Field "%s" is missing or not a boolean.', $key));
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $line
     */
    public static function date(array $line, string $key): \DateTimeImmutable
    {
        $value = self::string($line, $key);
        if ('' === trim($value)) {
            throw new InvalidBackupException(sprintf('Field "%s" is not a valid date.', $key));
        }

        try {
            return new \DateTimeImmutable($value)->setTimezone(new \DateTimeZone('UTC'));
        } catch (\DateMalformedStringException) {
            throw new InvalidBackupException(sprintf('Field "%s" is not a valid date.', $key));
        }
    }

    /**
     * @param array<string, mixed> $line
     */
    public static function dateOrNull(array $line, string $key): ?\DateTimeImmutable
    {
        $value = $line[$key] ?? null;
        if (null === $value) {
            return null;
        }

        return self::date($line, $key);
    }

    /**
     * Reads a nested JSON array-of-objects field, e.g. a subscription's
     * `tags`, as a list of decoded objects.
     *
     * @param array<string, mixed> $line
     *
     * @return list<array<string, mixed>>
     */
    private static function objectList(array $line, string $key): array
    {
        $value = $line[$key] ?? null;
        if (!\is_array($value)) {
            throw new InvalidBackupException(sprintf('Field "%s" is missing or not an array.', $key));
        }

        return array_map(
            static fn (mixed $item): array => self::asObject($item, $key),
            array_values($value),
        );
    }

    /**
     * Reads a nested array-of-objects field that an older same-version file may
     * omit entirely — an additive list like an entry's `media`. A missing key
     * means an empty list, never an error.
     *
     * @param array<string, mixed> $line
     *
     * @return list<array<string, mixed>>
     */
    public static function objectListOrEmpty(array $line, string $key): array
    {
        return isset($line[$key]) ? self::objectList($line, $key) : [];
    }

    /**
     * Reads a nested single object that an older same-version file may omit or null.
     *
     * @param array<string, mixed> $line
     *
     * @return array<string, mixed>|null
     */
    public static function objectOrNull(array $line, string $key): ?array
    {
        $value = $line[$key] ?? null;

        return $value === null ? null : self::asObject($value, $key);
    }

    /**
     * @return array<string, mixed>
     */
    private static function asObject(mixed $value, string $key): array
    {
        if (!\is_array($value)) {
            throw new InvalidBackupException(sprintf('Field "%s" is not an object.', $key));
        }

        $object = [];
        foreach ($value as $nestedKey => $nestedValue) {
            if (!\is_string($nestedKey)) {
                throw new InvalidBackupException(sprintf('Field "%s" is not an object.', $key));
            }

            $object[$nestedKey] = $nestedValue;
        }

        return $object;
    }

    private function __construct()
    {
    }
}
