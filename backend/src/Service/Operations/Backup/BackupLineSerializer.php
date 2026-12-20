<?php

declare(strict_types=1);

namespace App\Service\Operations\Backup;

use App\Service\Operations\Backup\Dto\BackupLine\BackupLineInterface;
use App\Service\Operations\Backup\Dto\BackupLine\EntryStateLine;
use App\Service\Operations\Backup\Dto\BackupLine\FeedLine;
use App\Service\Operations\Backup\Dto\BackupLine\FooterLine;
use App\Service\Operations\Backup\Dto\BackupLine\SubscriptionLine;
use App\Service\Operations\Backup\Dto\BackupLine\TagLine;
use App\Service\Operations\Backup\Dto\RestoreGate\RestoreGateInterface;
use App\Service\Operations\Backup\Exception\InvalidBackupException;
use App\Service\Operations\Backup\Support\BackupLineFormat;
use App\Service\Operations\Backup\Support\InclusionSwitchWire;
use App\Service\Operations\Backup\Support\LineField;
use Symfony\Component\Serializer\Exception\MissingConstructorArgumentsException;
use Symfony\Component\Serializer\Exception\NotNormalizableValueException;
use Symfony\Component\Serializer\Mapping\ClassDiscriminatorResolverInterface;
use Symfony\Component\Serializer\Normalizer\DateTimeNormalizer;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;
use Symfony\Component\Serializer\SerializerInterface;

final readonly class BackupLineSerializer
{
    private const array UTC_CONTEXT = [
        DateTimeNormalizer::TIMEZONE_KEY => 'UTC',
        DateTimeNormalizer::FORCE_TIMEZONE_KEY => true,
    ];

    private const array WRITE_CONTEXT = self::UTC_CONTEXT + [
        DateTimeNormalizer::FORMAT_KEY => \DateTimeInterface::ATOM,
        'cache_key' => 'backup-line-write',
    ];

    private const array READ_CONTEXT = self::UTC_CONTEXT + [
        DateTimeNormalizer::FORMAT_KEY => null,
        'cache_key' => 'backup-line-read',
    ];

    private const array TYPE_WORDS = [
        'string' => 'a string',
        'int' => 'an integer',
        'bool' => 'a boolean',
        'array' => 'an array',
    ];

    /** @var array<string, class-string<BackupLineInterface>> */
    private array $classesByKind;

    public function __construct(
        private SerializerInterface&NormalizerInterface&DenormalizerInterface $serializer,
        ClassDiscriminatorResolverInterface $discriminators,
    ) {
        $this->classesByKind = self::collectClassesByKind($discriminators);
    }

    public function formatLine(BackupLineInterface $line): string
    {
        $fields = self::requireObjectFields($this->serializer->normalize($line, null, self::WRITE_CONTEXT));

        return BackupLineFormat::encode(self::putKindFirst(self::flattenWire($line, $fields)));
    }

    /**
     * @param array<string, mixed> $decoded
     *
     * @throws InvalidBackupException
     */
    public function parseLine(array $decoded): BackupLineInterface
    {
        $class = $this->requireClassFor(LineField::string($decoded, 'kind'));
        $line = $this->denormalizeLine(self::resolveWire($class, $decoded), $class);

        return $line instanceof RestoreGateInterface ? $line->requireRestorable() : $line;
    }

    /**
     * @template T of BackupLineInterface
     *
     * @param class-string<T>      $class
     * @param array<string, mixed> $decoded
     *
     * @return T
     *
     * @throws InvalidBackupException
     */
    public function requireLine(string $class, array $decoded): BackupLineInterface
    {
        $line = $this->parseLine($decoded);
        if (!is_a($line, $class)) {
            throw new \LogicException(sprintf('%s did not parse to a %s.', $line::class, $class));
        }

        return $line;
    }

    /**
     * @param class-string<BackupLineInterface> $class
     * @param array<string, mixed>              $decoded
     *
     * @return array<string, mixed>
     */
    private static function resolveWire(string $class, array $decoded): array
    {
        return match ($class) {
            TagLine::class => TagLine::resolveWire($decoded),
            SubscriptionLine::class => SubscriptionLine::resolveWire($decoded),
            FeedLine::class => FeedLine::resolveWire($decoded),
            EntryStateLine::class => EntryStateLine::resolveWire($decoded),
            FooterLine::class => FooterLine::resolveWire($decoded),
            default => $decoded,
        };
    }

    /**
     * @param array<string, mixed> $fields
     *
     * @return array<string, mixed>
     */
    private static function flattenWire(BackupLineInterface $line, array $fields): array
    {
        if ($line instanceof TagLine || $line instanceof SubscriptionLine) {
            return InclusionSwitchWire::flattenSwitches($fields, $line->inclusions);
        }

        if ($line instanceof EntryStateLine && \is_array($fields['marks'] ?? null)) {
            unset($fields['marks']['legacyFavorite'], $fields['marks']['legacyKept']);
        }

        return $fields;
    }

    /**
     * A class with an #[Ignore]d accessor gets its discriminator appended instead of prepended.
     *
     * @param array<string, mixed> $fields
     *
     * @return array<string, mixed>
     */
    private static function putKindFirst(array $fields): array
    {
        if (!\array_key_exists('kind', $fields) || 'kind' === array_key_first($fields)) {
            return $fields;
        }

        return ['kind' => $fields['kind']] + $fields;
    }

    /**
     * @return array<string, mixed>
     */
    private static function requireObjectFields(mixed $normalized): array
    {
        if (!\is_array($normalized) || self::hasNonStringKey($normalized)) {
            throw new \LogicException('A backup line did not normalize to an object.');
        }

        /** @var array<string, mixed> $normalized */
        return $normalized;
    }

    /**
     * @param array<mixed> $normalized
     */
    private static function hasNonStringKey(array $normalized): bool
    {
        return array_any($normalized, static fn (mixed $value, mixed $key): bool => !\is_string($key));
    }

    /**
     * @return array<string, class-string<BackupLineInterface>>
     */
    private static function collectClassesByKind(ClassDiscriminatorResolverInterface $discriminators): array
    {
        $classesByKind = [];
        $mapping = $discriminators->getMappingForClass(BackupLineInterface::class);
        foreach ($mapping?->getTypesMapping() ?? [] as $kind => $class) {
            if (\is_string($kind) && \is_string($class) && is_a($class, BackupLineInterface::class, true)) {
                $classesByKind[$kind] = $class;
            }
        }

        return $classesByKind;
    }

    /**
     * @return class-string<BackupLineInterface>
     */
    private function requireClassFor(string $kind): string
    {
        return $this->classesByKind[$kind]
            ?? throw new InvalidBackupException(sprintf('Unknown line kind "%s".', $kind));
    }

    /**
     * @param array<string, mixed>              $decoded
     * @param class-string<BackupLineInterface> $class
     */
    private function denormalizeLine(array $decoded, string $class): BackupLineInterface
    {
        try {
            $line = $this->serializer->denormalize($decoded, $class, null, self::READ_CONTEXT);
        } catch (MissingConstructorArgumentsException $exception) {
            throw new InvalidBackupException(sprintf(
                'Field "%s" is missing.',
                $exception->getMissingConstructorArguments()[0] ?? '?',
            ));
        } catch (NotNormalizableValueException $exception) {
            throw self::buildValueRefusal($exception);
        }

        if (!$line instanceof BackupLineInterface) {
            throw new \LogicException(sprintf('%s did not denormalize to a backup line.', $class));
        }

        return $line;
    }

    /**
     * A value of the expected JSON type that is still refused can only be a date the normalizer could not read.
     */
    private static function buildValueRefusal(NotNormalizableValueException $exception): InvalidBackupException
    {
        $allTypes = $exception->getExpectedTypes() ?? [];
        $expectedTypes = array_values(array_diff($allTypes, ['null']));
        $field = $exception->getPath() ?? '?';
        if (\in_array($exception->getCurrentType(), $allTypes, true)) {
            return new InvalidBackupException(sprintf('Field "%s" is not a valid date.', $field));
        }

        return new InvalidBackupException(sprintf(
            'Field "%s" is missing or not %s.',
            $field,
            self::formatTypeWord($expectedTypes[0] ?? ''),
        ));
    }

    private static function formatTypeWord(string $type): string
    {
        return self::TYPE_WORDS[$type] ?? (str_ends_with($type, '[]') ? 'an array' : 'an object');
    }
}
